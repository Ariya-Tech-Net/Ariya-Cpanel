<?php

namespace App\Services;

use App\Models\Site;
use App\Repositories\CertificateRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * phpMyAdmin on pma.<domain>: one copy on the server (a hand-installed
 * /var/www/phpmyadmin is reused; otherwise the official release, checked against
 * its SHA-256, goes to /usr/share/ariya-phpmyadmin), served by one small site per
 * domain behind a password gate (basic auth, user "pma") in front of phpMyAdmin's
 * own MySQL sign-in.
 */
class PhpMyAdmin
{
    public const PREFIX = 'pma.';

    /** Two-label public suffixes, so pma.shop.co.uk and not pma.co.uk. */
    private const SUFFIXES = ['co.uk', 'org.uk', 'com.sa', 'net.sa', 'org.sa', 'com.eg', 'com.tr', 'com.au', 'co.za', 'com.br', 'co.jp', 'com.jo', 'com.kw', 'com.qa', 'ae.org'];

    public function __construct(private readonly ServerHelper $helper)
    {
    }

    public function status(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('panel.pma');
        }

        return Cache::remember('panel.pma', 300, fn () => $this->helper->call('pma', ['status']));
    }

    public static function apex(string $host): string
    {
        $labels = explode('.', strtolower($host));
        $n = in_array(implode('.', array_slice($labels, -2)), self::SUFFIXES, true) ? 3 : 2;

        return implode('.', array_slice($labels, -$n));
    }

    /** Every domain the server serves, and whether pma.<domain> exists (and how). */
    public function domains(): array
    {
        $hosts = Site::query()->get(['domain', 'aliases'])->flatMap(fn ($s) => [$s->domain, ...($s->aliases ?? [])]);
        $nginx = collect(app(NginxInventory::class)->unmanaged())->flatMap(fn ($r) => array_filter(array_map('trim', explode(',', $r['hosts']))));
        $all = $hosts->merge($nginx)->filter(fn ($h) => preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,63}$/i', $h))->map(fn ($h) => strtolower($h));
        $managed = Site::query()->where('domain', 'like', self::PREFIX . '%')->pluck('domain')->all();
        $rows = [];
        foreach ($all->map(fn ($h) => self::apex($h))->unique()->sort() as $apex) {
            $host = self::PREFIX . $apex;
            $rows[] = ['domain' => $apex, 'host' => $host,
                'state' => in_array($host, $managed, true) ? 'panel' : ($all->contains($host) ? 'hand-made' : null),
                'site' => in_array($host, $managed, true) ? Site::query()->where('domain', $host)->value('id') : null];
        }

        return $rows;
    }

    public function config(string $host, ?string $cert): string
    {
        $s = $this->status();
        $app = <<<NGINX
    root {$s['root']};
    index index.php;
    client_max_body_size 256m;
    access_log /var/log/nginx/{$host}.access.log;
    error_log /var/log/nginx/{$host}.error.log;
    add_header X-Frame-Options SAMEORIGIN;
    add_header X-Content-Type-Options nosniff;
    add_header Referrer-Policy same-origin;

    # A password gate in front of phpMyAdmin's own MySQL sign-in.
    auth_basic "Restricted";
    auth_basic_user_file {$s['htpasswd']};

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ ^/(libraries|templates|locale|setup|sql|examples|vendor|tmp|config)(/|$) {
        deny all;
    }
    location ~ /(\\.|README|LICENSE|ChangeLog|RELEASE-DATE|composer\\.(json|lock)|package\\.json|yarn\\.lock|config\\.inc\\.php) {
        deny all;
    }
    location ~ \\.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:{$s['php_socket']};
    }
NGINX;
        $acme = "    location ^~ /.well-known/acme-challenge/ {\n        auth_basic off;\n        root {$s['acme_root']};\n    }\n";
        // Until the certificate exists, port 80 only answers Let's Encrypt (no login over plain HTTP).
        $http = "# phpMyAdmin for {$host} (made by Ariya Panel)\nserver {\n    listen 80;\n    listen [::]:80;\n    server_name {$host};\n{$acme}"
            . ($cert ? "    location / {\n        return 301 https://\$host\$request_uri;\n    }\n}\n" : "    location / {\n        return 404;\n    }\n}\n");
        if (! $cert) {
            return $http;
        }

        return $http . "\nserver {\n    listen 443 ssl;\n    listen [::]:443 ssl;\n    server_name {$host};\n"
            . "    ssl_certificate /etc/letsencrypt/live/{$cert}/fullchain.pem;\n    ssl_certificate_key /etc/letsencrypt/live/{$cert}/privkey.pem;\n\n{$app}\n}\n";
    }

    /** Make pma.<domain> (HTTP for the certificate, the certificate, then HTTPS). */
    public function ensureSite(string $domain): string
    {
        $host = self::PREFIX . $domain;
        if (Site::query()->where('domain', $host)->exists()) {
            return "{$host}: already a site";
        }
        if (! $this->status()['installed']) {
            return "{$host}: phpMyAdmin is not installed";
        }
        $site = Site::query()->create(['domain' => $host, 'type' => 'custom', 'enabled' => true, 'max_body_mb' => 256, 'monitor' => false,
            'nginx_config' => $this->config($host, null), 'notes' => "phpMyAdmin for {$domain} (made by the panel)."]);
        try {
            $this->helper->call('site-apply', [], $site->helperPayload());
        } catch (HelperException $e) {
            $site->delete();
            Activity::log('pma.site', $host, false, $e->getMessage());

            return "{$host}: not created — " . mb_substr($e->getMessage(), 0, 300);
        }
        try {
            app(CertificateRepository::class)->issue([$host], $host);
        } catch (HelperException $e) {
            $site->delete();
            try {
                $this->helper->call('site-remove', [$host]);
            } catch (HelperException) {
            }
            Activity::log('pma.site', $host, false, 'no certificate: ' . $e->getMessage());

            return "{$host}: not created — the certificate failed. Does {$host} point at this server? (" . mb_substr($e->getMessage(), 0, 200) . ')';
        }
        $site->nginx_config = $this->config($host, $host);
        $site->fill(Site::parseConfig($site->nginx_config, $host));
        try {
            $this->helper->call('site-apply', [], $site->helperPayload());
            $site->save();
        } catch (HelperException $e) {
            Activity::log('pma.site', $host, false, $e->getMessage());

            return "{$host}: certificate issued but HTTPS was refused — " . mb_substr($e->getMessage(), 0, 300);
        }
        Activity::log('pma.site', $host, true, "https://{$host}");

        return "{$host}: https://{$host} ready";
    }

    // ---- one-time gate password ------------------------------------------------------

    public function rememberPassword(?string $password): void
    {
        if ($password) {
            Cache::put('panel.pma.password', Crypt::encryptString($password), now()->addDay());
        }
    }

    public function password(): ?string
    {
        $v = Cache::get('panel.pma.password');

        return $v ? Crypt::decryptString($v) : null;
    }

    public function forgetPassword(): void
    {
        Cache::forget('panel.pma.password');
    }

    // ---- background job --------------------------------------------------------------

    public function state(): array
    {
        $state = json_decode((string) @file_get_contents(storage_path('app/pma.json')), true) ?: ['running' => false];
        if (($state['running'] ?? false) && isset($state['pid']) && config('panel.helper.mode') !== 'fake' && ! file_exists("/proc/{$state['pid']}")) {
            $state = ['running' => false, 'status' => 'failed', 'lines' => [...($state['lines'] ?? []), 'The job stopped unexpectedly.']];
        }

        return $state;
    }

    public function writeState(array $state): void
    {
        file_put_contents(storage_path('app/pma.json'), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** @param array<int, string> $domains */
    public function start(array $domains, ?int $adminId): void
    {
        if ($this->state()['running'] ?? false) {
            throw new HelperException('phpMyAdmin is already being set up — wait for it to finish.');
        }
        $this->writeState(['running' => true, 'domains' => $domains, 'lines' => [], 'started_at' => now()->toIso8601String()]);
        Artisan::queueLike('panel:pma', array_filter(['--domains' => implode(',', $domains), '--by' => $adminId]));
    }
}
