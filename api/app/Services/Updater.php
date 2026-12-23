<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

/**
 * Updates the panel from its git remote (the public GitHub repository).
 *
 *   check()  git fetch + compare HEAD with the upstream branch (cached for an hour;
 *            the scheduler refreshes it hourly, the Updates screen on demand)
 *   start()  runs `php artisan panel:update` detached, which runs server/update.sh
 *            --auto as the panel user: git pull, deploy (composer, migrations, Nuxt
 *            build, pm2 reload)
 *
 * The root helper is the one part an update cannot install by itself: that needs
 * `sudo bash server/setup-root.sh`. update.sh deploys everything else and the panel
 * keeps warning until the helper matches (see ServerHelper::outdated()).
 */
class Updater
{
    public function root(): string
    {
        return dirname(base_path());
    }

    public function isGit(): bool
    {
        return is_dir($this->root() . '/.git');
    }

    public function installed(): array
    {
        return [
            'version' => config('panel.version'),
            'commit' => $this->fake() ? 'a1b2c3d' : (trim($this->git(['rev-parse', '--short', 'HEAD'], false)) ?: null),
        ];
    }

    /** @return array{available: bool, version: ?string, behind: int, changes: array, helper_changed: bool, checked_at: ?string, error: ?string} */
    public function check(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('panel.update.check');
        }

        return Cache::remember('panel.update.check', 3600, fn () => $this->fetch());
    }

    private function fetch(): array
    {
        $none = ['available' => false, 'version' => null, 'behind' => 0, 'changes' => [], 'helper_changed' => false,
            'checked_at' => now()->toIso8601String(), 'error' => null];

        if ($this->fake()) {
            return ['available' => true, 'version' => $this->demoNext(), 'behind' => 3, 'helper_changed' => false,
                'checked_at' => now()->toIso8601String(), 'error' => null, 'changes' => [
                    ['commit' => 'f3e9a21', 'subject' => 'Sites: bulk SSL renew'],
                    ['commit' => '8c41d07', 'subject' => 'Email: per-account quota'],
                    ['commit' => '2b7e5f4', 'subject' => 'Faster DNS checks'],
                ]];
        }
        if (! $this->isGit()) {
            return ['error' => 'This install is not a git checkout, so it cannot update itself. Clone the repository (see README) to enable updates.'] + $none;
        }

        try {
            $this->git(['fetch', '--quiet', '--tags', 'origin'], true, 90);
            $upstream = trim($this->git(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}'], false)) ?: 'origin/main';
            $behind = (int) trim($this->git(['rev-list', '--count', "HEAD..{$upstream}"]));
            $changes = array_values(array_filter(array_map(function ($line) {
                [$commit, $subject] = array_pad(explode("\t", $line, 2), 2, '');

                return $commit ? ['commit' => $commit, 'subject' => $subject] : null;
            }, explode("\n", trim($this->git(['log', '--format=%h%x09%s', '-n', '30', "HEAD..{$upstream}"]))))));
            $helper = $this->gitOk(['diff', '--quiet', 'HEAD', $upstream, '--', 'server/cpanel-helper', 'server/setup-root.sh']) === false;

            return [
                'available' => $behind > 0,
                'version' => trim($this->git(['show', "{$upstream}:VERSION"], false)) ?: null,
                'behind' => $behind,
                'changes' => $changes,
                'helper_changed' => $behind > 0 && $helper,
                'checked_at' => now()->toIso8601String(),
                'error' => null,
            ];
        } catch (HelperException $e) {
            return ['error' => $e->getMessage()] + $none;
        }
    }

    /** @return array{status: string, started_at?: string, finished_at?: string, from?: string, to?: string, by?: ?int, pid?: int, message?: string} */
    public function state(): array
    {
        $state = json_decode((string) @file_get_contents($this->stateFile()), true) ?: ['status' => 'idle'];
        // A run whose process vanished (server rebooted mid-update) is not still running.
        if (($state['status'] ?? '') === 'running' && isset($state['pid']) && ! $this->fake() && ! file_exists("/proc/{$state['pid']}")) {
            $state['status'] = 'failed';
            $state['message'] = 'The update process stopped unexpectedly. See the log.';
        }

        return $state;
    }

    public function writeState(array $state): void
    {
        @mkdir(dirname($this->stateFile()), 0775, true);
        file_put_contents($this->stateFile(), json_encode($state, JSON_PRETTY_PRINT));
    }

    public function logTail(int $lines = 80): array
    {
        $text = (string) @file_get_contents($this->logFile());

        return $text === '' ? [] : array_slice(explode("\n", rtrim($text)), -$lines);
    }

    /** Start an update in the background; the caller returns at once. */
    public function start(?int $adminId): void
    {
        if ($this->state()['status'] === 'running') {
            throw new HelperException('An update is already running.');
        }
        if (! $this->fake() && ! $this->isGit()) {
            throw new HelperException($this->check()['error'] ?? 'Not a git checkout.');
        }
        $this->writeState(['status' => 'running', 'started_at' => now()->toIso8601String(), 'from' => config('panel.version'), 'by' => $adminId]);
        file_put_contents($this->logFile(), '');

        // The same PHP that serves the panel (PHP_BINARY is php-fpm under FPM).
        $versioned = PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $php = PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server' ? PHP_BINARY : (is_executable($versioned) ? $versioned : PHP_BINDIR . '/php');
        $cmd = 'setsid nohup ' . escapeshellarg($php) . ' artisan panel:update' . ($adminId ? ' --by=' . (int) $adminId : '')
            . ' > /dev/null 2>&1 < /dev/null &';
        Process::fromShellCommandline($cmd, base_path(), $this->env())->run();
    }

    /** Environment for git / update.sh: the panel user's home and its nvm node, pnpm and pm2. */
    public function env(): array
    {
        $home = dirname((string) config('panel.pm2.home'));
        $bin = dirname((string) config('panel.pm2.bin'));

        return ['HOME' => $home, 'PATH' => ($bin !== '.' ? "{$bin}:" : '') . '/usr/local/bin:/usr/bin:/bin', 'GIT_TERMINAL_PROMPT' => '0'];
    }

    /** Fake mode: the "next" version shown in the demo (installed minor + 1). */
    public function demoNext(): string
    {
        [$major, $minor] = array_map('intval', array_pad(explode('.', (string) config('panel.version')), 2, 0));

        return "{$major}." . ($minor + 1) . '.0';
    }

    public function stateFile(): string
    {
        return storage_path('app/panel-update.json');
    }

    public function logFile(): string
    {
        return storage_path('logs/panel-update.log');
    }

    public function fake(): bool
    {
        return config('panel.helper.mode') === 'fake';
    }

    private function git(array $args, bool $throw = true, int $timeout = 30): string
    {
        $p = new Process(['git', '-C', $this->root(), ...$args], null, $this->env());
        $p->setTimeout($timeout);
        $p->run();
        if ($throw && ! $p->isSuccessful()) {
            throw new HelperException('git ' . $args[0] . ' failed: ' . mb_substr(trim($p->getErrorOutput() ?: $p->getOutput()), 0, 500));
        }

        return $p->getOutput();
    }

    private function gitOk(array $args): bool
    {
        $p = new Process(['git', '-C', $this->root(), ...$args], null, $this->env());
        $p->run();

        return $p->isSuccessful();
    }
}
