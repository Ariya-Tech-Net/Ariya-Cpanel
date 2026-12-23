<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Stand-in for the root helper in local development (PANEL_HELPER_MODE=fake).
 * It keeps just enough state in the cache to make the screens behave: issued
 * certificates appear in the list, DKIM keys "exist" once generated.
 */
class FakeHelper
{
    public function handle(string $command, array $args, ?array $input): array
    {
        $certs = Cache::get('fake.certs', [[
            'name' => 'demo-company.com', 'domains' => ['demo-company.com', 'api.demo-company.com'],
            'expires_at' => now()->addDays(61)->format('Y-m-d H:i:sP'), 'valid' => true, 'days_left' => 61,
            'cert_path' => '/etc/letsencrypt/live/demo-company.com/fullchain.pem',
            'key_path' => '/etc/letsencrypt/live/demo-company.com/privkey.pem',
        ]]);

        return match ($command) {
            'site-apply' => ['ok' => true, 'config' => '/etc/nginx/sites-available/cpanel/' . ($input['domain'] ?? '') . '.conf'],
            'site-adopt' => $this->adopt($input['file'] ?? ''),
            'site-remove' => str_ends_with($args[0] ?? '', 'demo-company.com')
                ? ['ok' => true, 'released_to' => '/etc/nginx/sites-available/' . $args[0]] : ['ok' => true],
            'cert-delete', 'dkim-remove', 'mailbox-purge', 'mail-queue-action' => ['ok' => true],
            'site-disk' => ['ok' => true, 'sites' => []],
            'site-log' => ['ok' => true, 'lines' => ['(local development: no logs)']],
            'cert-list' => ['ok' => true, 'certificates' => $certs],
            'cert-issue' => $this->issue($certs, $input ?? []),
            'cert-renew' => ['ok' => true, 'output' => 'Cert not yet due for renewal'],
            'dkim-show' => Cache::has('fake.dkim.' . ($args[0] ?? ''))
                ? ['ok' => true, 'exists' => true, 'selector' => 'default', 'host' => 'default._domainkey.' . $args[0], 'value' => 'v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAfake']
                : ['ok' => true, 'exists' => false],
            'dkim-generate' => $this->dkim($args[0] ?? ''),
            'mail-usage' => ['ok' => true, 'usage' => []],
            'mail-queue' => ['ok' => true, 'queue' => []],
            'status' => ['ok' => true, 'mail_queue' => 0, 'services' => array_fill_keys(
                ['nginx', 'php8.2-fpm', 'mariadb', 'postfix', 'dovecot', 'opendkim', 'redis-server', 'fail2ban', 'pdns'], 'active')],
            'service' => ['ok' => true, 'service' => $args[0] ?? '', 'state' => 'active'],
            default => ['ok' => false, 'error' => "unknown command {$command}"],
        };
    }

    private function issue(array $certs, array $input): array
    {
        $name = $input['cert_name'] ?? $input['domains'][0];
        $certs = array_values(array_filter($certs, fn ($c) => $c['name'] !== $name));
        $certs[] = [
            'name' => $name, 'domains' => $input['domains'], 'valid' => true, 'days_left' => 89,
            'expires_at' => now()->addDays(89)->format('Y-m-d H:i:sP'),
            'cert_path' => "/etc/letsencrypt/live/{$name}/fullchain.pem", 'key_path' => "/etc/letsencrypt/live/{$name}/privkey.pem",
        ];
        Cache::forever('fake.certs', $certs);

        return ['ok' => true, 'cert_name' => $name, 'domains' => $input['domains'], 'output' => 'Successfully received certificate.'];
    }

    private function adopt(string $file): array
    {
        $demo = [
            'crm.demo-company.com' => ['crm.demo-company.com', 'admin.crm.demo-company.com', 'proxy_pass http://127.0.0.1:3001;', 'crm.demo-company.com'],
            'api.demo-company.com' => ['api.demo-company.com', null, "root /var/www/sites/demo/api/public;\n    index index.php;", 'demo-company.com'],
        ][$file] ?? null;
        if (! $demo) {
            return ['ok' => false, 'error' => "{$file} is a default, wildcard or catch-all server; it stays as it is"];
        }
        [$domain, $alias, $body, $cert] = $demo;
        $names = trim("{$domain} {$alias}");
        $config = "server {\n    listen 80;\n    server_name {$names};\n    return 301 https://\$host\$request_uri;\n}\n\n"
            . "server {\n    listen 443 ssl http2;\n    server_name {$names};\n"
            . "    ssl_certificate /etc/letsencrypt/live/{$cert}/fullchain.pem;\n"
            . "    ssl_certificate_key /etc/letsencrypt/live/{$cert}/privkey.pem;\n"
            . "    access_log /var/log/nginx/{$domain}.access.log;\n    error_log /var/log/nginx/{$domain}.error.log;\n\n"
            . "    location / {\n        {$body}\n    }\n}\n";

        return ['ok' => true, 'domain' => $domain, 'aliases' => array_values(array_filter([$alias])), 'config' => $config,
            'file' => $file, 'ssl' => true, 'cert_name' => $cert];
    }

    private function dkim(string $domain): array
    {
        Cache::forever('fake.dkim.' . $domain, true);

        return ['ok' => true, 'selector' => 'default', 'host' => "default._domainkey.{$domain}", 'value' => 'v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAfake'];
    }
}
