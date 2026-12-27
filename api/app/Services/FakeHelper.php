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
    private const BACKUP_TARGETS = [
        ['name' => 'demo-shop', 'dir' => '/var/www/sites/demo-shop', 'databases' => ['demo_shop'], 'files' => ['api/.env', 'api/storage/app/public', 'nuxt/.env'], 'missing_databases' => []],
        ['name' => 'demo-blog', 'dir' => '/var/www/sites/demo-blog', 'databases' => ['demo_blog'], 'files' => ['.env', 'storage/app/public'], 'missing_databases' => []],
        ['name' => 'demo-company.com', 'dir' => '/var/www/hosted/demo-company.com', 'databases' => [], 'files' => ['public_html'], 'missing_databases' => []],
    ];

    private const DATABASES = [
        ['name' => 'demo_blog', 'bytes' => 18_350_080, 'tables' => 24, 'system' => false, 'users' => ['demo_blog@localhost']],
        ['name' => 'demo_shop', 'bytes' => 241_172_480, 'tables' => 63, 'system' => false, 'users' => ['demo_shop@127.0.0.1', 'demo_shop@localhost']],
        ['name' => 'mysql', 'bytes' => 2_621_440, 'tables' => 31, 'system' => true, 'users' => []],
        ['name' => 'phpmyadmin', 'bytes' => 540_672, 'tables' => 19, 'system' => true, 'users' => ['phpmyadmin@localhost']],
    ];

    private function backupRun(string $target, string $stamp): array
    {
        $t = collect(self::BACKUP_TARGETS)->firstWhere('name', $target);
        if (! $t) {
            return ['ok' => false, 'error' => "unknown backup target: '{$target}'"];
        }
        $dir = storage_path("app/fake-backups/{$stamp}");
        is_dir($dir) || mkdir($dir, 0700, true);
        $files = [];
        foreach ($t['databases'] as $db) {
            $files[] = "{$stamp}/{$target}.db.{$db}.sql.gz";
        }
        $files[] = "{$stamp}/{$target}.files.tar.gz";
        $out = [];
        foreach ($files as $f) {
            $path = storage_path("app/fake-backups/{$f}");
            file_put_contents($path, random_bytes(app()->runningUnitTests() ? 2048 : 400_000 + crc32($f) % 3_000_000)); // demo-sized, incompressible
            $out[] = ['file' => $f, 'bytes' => filesize($path)];
        }

        return ['ok' => true, 'target' => $target, 'files' => $out, 'errors' => []];
    }

    private function backupList(): array
    {
        $root = storage_path('app/fake-backups');
        $files = [];
        foreach (is_dir($root) ? array_reverse(glob("{$root}/*/*") ?: []) : [] as $path) {
            $files[] = ['file' => substr($path, strlen($root) + 1), 'bytes' => filesize($path)];
        }
        usort($files, fn ($a, $b) => strcmp($b['file'], $a['file']));

        return ['ok' => true, 'root' => '/var/backups/ariya-panel', 'files' => $files, 'free' => 61_203_283_968];
    }

    private function dbDump(string $name): array
    {
        if (! collect(Cache::get('fake.dbs', self::DATABASES))->contains('name', $name)) {
            return ['ok' => false, 'error' => "database {$name} does not exist"];
        }
        $file = storage_path('app/fake-dump-' . bin2hex(random_bytes(4)) . '.sql.gz');
        file_put_contents($file, gzencode("-- local development: a fake dump of {$name}\nCREATE TABLE demo (id INT PRIMARY KEY);\n"));

        return ['ok' => true, 'file' => $file, 'bytes' => filesize($file)];
    }

    private function dbCreate(array $input): array
    {
        $dbs = Cache::get('fake.dbs', self::DATABASES);
        if (collect($dbs)->contains('name', $input['database'] ?? '')) {
            return ['ok' => false, 'error' => "database {$input['database']} already exists"];
        }
        $dbs[] = ['name' => $input['database'], 'bytes' => 0, 'tables' => 0, 'system' => false, 'users' => [$input['user'] . '@127.0.0.1', $input['user'] . '@localhost']];
        Cache::forever('fake.dbs', collect($dbs)->sortBy('name')->values()->all());

        return ['ok' => true, 'database' => $input['database'], 'user' => $input['user']];
    }

    private function htpasswd(string $action, array $input): array
    {
        $files = Cache::get('fake.htpasswd', ['pma' => ['pma'], 'team' => ['sara', 'omar']]);
        $name = (string) ($input['name'] ?? '');
        if ($action === 'list') {
            $used = collect(\App\Models\Site::query()->whereNotNull('auth_file')->get(['domain', 'auth_file']))->groupBy('auth_file');

            return ['ok' => true, 'files' => collect($files)->map(fn ($users, $n) => ['name' => $n, 'path' => "/etc/nginx/.htpasswd-{$n}", 'users' => $users,
                'used_by' => ($used["/etc/nginx/.htpasswd-{$n}"] ?? collect())->map(fn ($s) => "cpanel-{$s->domain}.conf")->values()->all()])->values()->all()];
        }
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,47}$/', $name)) {
            return ['ok' => false, 'error' => 'file name: lowercase letters, digits, - and _ only'];
        }
        if ($action === 'create') {
            if (isset($files[$name])) {
                return ['ok' => false, 'error' => "/etc/nginx/.htpasswd-{$name} already exists"];
            }
            $files[$name] = [];
        } elseif (! isset($files[$name])) {
            return ['ok' => false, 'error' => "/etc/nginx/.htpasswd-{$name} does not exist"];
        } elseif ($action === 'delete') {
            if (\App\Models\Site::query()->where('auth_file', "/etc/nginx/.htpasswd-{$name}")->exists()) {
                return ['ok' => false, 'error' => 'still used by a site — take it off those sites first'];
            }
            unset($files[$name]);
        } elseif ($action === 'set') {
            $files[$name] = array_values(array_unique([...array_diff($files[$name], [$input['user']]), $input['user']]));
        } elseif ($action === 'unset') {
            $files[$name] = array_values(array_diff($files[$name], [$input['user']]));
        }
        Cache::forever('fake.htpasswd', $files);

        return ['ok' => true, 'users' => $files[$name] ?? []];
    }

    private function ftp(string $action, array $input): array
    {
        $users = Cache::get('fake.ftp', [['user' => 'demo-designer', 'uid' => 1000, 'gid' => 1000, 'dir' => '/var/www/sites/demo-company.com/public_html']]);
        if ($action === 'status') {
            return ['ok' => true, 'installed' => true, 'service' => 'pure-ftpd', 'active' => true, 'puredb' => (bool) Cache::get('fake.ftp.on', true), 'mysql' => false,
                'tls' => '1', 'passive' => '40110 40210', 'passive_ip' => null, 'jail' => true, 'users' => $users];
        }
        if (in_array($action, ['install', 'setup'], true)) {
            Cache::forever('fake.ftp.on', true);

            return ['ok' => true, 'jail' => 'added'];
        }
        $user = (string) ($input['user'] ?? '');
        $exists = collect($users)->contains('user', $user);
        if ($action === 'add') {
            if ($exists) {
                return ['ok' => false, 'error' => "FTP user {$user} already exists"];
            }
            $users[] = ['user' => $user, 'uid' => 1000, 'gid' => 1000, 'dir' => rtrim((string) $input['dir'], '/')];
        } elseif (! $exists) {
            return ['ok' => false, 'error' => "no FTP user {$user}"];
        } elseif ($action === 'remove') {
            $users = collect($users)->reject(fn ($u) => $u['user'] === $user)->values()->all();
        } elseif ($action === 'dir') {
            $users = collect($users)->map(fn ($u) => $u['user'] === $user ? [...$u, 'dir' => rtrim((string) $input['dir'], '/')] : $u)->all();
        }
        Cache::forever('fake.ftp', $users);

        return ['ok' => true, 'user' => $user];
    }

    private function apt(array $args): array
    {
        $done = Cache::get('fake.apt.done', []);
        $pkgs = array_values(array_filter([
            ['name' => 'openssl', 'source' => 'jammy-updates,jammy-security', 'version' => '3.0.2-0ubuntu1.19', 'from' => '3.0.2-0ubuntu1.18', 'security' => true],
            ['name' => 'libssl3', 'source' => 'jammy-updates,jammy-security', 'version' => '3.0.2-0ubuntu1.19', 'from' => '3.0.2-0ubuntu1.18', 'security' => true],
            ['name' => 'nginx', 'source' => 'jammy-updates,jammy-security', 'version' => '1.18.0-6ubuntu14.6', 'from' => '1.18.0-6ubuntu14.5', 'security' => true],
            ['name' => 'linux-image-generic', 'source' => 'jammy-updates', 'version' => '5.15.0.130.128', 'from' => '5.15.0.127.125', 'security' => false],
            ['name' => 'curl', 'source' => 'jammy-updates', 'version' => '7.81.0-1ubuntu1.20', 'from' => '7.81.0-1ubuntu1.19', 'security' => false],
            ['name' => 'tzdata', 'source' => 'jammy-updates', 'version' => '2024b-0ubuntu0.22.04.1', 'from' => '2024a-0ubuntu0.22.04', 'security' => false],
        ], fn ($p) => ! in_array($p['name'], $done, true)));
        if (($args[0] ?? '') === 'upgrade') {
            $up = array_column(array_filter($pkgs, fn ($p) => ($args[1] ?? '') === 'all' || $p['security']), 'name');
            Cache::forever('fake.apt.done', [...$done, ...$up]);

            return ['ok' => true, 'upgraded' => $up, 'left' => [], 'reboot' => true];
        }

        return ['ok' => true, 'packages' => $pkgs, 'checked_at' => now()->subHours(3)->timestamp, 'reboot' => true, 'reboot_for' => ['linux-image-5.15.0-127-generic'],
            'held' => [], 'os' => 'Ubuntu 22.04.5 LTS', 'kernel' => '5.15.0-127-generic', 'unattended' => true];
    }

    private function php(array $args): array
    {
        $base = ['bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'gd', 'hash', 'intl', 'mbstring', 'openssl', 'pcre', 'pdo', 'pdo_mysql', 'pdo_sqlite', 'readline', 'session', 'soap', 'tokenizer', 'xml', 'zip', 'zend opcache'];
        $versions = Cache::get('fake.php', [
            '8.2' => ['default' => true, 'extensions' => [...$base, 'redis', 'igbinary']],
            '8.3' => ['default' => false, 'extensions' => $base],
        ]);
        $v = $args[1] ?? null;
        switch ($args[0] ?? 'status') {
            case 'status':
                $used = ['8.2' => ['cpanel-api.shop.example.com.conf', 'cpanel-blog.example.com.conf']];
                foreach (\App\Models\Site::query()->whereNotNull('php_version')->get() as $site) {
                    $used[$site->php_version][] = "cpanel-{$site->domain}.conf";
                }

                return ['ok' => true, 'cli' => collect($versions)->search(fn ($x) => $x['default']) ?: null, 'reference' => '8.2', 'repo' => true,
                    'available' => ['7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5'], 'laravel' => [], 'extra' => ['redis', 'imagick', 'gmp', 'memcached', 'mongodb', 'swoole', 'igbinary', 'msgpack', 'ldap', 'xsl', 'imap', 'exif'],
                    'versions' => collect($versions)->map(fn ($x, $ver) => ['version' => (string) $ver, 'cli' => true, 'fpm' => true, 'active' => true, 'socket' => "/run/php/php{$ver}-fpm.sock",
                        'user' => 'deploy', 'default' => $x['default'], 'extensions' => $x['extensions'], 'used_by' => array_values(array_unique($used[(string) $ver] ?? []))])->values()->all()];
            case 'install':
                $versions[$v] = ['default' => false, 'extensions' => [...$base, 'redis', 'igbinary']];
                break;
            case 'ext':
                $versions[$v]['extensions'][] = $args[2];
                break;
            case 'cli':
                $versions = collect($versions)->map(fn ($x, $ver) => [...$x, 'default' => (string) $ver === $v])->all();
                break;
            case 'remove':
                if ($versions[$v]['default'] ?? false) {
                    return ['ok' => false, 'error' => "PHP {$v} is the command-line default"];
                }
                unset($versions[$v]);
                break;
        }
        ksort($versions);
        Cache::forever('fake.php', $versions);

        return ['ok' => true, 'version' => $v, 'cli' => $v, 'copied' => ['pool from 8.2 (deploy)'], 'extras' => ['redis'], 'removed' => []];
    }

    public function handle(string $command, array $args, ?array $input): array
    {
        $certs = Cache::get('fake.certs', [[
            'name' => 'demo-company.com', 'domains' => ['demo-company.com', 'api.demo-company.com'],
            'expires_at' => now()->addDays(61)->format('Y-m-d H:i:sP'), 'valid' => true, 'days_left' => 61,
            'cert_path' => '/etc/letsencrypt/live/demo-company.com/fullchain.pem',
            'key_path' => '/etc/letsencrypt/live/demo-company.com/privkey.pem',
        ]]);

        $nginxOk = "nginx: the configuration file /etc/nginx/nginx.conf syntax is ok\nnginx: configuration file /etc/nginx/nginx.conf test is successful";

        return match ($command) {
            'site-apply' => ['ok' => true, 'config' => '/etc/nginx/sites-available/cpanel/' . ($input['domain'] ?? '') . '.conf',
                'enabled' => $input['enabled'] ?? true, 'nginx_test' => $nginxOk],
            'site-adopt' => $this->adopt($input['file'] ?? ''),
            'site-git' => ($input['action'] ?? '') === 'clone' && str_contains((string) ($input['url'] ?? ''), 'missing')
                ? ['ok' => false, 'error' => "git clone failed: Cloning into '/var/www/hosted/" . ($input['domain'] ?? '') . "/public_html'...\nremote: Repository not found.\nfatal: repository not found"]
                : ['ok' => true, 'repo' => true, 'commit' => substr(sha1((string) microtime(true)), 0, 7), 'subject' => 'Update landing page',
                    'date' => now()->toDateTimeString(), 'branch' => $input['branch'] ?? 'main',
                    'output' => ($input['action'] ?? '') === 'clone'
                        ? "\$ git clone --single-branch -- " . preg_replace('#(https?://)[^/@\s]+@#', '$1***@', (string) ($input['url'] ?? '')) . " /var/www/hosted/" . ($input['domain'] ?? '') . "/public_html\nCloning into '/var/www/hosted/" . ($input['domain'] ?? '') . "/public_html'..."
                        : "\$ git pull --ff-only\nUpdating 3f2a9c1..8b7d4e0\nFast-forward\n index.html | 4 ++--\n 1 file changed, 2 insertions(+), 2 deletions(-)"],
            'site-remove' => str_ends_with($args[0] ?? '', 'demo-company.com')
                ? ['ok' => true, 'released_to' => '/etc/nginx/sites-available/' . $args[0]] : ['ok' => true],
            'cert-delete', 'dkim-remove', 'mailbox-purge', 'mail-queue-action' => ['ok' => true],
            'site-disk' => ['ok' => true, 'sites' => []],
            'backup-scan' => ['ok' => true, 'root' => '/var/backups/ariya-panel', 'targets' => self::BACKUP_TARGETS],
            'backup-run' => $this->backupRun($args[0] ?? '', $args[1] ?? ''),
            'backup-list' => $this->backupList(),
            'backup-prune' => ['ok' => true, 'removed' => []],
            'backup-restore' => str_contains($args[0] ?? '', '.db.')
                ? ['ok' => true, 'restored' => 'database', 'database' => preg_replace('/^.*\.db\.(\w+)\.sql\.gz$/', '$1', $args[0])]
                : ['ok' => true, 'restored' => 'files', 'dir' => '/var/www/sites/' . preg_replace('#^[^/]+/(.+)\.files\.tar\.gz$#', '$1', $args[0] ?? '')],
            'pma' => match ($args[0] ?? 'status') {
                'install' => (Cache::forever('fake.pma', true) || true) ? ['ok' => true, 'installed' => true, 'root' => '/usr/share/ariya-phpmyadmin', 'version' => '5.2.3', 'own' => true, 'gate' => true,
                    'htpasswd' => '/etc/nginx/.htpasswd-pma', 'php_socket' => '/run/php/php8.2-fpm.sock', 'acme_root' => '/var/www/html', 'user' => 'pma', 'password' => 'demo-gate-7f3a9c'] : [],
                'gate' => ['ok' => true, 'user' => 'pma', 'password' => 'demo-gate-' . substr(md5((string) microtime(true)), 0, 6)],
                default => ['ok' => true, 'installed' => Cache::get('fake.pma', false), 'root' => Cache::get('fake.pma') ? '/usr/share/ariya-phpmyadmin' : null,
                    'version' => Cache::get('fake.pma') ? '5.2.3' : null, 'own' => true, 'gate' => Cache::get('fake.pma', false),
                    'htpasswd' => '/etc/nginx/.htpasswd-pma', 'php_socket' => '/run/php/php8.2-fpm.sock', 'acme_root' => '/var/www/html'],
            },
            'htpasswd' => $this->htpasswd($args[0] ?? 'list', $input ?? []),
            'ftp' => $this->ftp($args[0] ?? 'status', $input ?? []),
            'php' => $this->php($args),
            'apt' => $this->apt($args),
            'backup-verify' => str_contains($args[0] ?? '', '.db.')
                ? ['ok' => true, 'kind' => 'database', 'file' => $args[0], 'tables' => 42, 'rows' => 18311, 'seconds' => 3.4]
                : ['ok' => true, 'kind' => 'files', 'file' => $args[0] ?? '', 'entries' => 1290, 'files' => 1187, 'seconds' => 1.2],
            'f2b' => match ($args[0] ?? 'status') {
                'status' => ['ok' => true, 'installed' => true, 'hardened' => Cache::get('fake.f2b.hardened', false), 'jails' => [
                    ['name' => 'sshd', 'failed_now' => 3, 'failed_total' => 18_432, 'banned_now' => count(Cache::get('fake.f2b.banned', ['198.51.100.23', '203.0.113.99'])), 'banned_total' => 412,
                        'banned' => Cache::get('fake.f2b.banned', ['198.51.100.23', '203.0.113.99']), 'bantime' => Cache::get('fake.f2b.hardened', false) ? 86400 : 600, 'maxretry' => 5],
                    ['name' => 'nginx-botsearch', 'failed_now' => 0, 'failed_total' => 920, 'banned_now' => 0, 'banned_total' => 37, 'banned' => [], 'bantime' => 3600, 'maxretry' => 2],
                ]],
                'ban' => (function () use ($args) { Cache::forever('fake.f2b.banned', [...Cache::get('fake.f2b.banned', ['198.51.100.23', '203.0.113.99']), $args[2]]); return ['ok' => true, 'ip' => $args[2], 'jail' => $args[1]]; })(),
                'unban' => (function () use ($args) { Cache::forever('fake.f2b.banned', array_values(array_diff(Cache::get('fake.f2b.banned', ['198.51.100.23', '203.0.113.99']), [$args[2]]))); return ['ok' => true, 'ip' => $args[2]]; })(),
                'harden' => (function () use ($args) { Cache::forever('fake.f2b.hardened', ($args[1] ?? '') !== 'off'); return ['ok' => true, 'hardened' => ($args[1] ?? '') !== 'off']; })(),
                default => ['ok' => false, 'error' => 'usage'],
            },
            'ports' => ['ok' => true, 'ports' => [
                ['proto' => 'tcp', 'port' => 22, 'public' => true, 'addresses' => ['0.0.0.0', '::'], 'process' => ['sshd']],
                ['proto' => 'tcp', 'port' => 25, 'public' => true, 'addresses' => ['0.0.0.0'], 'process' => ['master']],
                ['proto' => 'tcp', 'port' => 80, 'public' => true, 'addresses' => ['0.0.0.0', '::'], 'process' => ['nginx']],
                ['proto' => 'tcp', 'port' => 443, 'public' => true, 'addresses' => ['0.0.0.0', '::'], 'process' => ['nginx']],
                ['proto' => 'tcp', 'port' => 993, 'public' => true, 'addresses' => ['0.0.0.0', '::'], 'process' => ['dovecot']],
                ['proto' => 'tcp', 'port' => 3000, 'public' => false, 'addresses' => ['127.0.0.1'], 'process' => ['node']],
                ['proto' => 'tcp', 'port' => 3306, 'public' => false, 'addresses' => ['127.0.0.1'], 'process' => ['mysqld']],
                ['proto' => 'tcp', 'port' => 6379, 'public' => false, 'addresses' => ['127.0.0.1', '::1'], 'process' => ['redis-server']],
            ]],
            'ssh-logins' => ['ok' => true, 'logins' => [
                ['at' => now()->subDays(2)->subHours(3)->timestamp, 'method' => 'publickey', 'user' => 'deploy', 'ip' => '203.0.113.24'],
                ['at' => now()->subDay()->timestamp, 'method' => 'publickey', 'user' => 'deploy', 'ip' => '192.0.2.140'],
                ['at' => now()->subHours(5)->timestamp, 'method' => 'publickey', 'user' => 'deploy', 'ip' => '203.0.113.24'],
                ['at' => now()->subMinutes(12)->timestamp, 'method' => 'publickey', 'user' => 'deploy', 'ip' => '203.0.113.24'],
            ]],
            'disk-usage' => $this->disk(),
            'log-files' => ['ok' => true, 'files' => [
                ['name' => 'access.log', 'bytes' => 2_811_904, 'modified' => now()->subSeconds(4)->timestamp],
                ['name' => 'demo-shop.com.access.log', 'bytes' => 9_437_184, 'modified' => now()->subSeconds(2)->timestamp],
                ['name' => 'demo-shop.com.error.log', 'bytes' => 48_128, 'modified' => now()->subMinutes(37)->timestamp],
                ['name' => 'error.log', 'bytes' => 12_288, 'modified' => now()->subHours(3)->timestamp],
            ]],
            'log-read' => $this->logRead($args),
            'log-stats' => $this->logStats(),
            'env-read' => $this->envRead($args[0] ?? ''),
            'env-write' => $this->envWrite($input ?? []),
            'env-restore' => $this->envWrite(['path' => $input['path'] ?? '', 'content' => Cache::get('fake.env.prev.' . ($input['path'] ?? ''), '')], $input['version'] ?? null),
            'db-list' => ['ok' => true, 'databases' => Cache::get('fake.dbs', self::DATABASES)],
            'db-create' => $this->dbCreate($input ?? []),
            'db-dump' => $this->dbDump($args[0] ?? ''),
            'site-log' => ['ok' => true, 'lines' => ['(local development: no logs)']],
            'cert-list' => ['ok' => true, 'certificates' => $certs],
            'cert-issue' => $this->issue($certs, $input ?? []),
            'cert-show' => $this->certShow($certs, $args[0] ?? ''),
            'cert-csr' => $this->certCsr($certs, $input ?? []),
            'cert-install' => $this->certInstall($certs, $input ?? []),
            'cert-renew' => ['ok' => true, 'output' => 'Cert not yet due for renewal'],
            'dkim-show' => Cache::has('fake.dkim.' . ($args[0] ?? ''))
                ? ['ok' => true, 'exists' => true, 'selector' => 'default', 'host' => 'default._domainkey.' . $args[0], 'value' => 'v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAfake']
                : ['ok' => true, 'exists' => false],
            'dkim-generate' => $this->dkim($args[0] ?? ''),
            'mail-usage' => ['ok' => true, 'usage' => []],
            'mail-service' => match ($args[0] ?? 'status') {
                'off' => (Cache::forever('fake.mail-off', true) && Cache::forget('fake.webmail')) || true
                    ? ['ok' => true, 'on' => false, 'steps' => ['opendkim: stopped and disabled', 'dovecot: stopped and disabled', 'postfix: stopped and disabled', 'roundcube: removed (config and database kept)']] : [],
                'on' => Cache::forget('fake.mail-off') || true
                    ? ['ok' => true, 'on' => true, 'steps' => ['postfix: enabled and started', 'dovecot: enabled and started', 'opendkim: enabled and started']] : [],
                default => ['ok' => true, 'on' => ! Cache::get('fake.mail-off', false), 'webmail' => Cache::get('fake.webmail', false)],
            },
            'webmail' => ($args[0] ?? 'status') === 'install'
                ? (Cache::forever('fake.webmail', true) ? ['ok' => true, 'installed' => true, 'version' => '1.6.5', 'root' => '/var/lib/roundcube/public_html', 'php_socket' => '/run/php/php8.2-fpm.sock', 'acme_root' => '/var/www/html', 'output' => 'Setting up roundcube-core (1.6.5) ...'] : [])
                : ['ok' => true, 'installed' => Cache::get('fake.webmail', false), 'version' => Cache::get('fake.webmail') ? '1.6.5' : null,
                    'root' => Cache::get('fake.webmail') ? '/var/lib/roundcube/public_html' : null, 'php_socket' => '/run/php/php8.2-fpm.sock', 'acme_root' => '/var/www/html'],
            'mail-host' => ['ok' => true, 'host' => 'mail.' . ($input['domain'] ?? ''), 'cert_name' => 'mail.' . ($input['domain'] ?? ''),
                'steps' => ['certificate mail.' . ($input['domain'] ?? ''), 'postfix presents it', 'dovecot presents it']],
            'mail-queue' => ['ok' => true, 'queue' => []],
            'status' => ['ok' => true, 'mail_queue' => 0, 'helper_version' => config('panel.helper.version'), 'services' => array_fill_keys(
                ['nginx', 'php8.2-fpm', 'mariadb', 'postfix', 'dovecot', 'opendkim', 'redis-server', 'fail2ban', 'pdns'], 'active')],
            'service' => ['ok' => true, 'service' => $args[0] ?? '', 'state' => 'active', 'output' => ($args[0] ?? '') === 'nginx'
                ? "\$ nginx -t\n{$nginxOk}\n\n\$ systemctl reload nginx\n(no output)\n\n\$ systemctl status nginx\n● nginx.service - A high performance web server and a reverse proxy server\n     Active: active (running) since Mon 2026-11-30 08:12:41 UTC; 3 weeks 2 days ago\n   Main PID: 1123 (nginx)"
                : "\$ systemctl reload " . ($args[0] ?? '') . "\n(no output)\n\n\$ systemctl status " . ($args[0] ?? '') . "\n● " . ($args[0] ?? '') . ".service\n     Active: active (running) since Mon 2026-11-30 08:12:44 UTC; 3 weeks 2 days ago"],
            default => ['ok' => false, 'error' => "unknown command {$command}"],
        };
    }

    private function certShow(array $certs, string $name): array
    {
        $c = collect($certs)->firstWhere('name', $name);
        if (! $c) {
            return ['ok' => false, 'error' => "certificate '{$name}' does not exist"];
        }
        $source = $c['source'] ?? 'letsencrypt';
        $dir = $c['dir'] ?? dirname($c['cert_path']);
        $files = ['fullchain' => 'fullchain.pem', 'cert' => 'cert.pem'] + ($source === 'letsencrypt' ? ['chain' => 'chain.pem'] : []) + ['privkey' => 'privkey.pem'];
        $end = now()->addDays($c['days_left']);

        return ['ok' => true, 'name' => $name, 'dir' => $dir, 'source' => $source, 'meta' => $c['meta'] ?? [],
            'files' => array_map(fn ($f) => ['path' => "{$dir}/{$f}", 'real' => $source === 'letsencrypt' ? str_replace('/live/', '/archive/', "{$dir}/") . str_replace('.pem', '1.pem', $f) : null, 'bytes' => 1800], $files),
            'info' => ['subject' => 'CN=' . $c['domains'][0], 'issuer' => $source === 'cloudflare' ? 'CN=CloudFlare Origin Certificate,OU=CloudFlare Origin CA,O=CloudFlare\\, Inc.' : 'CN=R11,O=Let\'s Encrypt,C=US',
                'serial' => strtoupper(substr(sha1($name), 0, 32)), 'not_before' => $end->copy()->subDays(90)->format('M j H:i:s Y') . ' GMT',
                'not_after' => $end->format('M j H:i:s Y') . ' GMT', 'fingerprint' => implode(':', str_split(strtoupper(hash('sha256', $name)), 2)),
                'domains' => $c['domains'], 'key' => $source === 'letsencrypt' ? 'ECDSA 256 bit' : 'RSA 2048 bit'],
            'days_left' => $c['days_left'], 'pem' => "-----BEGIN CERTIFICATE-----\nMIIFakeCertificateForLocalDevelopment\n-----END CERTIFICATE-----\n",
            'used_by' => [], 'renewal' => $source === 'letsencrypt' ? "/etc/letsencrypt/renewal/{$name}.conf" : null];
    }

    private function certCsr(array $certs, array $input): array
    {
        $name = (string) ($input['name'] ?? '');
        if (collect($certs)->contains(fn ($c) => $c['name'] === $name && ($c['source'] ?? 'letsencrypt') === 'letsencrypt')) {
            return ['ok' => false, 'error' => "'{$name}' is a Let's Encrypt certificate name already; pick another name"];
        }
        Cache::forever("fake.csr.{$name}", $input['hostnames']);

        return ['ok' => true, 'name' => $name, 'hostnames' => $input['hostnames'], 'csr' => "-----BEGIN CERTIFICATE REQUEST-----\nMIIFake\n-----END CERTIFICATE REQUEST-----\n"];
    }

    private function certInstall(array $certs, array $input): array
    {
        $name = (string) ($input['name'] ?? '');
        if (! str_contains((string) ($input['certificate'] ?? ''), 'BEGIN CERTIFICATE')) {
            return ['ok' => false, 'error' => 'the certificate must be PEM text (-----BEGIN CERTIFICATE----- …)'];
        }
        $parsed = @openssl_x509_parse((string) $input['certificate']) ?: null;
        $domains = $parsed ? array_values(array_map(fn ($n) => substr(trim($n), 4), array_filter(explode(',', $parsed['extensions']['subjectAltName'] ?? ''), fn ($n) => str_starts_with(trim($n), 'DNS:'))))
            : Cache::pull("fake.csr.{$name}", ['example.com']);
        if ($parsed && ! $domains) {
            $domains = [strtolower($parsed['subject']['CN'] ?? $name)];
        }
        $days = $parsed ? (int) floor(($parsed['validTo_time_t'] - time()) / 86400) : (int) ($input['requested_validity'] ?? 5475);
        $dir = "/etc/ssl/ariya-panel/{$name}";
        $certs = array_values(array_filter($certs, fn ($c) => $c['name'] !== $name));
        $certs[] = ['name' => $name, 'domains' => $domains, 'source' => ($input['source'] ?? '') === 'cloudflare' ? 'cloudflare' : 'uploaded',
            'expires_at' => now()->addDays($days)->format('Y-m-d H:i:sP'), 'valid' => $days > 0, 'days_left' => $days,
            'dir' => $dir, 'cert_path' => "{$dir}/fullchain.pem", 'key_path' => "{$dir}/privkey.pem",
            'meta' => array_filter(['cloudflare_id' => $input['cloudflare_id'] ?? null, 'requested_validity' => $input['requested_validity'] ?? null])];
        Cache::forever('fake.certs', $certs);

        return ['ok' => true, 'name' => $name, 'dir' => $dir, 'domains' => $domains];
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

        return ['ok' => true, 'cert_name' => $name, 'domains' => $input['domains'], 'output' => "Saving debug log to /var/log/letsencrypt/letsencrypt.log\n"
            . "Requesting a certificate for " . implode(' and ', $input['domains']) . "\n\n"
            . "Successfully received certificate.\nCertificate is saved at: /etc/letsencrypt/live/{$name}/fullchain.pem\n"
            . "Key is saved at:         /etc/letsencrypt/live/{$name}/privkey.pem\nThis certificate expires on " . now()->addDays(89)->toDateString() . '.'];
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

    private function disk(): array
    {
        $gb = 1_073_741_824;

        return ['ok' => true, 'at' => now()->timestamp, 'disk' => ['size' => 150 * $gb, 'used' => 61 * $gb, 'free' => 89 * $gb], 'projects' => [
            ['name' => 'demo-shop', 'dir' => '/var/www/sites/demo-shop', 'bytes' => (int) (4.2 * $gb), 'hosted' => false, 'parts' => ['api/storage/app/public' => (int) (2.6 * $gb), 'nuxt/node_modules' => 690_000_000, 'api/vendor' => 210_000_000, '.git' => 160_000_000]],
            ['name' => 'demo-blog', 'dir' => '/var/www/sites/demo-blog', 'bytes' => (int) (1.1 * $gb), 'hosted' => false, 'parts' => ['storage/app/public' => 540_000_000, 'vendor' => 180_000_000, 'storage/logs' => 96_000_000]],
            ['name' => 'demo-company.com', 'dir' => '/var/www/hosted/demo-company.com', 'bytes' => 310_000_000, 'hosted' => true, 'parts' => ['public_html' => 300_000_000]],
        ], 'other' => ['Backups' => (int) (7.9 * $gb), 'MySQL data' => (int) (2.3 * $gb), 'All logs (/var/log)' => (int) (1.4 * $gb), 'nginx logs' => 420_000_000, 'Journal' => 380_000_000, 'apt cache' => 120_000_000]];
    }

    private function logLines(): array
    {
        $paths = ['/', '/products', '/api/products?page=2', '/cart', '/wp-login.php', '/api/orders', '/.env', '/images/hero.webp', '/api/checkout'];
        $codes = [200, 200, 200, 304, 404, 200, 404, 200, 502];
        $lines = [];
        for ($i = 0; $i < 60; $i++) {
            $t = now()->subSeconds((60 - $i) * 17)->format('d/M/Y:H:i:s O');
            $k = ($i * 7) % 9;
            $ip = ['203.0.113.24', '198.51.100.7', '192.0.2.81', '203.0.113.66'][$i % 4];
            $lines[] = "{$ip} - - [{$t}] \"" . ($k === 8 ? 'POST' : 'GET') . " {$paths[$k]} HTTP/2.0\" {$codes[$k]} " . (1200 + $i * 37) . ' "-" "Mozilla/5.0 (demo)"';
        }

        return $lines;
    }

    private function logRead(array $args): array
    {
        $lines = $this->logLines();
        $q = strtolower(implode(' ', array_slice($args, 2)));
        if (preg_match('/^status:([1-5])(xx|\d\d)$/', $q, $m)) {
            $want = $m[1] . ($m[2] === 'xx' ? '' : $m[2]);
            $lines = array_values(array_filter($lines, fn ($l) => preg_match('/" (\d{3}) /', $l, $c) && str_starts_with($c[1], $want)));
        } elseif ($q !== '') {
            $lines = array_values(array_filter($lines, fn ($l) => collect(explode(' ', $q))->every(fn ($w) => str_contains(strtolower($l), $w))));
        }

        return ['ok' => true, 'lines' => array_slice($lines, -(int) ($args[1] ?? 200)), 'matched' => count($lines), 'bytes' => 9_437_184];
    }

    private function logStats(): array
    {
        return ['ok' => true, 'lines' => 50000, 'requests' => 48_212, 'first' => now()->subHours(19)->format('d/M/Y:H:i:s O'), 'last' => now()->format('d/M/Y:H:i:s O'),
            'status' => ['2xx' => 41_380, '3xx' => 3_904, '4xx' => 2_771, '5xx' => 157],
            'not_found' => [['key' => '/wp-login.php', 'count' => 812], ['key' => '/.env', 'count' => 406], ['key' => '/favicon.png', 'count' => 233], ['key' => '/old-catalog', 'count' => 61]],
            'errors' => [['key' => '502 POST /api/checkout', 'count' => 131], ['key' => '504 GET /api/reports/export', 'count' => 26]],
            'ips' => [['key' => '203.0.113.24', 'count' => 6_120], ['key' => '198.51.100.7', 'count' => 3_402], ['key' => '192.0.2.81', 'count' => 1_877]]];
    }

    private function envRead(string $path): array
    {
        if (! in_array($path, ['/var/www/sites/demo-shop/api/.env', '/var/www/sites/demo-shop/nuxt/.env', '/var/www/sites/demo-blog/.env'], true)) {
            return ['ok' => false, 'error' => 'not a .env file'];
        }
        $default = "APP_NAME=\"Demo Shop\"\nAPP_ENV=production\nAPP_KEY=base64:Zm9vYmFyZGVtb2tleWZvcnRoZWd1aWRlMTIzNDU2\nAPP_DEBUG=false\nAPP_URL=https://api.demo-shop.com\n\n"
            . "DB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_DATABASE=demo_shop\nDB_USERNAME=demo_shop\nDB_PASSWORD=demo-not-a-real-password\n\n"
            . "QUEUE_CONNECTION=database\nMAIL_MAILER=smtp\nMAIL_HOST=mail.demo-shop.com\nMAIL_PASSWORD=another-demo-secret\nSTRIPE_SECRET=sk_test_demo1234567890\n";

        return ['ok' => true, 'path' => $path, 'content' => Cache::get('fake.env.' . $path, $default), 'versions' => Cache::get('fake.env.versions.' . $path, [])];
    }

    private function envWrite(array $input, ?string $restored = null): array
    {
        $path = (string) ($input['path'] ?? '');
        $cur = $this->envRead($path);
        if (! $cur['ok']) {
            return $cur;
        }
        $stamp = now()->format('Y-m-d_His');
        Cache::forever('fake.env.prev.' . $path, $cur['content']);
        Cache::forever('fake.env.versions.' . $path, array_slice([$stamp, ...$cur['versions']], 0, 20));
        Cache::forever('fake.env.' . $path, (string) $input['content']);

        return ['ok' => true, 'path' => $path, 'backup' => $stamp, 'restored' => $restored];
    }
}
