<?php

namespace App\Services;

use Symfony\Component\Process\Process;

/**
 * The Node apps pm2 runs for the panel user. pm2 belongs to that same user (the
 * one PHP-FPM runs as), so no root is involved: the panel talks to the user's own
 * pm2 daemon, found through PANEL_PM2_BIN and PANEL_PM2_HOME (deploy.sh sets both).
 *
 * Processes follow the server's "<Name>:<port>" naming (Otlub:3001), which is
 * where the Port column comes from.
 */
class Pm2
{
    public const ACTIONS = ['restart', 'reload', 'stop', 'start'];

    /** @return array<int, array<string, mixed>> */
    public function list(): array
    {
        if ($this->fake()) {
            return $this->demo();
        }

        $json = $this->run(['jlist']);
        // pm2 may print a banner or warnings before the JSON array.
        $start = strpos($json, '[');
        $apps = $start === false ? null : json_decode(substr($json, $start), true);
        if (! is_array($apps)) {
            throw new HelperException('pm2 did not return a process list. Check PANEL_PM2_BIN and PANEL_PM2_HOME.');
        }

        return array_map(fn (array $p) => $this->row($p), $apps);
    }

    public function find(int $id): ?array
    {
        foreach ($this->list() as $app) {
            if ($app['id'] === $id) {
                return $app;
            }
        }

        return null;
    }

    /** The panel's own front end: it may be restarted, never stopped. */
    public function isSelf(array $app): bool
    {
        return $app['name'] === config('panel.pm2.self');
    }

    public function action(int $id, string $action): array
    {
        $app = $this->find($id) ?? throw new HelperException("pm2 has no process {$id}.");
        if (! in_array($action, self::ACTIONS, true)) {
            throw new HelperException("Unknown pm2 action {$action}.");
        }
        if ($action === 'stop' && $this->isSelf($app)) {
            throw new HelperException('This is the panel itself; stopping it would take the panel offline. Restart it instead.');
        }
        if ($this->fake()) {
            Activity::trace("pm2 {$action} {$id} --update-env", true, "[PM2] Applying action {$action}ProcessId on app [{$id}](ids: [ '{$id}' ])\n[PM2] [{$app['name']}]({$id}) ✓", 412);
        } else {
            $this->run([$action, (string) $id, '--update-env']);
            $this->run(['save']);
        }

        return $app;
    }

    /** Laravel queue workers (pm2 apps running artisan queue:work or horizon). */
    public function workers(): array
    {
        return array_values(array_filter($this->list(), fn ($a) => $a['worker']));
    }

    public function startWorker(string $dir, string $name, ?string $queue, int $tries): void
    {
        $php = Artisan::php();
        $args = ['start', $php, '--name', $name, '--cwd', $dir, '--interpreter', 'none', '--time', '--', 'artisan', 'queue:work',
            '--sleep=3', "--tries={$tries}", '--max-time=3600', ...($queue ? ["--queue={$queue}"] : [])];
        if ($this->fake()) {
            $demo = cache('fake.workers', []);
            $demo[] = ['name' => $name, 'cwd' => $dir, 'args' => array_slice($args, 11)];
            cache()->forever('fake.workers', $demo);
            Activity::trace('pm2 ' . implode(' ', array_slice($args, 0, 3)) . ' …', true, "[PM2] Starting {$php} in fork_mode (1 instance)\n[PM2] Done.", 380);

            return;
        }
        $this->run($args);
        $this->run(['save']);
    }

    public function deleteWorker(int $id): array
    {
        $app = $this->find($id) ?? throw new HelperException("pm2 has no process {$id}.");
        if (! $app['worker']) {
            throw new HelperException('Only queue workers are removed here.');
        }
        if ($this->fake()) {
            cache()->forever('fake.workers', array_values(array_filter(cache('fake.workers', []), fn ($w) => $w['name'] !== $app['name'])));
        } else {
            $this->run(['delete', (string) $id]);
            $this->run(['save']);
        }

        return $app;
    }

    /** @return array{out: array<int, string>, err: array<int, string>} */
    public function logs(array $app, int $lines = 200): array
    {
        if ($this->fake()) {
            return ['out' => ['Listening on http://127.0.0.1:' . ($app['port'] ?? 3000)], 'err' => []];
        }

        return ['out' => $this->tail($app['out_log']), 'err' => $this->tail($app['err_log'])];
    }

    private function tail(?string $path, int $lines = 200): array
    {
        if (! $path || ! is_readable($path)) {
            return [];
        }
        $size = filesize($path);
        $fh = fopen($path, 'r');
        fseek($fh, max(0, $size - 256 * 1024));
        $text = stream_get_contents($fh);
        fclose($fh);

        return array_slice(preg_split('/\r?\n/', rtrim($text)), -$lines);
    }

    private function row(array $p): array
    {
        $env = $p['pm2_env'] ?? [];
        $name = (string) ($p['name'] ?? '');
        $port = preg_match('/:(\d{2,5})$/', $name, $m) ? (int) $m[1]
            : (int) ($env['env']['PORT'] ?? $env['PORT'] ?? 0);

        return [
            'id' => (int) ($p['pm_id'] ?? 0),
            'name' => $name,
            'port' => $port ?: null,
            'status' => (string) ($env['status'] ?? 'unknown'),
            'pid' => $p['pid'] ?? null,
            'uptime_since' => isset($env['pm_uptime']) && ($env['status'] ?? '') === 'online' ? (int) ($env['pm_uptime'] / 1000) : null,
            'restarts' => (int) ($env['restart_time'] ?? 0),
            'cpu' => (float) ($p['monit']['cpu'] ?? 0),
            'memory' => (int) ($p['monit']['memory'] ?? 0),
            'user' => $env['username'] ?? null,
            'cwd' => $env['pm_cwd'] ?? null,
            'script' => $env['pm_exec_path'] ?? null,
            'out_log' => $env['pm_out_log_path'] ?? null,
            'err_log' => $env['pm_err_log_path'] ?? null,
            'args' => array_values(array_map('strval', (array) ($env['args'] ?? []))),
            'worker' => in_array('queue:work', array_map('strval', (array) ($env['args'] ?? [])), true) || in_array('horizon', array_map('strval', (array) ($env['args'] ?? [])), true),
        ];
    }

    private function run(array $args): string
    {
        $bin = config('panel.pm2.bin');
        $process = new Process([$bin, ...$args], null, [
            'PM2_HOME' => config('panel.pm2.home'),
            'HOME' => dirname((string) config('panel.pm2.home')),
            // pm2 is a node script (#!/usr/bin/env node): node sits next to it under nvm.
            'PATH' => dirname($bin) . ':/usr/local/bin:/usr/bin:/bin',
        ]);
        $process->setTimeout(60);
        $started = hrtime(true);
        $process->run();
        if ($args[0] !== 'jlist') {
            Activity::trace('pm2 ' . implode(' ', $args), $process->isSuccessful(),
                $this->clean($process->getOutput() . $process->getErrorOutput()), (int) ((hrtime(true) - $started) / 1e6));
        }
        if (! $process->isSuccessful()) {
            throw new HelperException('pm2 ' . $args[0] . ' failed: ' . mb_substr(trim($process->getErrorOutput() ?: $process->getOutput()), 0, 800));
        }

        return $process->getOutput();
    }

    /** pm2 output without colour codes or its box-drawing process table. */
    private function clean(string $text): string
    {
        $text = preg_replace('/\e\[[0-9;]*m/', '', $text);
        $lines = array_filter(explode("\n", $text), fn ($l) => ! preg_match('/^[\s│┌┐└┘├┤┬┴┼─]*$|^[│┌└├]/u', $l));

        return implode("\n", $lines);
    }

    private function fake(): bool
    {
        return config('panel.helper.mode') === 'fake';
    }

    private function demo(): array
    {
        $since = now()->subDays(12)->timestamp;
        $cwd = ['DemoShop' => 'demo-shop/nuxt', 'DemoCrm' => 'demo-crm', 'DemoDocs' => 'demo-docs/nuxt'];
        $row = fn ($id, $name, $status, $mem, $restarts) => [
            'id' => $id, 'name' => $name, 'port' => (int) substr(strrchr($name, ':'), 1), 'status' => $status,
            'pid' => $status === 'online' ? 41000 + $id : null, 'uptime_since' => $status === 'online' ? $since : null,
            'restarts' => $restarts, 'cpu' => $status === 'online' ? 0.3 : 0, 'memory' => $mem, 'user' => 'deploy',
            'cwd' => '/var/www/sites/' . ($cwd[strtok($name, ':')] ?? 'demo'), 'script' => '.output/server/index.mjs', 'out_log' => null, 'err_log' => null,
            'args' => [], 'worker' => false,
        ];

        return [
            $row(0, 'DemoShop:3000', 'online', 182_000_000, 2),
            $row(1, 'DemoCrm:3001', 'online', 141_000_000, 0),
            $row(2, 'DemoDocs:3002', 'stopped', 0, 5),
            $row(3, 'AriyaCpanel:3120', 'online', 96_000_000, 0),
            ...array_map(fn ($w, $i) => ['id' => 10 + $i, 'name' => $w['name'], 'port' => null, 'status' => 'online', 'pid' => 42010 + $i, 'uptime_since' => now()->subHours(5 + $i)->timestamp,
                'restarts' => 0, 'cpu' => 0.1, 'memory' => 64_000_000, 'user' => 'deploy', 'cwd' => $w['cwd'], 'script' => '/usr/bin/php8.2', 'out_log' => null, 'err_log' => null,
                'args' => $w['args'], 'worker' => true], cache('fake.workers', [['name' => 'demo-shop-queue', 'cwd' => '/var/www/sites/demo-shop/api', 'args' => ['artisan', 'queue:work', '--sleep=3', '--tries=3', '--max-time=3600']]]),
                array_keys(cache('fake.workers', [0]))),
        ];
    }
}
