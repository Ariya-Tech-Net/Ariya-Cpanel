<?php

namespace App\Services;

use App\Models\Mail\MailDomain;
use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

/**
 * Roundcube webmail: installed from the distribution's packages by the root helper,
 * and served as a panel site on every mail.<domain> with that name's certificate.
 *
 * Installing and issuing certificates for many domains takes minutes, so both run
 * as a background job (`panel:webmail`) whose progress the Email domains page shows.
 */
class Webmail
{
    public function __construct(private readonly ServerHelper $helper)
    {
    }

    /** @return array{installed: bool, version: ?string, root: ?string, php_socket: string, acme_root: string} */
    public function status(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('panel.webmail');
        }

        return Cache::remember('panel.webmail', 300, function () {
            try {
                return $this->helper->call('webmail', ['status']) + ['installed' => false];
            } catch (HelperException) {
                return ['installed' => false, 'version' => null, 'root' => null, 'php_socket' => '/run/php/php8.2-fpm.sock', 'acme_root' => '/var/www/html', 'helper_outdated' => true];
            }
        });
    }

    /** Whether Postfix, Dovecot and OpenDKIM run (null when the helper is too old to say). */
    public function mailOn(): ?bool
    {
        return Cache::remember('panel.mail-service', 120, function () {
            try {
                return (bool) ($this->helper->call('mail-service', ['status'])['on'] ?? false);
            } catch (HelperException) {
                return null;
            }
        });
    }

    /** Mail domains whose mail.<domain> is not a site yet. */
    public function missing(): array
    {
        $sites = Site::query()->pluck('domain')->all();

        return MailDomain::query()->orderBy('name')->pluck('name')
            ->reject(fn ($d) => in_array(MailDns::host($d), $sites, true))->values()->all();
    }

    /**
     * The webmail vhost for mail.<domain>: plain HTTP answers certificate checks
     * (and redirects once there is a certificate), HTTPS serves Roundcube's public
     * folder only.
     */
    public function config(string $host, ?string $cert): string
    {
        $s = $this->status();
        $root = $s['root'] ?: '/var/lib/roundcube/public_html';
        $php = "unix:{$s['php_socket']}";
        $app = <<<NGINX
    root {$root};
    index index.php;
    client_max_body_size 25m;
    access_log /var/log/nginx/{$host}.access.log;
    error_log /var/log/nginx/{$host}.error.log;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ ^/(config|temp|logs|SQL|bin|installer|vendor)(/|$) {
        deny all;
    }
    location ~ /\\. {
        deny all;
    }
    location ~ \\.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass {$php};
    }
NGINX;
        $acme = "    location ^~ /.well-known/acme-challenge/ {\n        root {$s['acme_root']};\n    }\n";
        $http = "# Roundcube webmail for {$host} (made by Ariya Panel)\nserver {\n    listen 80;\n    listen [::]:80;\n    server_name {$host};\n{$acme}"
            . ($cert ? "    location / {\n        return 301 https://\$host\$request_uri;\n    }\n}\n" : "\n{$app}\n}\n");
        if (! $cert) {
            return $http;
        }

        return $http . "\nserver {\n    listen 443 ssl;\n    listen [::]:443 ssl;\n    server_name {$host};\n"
            . "    ssl_certificate /etc/letsencrypt/live/{$cert}/fullchain.pem;\n    ssl_certificate_key /etc/letsencrypt/live/{$cert}/privkey.pem;\n\n{$app}\n}\n";
    }

    /** Make mail.<domain> a webmail site (HTTP first, then its certificate, then HTTPS). */
    public function ensureSite(string $domain): string
    {
        $host = MailDns::host($domain);
        if (Site::query()->where('domain', $host)->exists()) {
            return "{$host}: already a site";
        }
        if (! $this->status()['installed']) {
            return "{$host}: Roundcube is not installed";
        }

        $site = Site::query()->create(['domain' => $host, 'type' => 'custom', 'enabled' => true, 'max_body_mb' => 25,
            'nginx_config' => $this->config($host, null), 'notes' => "Roundcube webmail for {$domain} (made by the panel)."]);
        try {
            $this->helper->call('site-apply', [], $site->helperPayload());
        } catch (HelperException $e) {
            $site->delete();
            Activity::log('webmail.site', $host, false, $e->getMessage());

            return "{$host}: not created — " . mb_substr($e->getMessage(), 0, 300);
        }

        try {
            $cert = $this->helper->call('mail-host', [], ['domain' => $domain], 300)['cert_name'] ?? $host;
        } catch (HelperException $e) {
            Activity::log('webmail.site', $host, true, 'HTTP only — no certificate yet: ' . $e->getMessage());

            return "{$host}: webmail on HTTP only — the certificate failed (does it point at this server?); use Secure {$host} on the domain page later";
        }

        $site->nginx_config = $this->config($host, $cert);
        $site->fill(Site::parseConfig($site->nginx_config, $host));
        try {
            $this->helper->call('site-apply', [], $site->helperPayload());
            $site->save();
        } catch (HelperException $e) {
            Activity::log('webmail.site', $host, false, $e->getMessage());

            return "{$host}: certificate issued but HTTPS was refused — " . mb_substr($e->getMessage(), 0, 300);
        }
        Activity::log('webmail.site', $host, true, "https://{$host} (certificate {$cert})");

        return "{$host}: https://{$host} ready";
    }

    // ---- background job ------------------------------------------------------------

    public function state(): array
    {
        $state = json_decode((string) @file_get_contents($this->stateFile()), true) ?: ['running' => false];
        if (($state['running'] ?? false) && isset($state['pid']) && config('panel.helper.mode') !== 'fake' && ! file_exists("/proc/{$state['pid']}")) {
            $state = ['running' => false, 'status' => 'failed', 'lines' => [...($state['lines'] ?? []), 'The job stopped unexpectedly.']];
        }

        return $state;
    }

    public function writeState(array $state): void
    {
        @mkdir(dirname($this->stateFile()), 0775, true);
        file_put_contents($this->stateFile(), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** Sites that serve Roundcube: the ones made here, and a hand-made one on its folder. */
    public function sites()
    {
        return Site::query()->where('type', 'custom')->where('nginx_config', 'like', '%/var/lib/roundcube%')->get();
    }

    /** Turn webmail sites on/off with the mail service (their records and configs stay). */
    public function toggleSites(bool $enabled): array
    {
        $lines = [];
        foreach ($this->sites() as $site) {
            if ($site->enabled === $enabled) {
                continue;
            }
            $site->enabled = $enabled;
            try {
                $this->helper->call('site-apply', [], $site->helperPayload());
                $site->save();
                $lines[] = "{$site->domain}: " . ($enabled ? 'enabled' : 'disabled');
            } catch (HelperException $e) {
                $lines[] = "{$site->domain}: " . mb_substr($e->getMessage(), 0, 200);
            }
        }

        return $lines;
    }

    public function start(bool $install, ?int $adminId, ?string $mail = null): void
    {
        if ($this->state()['running'] ?? false) {
            throw new HelperException('Webmail is already being set up — wait for it to finish.');
        }
        $this->writeState(['running' => true, 'install' => $install, 'mail' => $mail, 'lines' => [], 'started_at' => now()->toIso8601String()]);
        $versioned = PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $php = PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server' ? PHP_BINARY : (is_executable($versioned) ? $versioned : PHP_BINDIR . '/php');
        $cmd = 'setsid nohup ' . escapeshellarg($php) . ' artisan panel:webmail' . ($install ? ' --install' : '')
            . ($mail ? ' --mail=' . ($mail === 'off' ? 'off' : 'on') : '')
            . ($adminId ? ' --by=' . (int) $adminId : '') . ' > /dev/null 2>&1 < /dev/null &';
        // PHP-FPM clears the environment: give the job a normal PATH (setsid, sudo, the helper).
        Process::fromShellCommandline($cmd, base_path(), ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'])->run();
    }

    private function stateFile(): string
    {
        return storage_path('app/webmail.json');
    }
}
