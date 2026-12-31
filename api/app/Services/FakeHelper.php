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

    /** Demo processes: a busy shop on PHP-FPM, MariaDB, a Node app, nginx, a nightly backup. */
    private function procList(): array
    {
        $boot = now()->subDays(41)->timestamp;
        $p = fn (int $pid, int $ppid, string $user, string $comm, string $cmd, float $cpu, int $mb, string $kind, string $group, ?string $unit, int $time, int $ago, int $threads = 1, string $state = 'S', int $nice = 0) => [
            'pid' => $pid, 'ppid' => $ppid, 'user' => $user, 'state' => $state, 'cpu' => $cpu, 'rss' => $mb << 20, 'mem' => round($mb / 327.68, 1),
            'threads' => $threads, 'nice' => $nice, 'start' => ($boot ? 3_000_000 + $pid : 0), 'started_at' => now()->subSeconds($ago)->timestamp,
            'time' => $time, 'comm' => $comm, 'cmd' => $cmd, 'kind' => $kind, 'group' => $group, 'unit' => $unit];
        $list = [
            $p(2311, 1102, 'www-data', 'php-fpm8.2', 'php-fpm: pool www', 71.3, 96, 'php', 'demo-shop', 'php8.2-fpm.service', 5_412, 3_600, 1, 'R'),
            $p(2312, 1102, 'www-data', 'php-fpm8.2', 'php-fpm: pool www', 48.9, 91, 'php', 'demo-shop', 'php8.2-fpm.service', 4_980, 3_550, 1, 'R'),
            $p(1840, 1, 'mysql', 'mariadbd', '/usr/sbin/mariadbd', 33.6, 640, 'service', 'mariadb', 'mariadb.service', 98_220, 41 * 86400, 38),
            $p(2318, 1102, 'www-data', 'php-fpm8.2', 'php-fpm: pool www', 21.0, 88, 'php', 'demo-blog', 'php8.2-fpm.service', 2_102, 3_400),
            $p(3120, 2990, 'deploy', 'node', 'node /var/www/sites/demo-shop/nuxt/.output/server/index.mjs', 12.4, 236, 'pm2', 'demo-shop:3001', 'pm2-deploy.service', 30_514, 6 * 86400, 11),
            $p(5120, 5101, 'root', 'gzip', 'gzip -6', 9.0, 3, 'service', 'cron', 'cron.service', 41, 45, 1, 'R', 10),
            $p(1201, 1, 'root', 'nginx', 'nginx: master process /usr/sbin/nginx -g daemon on; master_process on;', 0.0, 9, 'service', 'nginx', 'nginx.service', 12, 41 * 86400),
            $p(1205, 1201, 'www-data', 'nginx', 'nginx: worker process', 3.2, 21, 'service', 'nginx', 'nginx.service', 3_840, 41 * 86400),
            $p(1102, 1, 'root', 'php-fpm8.2', 'php-fpm: master process (/etc/php/8.2/fpm/php-fpm.conf)', 0.0, 34, 'service', 'php8.2-fpm', 'php8.2-fpm.service', 802, 41 * 86400),
            $p(1450, 1, 'redis', 'redis-server', '/usr/bin/redis-server 127.0.0.1:6379', 0.6, 18, 'service', 'redis-server', 'redis-server.service', 4_310, 41 * 86400, 5),
            $p(2990, 1, 'deploy', 'PM2 v5.4.2: God', 'PM2 v5.4.2: God Daemon (/home/deploy/.pm2)', 0.2, 62, 'service', 'pm2-deploy', 'pm2-deploy.service', 1_204, 41 * 86400, 11),
            $p(980, 1, 'root', 'sshd', 'sshd: /usr/sbin/sshd -D [listener] 0 of 10-100 startups', 0.0, 8, 'service', 'ssh', 'ssh.service', 31, 41 * 86400),
            $p(1, 0, 'root', 'systemd', '/sbin/init', 0.0, 12, 'service', 'init', null, 640, 41 * 86400),
            $p(45, 2, 'root', 'kswapd0', '[kswapd0]', 0.0, 0, 'kernel', 'Kernel', null, 88, 41 * 86400),
        ];
        foreach (Cache::get('fake.proc.gone', []) as $pid) {
            $list = array_values(array_filter($list, fn ($x) => $x['pid'] !== $pid));
        }

        return $list;
    }

    private function procFind(string $pid, ?string $start = null): ?array
    {
        foreach ($this->procList() as $p) {
            if ((string) $p['pid'] === $pid && ($start === null || (string) $p['start'] === $start)) {
                return $p;
            }
        }

        return null;
    }

    private function procTop(): array
    {
        $procs = $this->procList();
        $groups = [];
        foreach ($procs as $p) {
            $g = &$groups[$p['kind'] . ':' . $p['group']];
            $g ??= ['kind' => $p['kind'], 'name' => $p['group'], 'cpu' => 0.0, 'rss' => 0, 'count' => 0];
            $g['cpu'] += $p['cpu'];
            $g['rss'] += $p['rss'];
            $g['count']++;
            unset($g);
        }
        $groups = array_values($groups);
        foreach ($groups as &$g) {
            $g['cpu'] = round($g['cpu'], 1);
            $g['share'] = round($g['cpu'] / 8, 1);
        }
        unset($g);
        usort($groups, fn ($a, $b) => $b['cpu'] <=> $a['cpu']);
        usort($procs, fn ($a, $b) => [$b['cpu'], $b['rss']] <=> [$a['cpu'], $a['rss']]);
        $gb = 1024 ** 3;

        return ['ok' => true, 'interval' => 1.0, 'cores' => 8,
            'cpu' => ['busy' => 27.6, 'user' => 23.9, 'system' => 3.1, 'iowait' => 0.4, 'steal' => 0.2, 'nice' => 1.1],
            'per_core' => [44.0, 51.5, 31.0, 18.2, 27.9, 12.0, 22.4, 13.8], 'load' => [2.41, 2.13, 1.97], 'uptime' => 41 * 86400 + 5 * 3600,
            'memory' => ['total' => 32 * $gb, 'available' => (int) (20.4 * $gb), 'used' => (int) (11.6 * $gb), 'cached' => 9 * $gb, 'swap_total' => 2 * $gb, 'swap_used' => 0],
            'pressure' => ['cpu' => 4.2, 'io' => 0.3, 'memory' => 0.0],
            'tasks' => ['total' => 231, 'running' => 4, 'sleeping' => 227, 'disk_wait' => 0, 'zombie' => 0, 'stopped' => 0],
            'groups' => $groups, 'processes' => $procs];
    }

    private function procShow(string $pid): array
    {
        $p = $this->procFind($pid);
        if (! $p) {
            return ['ok' => false, 'error' => "process {$pid} has ended"];
        }
        $db = $p['comm'] === 'mariadbd';
        $nice = Cache::get("fake.proc.nice.{$pid}");
        if ($nice !== null) {
            $p['nice'] = $nice;
        }

        return ['ok' => true, 'process' => $p, 'exe' => $db ? '/usr/sbin/mariadbd' : ($p['comm'] === 'node' ? '/usr/bin/node' : '/usr/sbin/' . $p['comm']),
            'cwd' => $p['kind'] === 'pm2' ? '/var/www/sites/demo-shop/nuxt' : '/', 'cmdline' => $p['cmd'],
            'status' => ['State' => $p['state'], 'VmRSS' => ($p['rss'] >> 10) . ' kB', 'VmSwap' => '0 kB', 'VmPeak' => null, 'VmSize' => null,
                'voluntary_ctxt_switches' => '18211', 'nonvoluntary_ctxt_switches' => '904'],
            'user_time' => (int) ($p['time'] * 0.9), 'system_time' => (int) ($p['time'] * 0.1), 'wchan' => $p['state'] === 'S' ? 'ep_poll' : null,
            'io' => ['read_total' => 52_428_800, 'write_total' => 9_437_184, 'read_rate' => $db ? 1_048_576 : 0, 'write_rate' => $db ? 262_144 : 4_096],
            'fds' => ['total' => 23, 'files' => $p['kind'] === 'php' ? ["/var/www/sites/{$p['group']}/api/storage/logs/laravel.log", "/var/www/sites/{$p['group']}/api/storage/framework/sessions/Qm3x9"] : ['/var/log/nginx/access.log'],
                'sockets' => 6, 'pipes' => 2, 'other' => 13],
            'threads' => [['tid' => $p['pid'], 'name' => $p['comm'], 'state' => $p['state'], 'cpu' => $p['cpu'], 'time' => $p['time']]],
            'thread_count' => $p['threads'],
            'parents' => $p['ppid'] > 1 ? [['pid' => $p['ppid'], 'comm' => 'php-fpm8.2', 'user' => 'root', 'cmd' => 'php-fpm: master process (/etc/php/8.2/fpm/php-fpm.conf)'],
                ['pid' => 1, 'comm' => 'systemd', 'user' => 'root', 'cmd' => '/sbin/init']] : [['pid' => 1, 'comm' => 'systemd', 'user' => 'root', 'cmd' => '/sbin/init']],
            'children' => $p['pid'] === 1102 ? array_map(fn ($c) => ['pid' => $c['pid'], 'comm' => $c['comm'], 'state' => $c['state'], 'rss' => $c['rss'], 'start' => $c['start'],
                'time' => $c['time'], 'cmd' => $c['cmd']], array_values(array_filter($this->procList(), fn ($c) => $c['ppid'] === 1102))) : [],
            'child_count' => $p['pid'] === 1102 ? 3 : 0,
            'connections' => [['proto' => 'tcp', 'state' => 'ESTAB', 'local' => '127.0.0.1:41822', 'peer' => '127.0.0.1:3306']],
            'queries' => $db ? [
                ['id' => 48211, 'user' => 'demo_shop', 'host' => 'localhost', 'db' => 'demo_shop', 'command' => 'Query', 'seconds' => 14, 'state' => 'Sending data',
                    'query' => "SELECT * FROM orders WHERE status = 'paid' AND notes LIKE '%gift%' ORDER BY created_at DESC"],
                ['id' => 48230, 'user' => 'demo_blog', 'host' => 'localhost', 'db' => 'demo_blog', 'command' => 'Query', 'seconds' => 0, 'state' => 'Statistics',
                    'query' => 'SELECT id, title FROM posts WHERE published = 1 LIMIT 10'],
            ] : null,
            'queries_error' => null,
            'protected' => $p['pid'] === 1 ? 'a kernel or init process' : ($p['comm'] === 'sshd' ? 'the SSH server itself (your way in); restart the ssh service instead' : null),
            'strace' => true];
    }

    private function procTrace(array $args): array
    {
        if (($args[0] ?? '') === 'install') {
            return ['ok' => true, 'installed' => true];
        }
        $p = $this->procFind($args[0] ?? '', $args[1] ?? null);
        if (! $p) {
            return ['ok' => false, 'error' => 'process ' . ($args[0] ?? '') . ' has ended (its PID now belongs to another process)'];
        }
        $dir = "/var/www/sites/{$p['group']}/api";

        return ['ok' => true, 'installed' => true, 'seconds' => 5.0, 'pids' => [$p['pid']], 'calls' => 4_812,
            'summary' => [
                ['name' => 'poll', 'calls' => 212, 'errors' => 0, 'seconds' => 2.418],
                ['name' => 'read', 'calls' => 1_904, 'errors' => 0, 'seconds' => 0.912],
                ['name' => 'newfstatat', 'calls' => 1_288, 'errors' => 414, 'seconds' => 0.041],
                ['name' => 'openat', 'calls' => 611, 'errors' => 37, 'seconds' => 0.028],
                ['name' => 'write', 'calls' => 640, 'errors' => 0, 'seconds' => 0.019],
                ['name' => 'futex', 'calls' => 157, 'errors' => 0, 'seconds' => 0.004],
            ],
            'files' => [['path' => "{$dir}/storage/framework/sessions/Qm3x9", 'count' => 96], ['path' => "{$dir}/vendor/autoload.php", 'count' => 48],
                ['path' => "{$dir}/storage/logs/laravel.log", 'count' => 31]],
            'lines' => ["{$p['pid']} 10:41:07.120311 openat(AT_FDCWD, \"{$dir}/storage/framework/sessions/Qm3x9\", O_RDWR|O_CREAT, 0644) = 9 <0.000041>",
                "{$p['pid']} 10:41:07.120402 flock(9, LOCK_EX) = 0 <0.000006>",
                "{$p['pid']} 10:41:07.121907 sendto(7, \"\\3SELECT * FROM `products` WHERE\"..., 120, MSG_DONTWAIT, NULL, 0) = 120 <0.000018>",
                "{$p['pid']} 10:41:07.122011 poll([{fd=7, events=POLLIN|POLLERR|POLLHUP}], 1, 86400000) = 1 ([{fd=7, revents=POLLIN}]) <0.481220>"],
            'truncated' => false];
    }

    private function procSignal(array $args): array
    {
        $p = $this->procFind($args[0] ?? '', $args[1] ?? null);
        if (! $p) {
            return ['ok' => false, 'error' => 'process ' . ($args[0] ?? '') . ' has ended (its PID now belongs to another process)'];
        }
        if ($p['pid'] === 1 || $p['comm'] === 'sshd') {
            return ['ok' => false, 'error' => "process {$p['pid']} ({$p['comm']}) is not signalled from the panel: " . ($p['pid'] === 1 ? 'a kernel or init process' : 'the SSH server itself (your way in); restart the ssh service instead')];
        }
        $gone = in_array($args[2] ?? '', ['TERM', 'KILL'], true);
        if ($gone) {
            Cache::forever('fake.proc.gone', [...Cache::get('fake.proc.gone', []), $p['pid']]);
        }

        return ['ok' => true, 'pid' => $p['pid'], 'comm' => $p['comm'], 'signal' => $args[2] ?? '', 'running' => ! $gone, 'state' => $gone ? null : 'T'];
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
            'proc-top' => $this->procTop(),
            'proc-usage' => ['ok' => true, 'seconds' => 60, 'cores' => 8, 'cpu' => 34.0, 'groups' => [
                ['kind' => 'php', 'name' => 'demo-shop', 'cpu' => 151.2, 'share' => 18.9, 'rss' => 412 << 20, 'count' => 9],
                ['kind' => 'service', 'name' => 'mariadb', 'cpu' => 68.0, 'share' => 8.5, 'rss' => 640 << 20, 'count' => 1],
                ['kind' => 'pm2', 'name' => 'demo-shop:3001', 'cpu' => 24.8, 'share' => 3.1, 'rss' => 236 << 20, 'count' => 1],
            ]],
            'proc-show' => $this->procShow($args[0] ?? ''),
            'proc-trace' => $this->procTrace($args),
            'proc-signal' => $this->procSignal($args),
            'proc-nice' => ($p = $this->procFind($args[0] ?? '', $args[1] ?? null)) && (Cache::forever('fake.proc.nice.' . $p['pid'], (int) ($args[2] ?? 0)) || true) ? ['ok' => true, 'pid' => $p['pid'], 'comm' => $p['comm'], 'nice' => (int) ($args[2] ?? 0), 'threads' => $p['threads']]
                : ['ok' => false, 'error' => 'process ' . ($args[0] ?? '') . ' has ended (its PID now belongs to another process)'],
            'proc-sql-kill' => ['ok' => true, 'id' => (int) ($args[0] ?? 0)],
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
