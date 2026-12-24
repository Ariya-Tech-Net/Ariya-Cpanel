<?php

namespace App\Services;

use Symfony\Component\Process\Process;

/**
 * The projects' own deploy scripts: `all.sh` in a project folder (git pull, install,
 * build, pm2 reload / migrate — whatever that project needs).
 *
 * Found in every folder of the scan roots (config panel.scripts.roots: the folder the
 * panel is installed in, e.g. /var/www/sites, and the hosted sites' folder):
 *   <root>/<project>/all.sh             one script for the project, or else
 *   <root>/<project>/<part>/all.sh      one per part (api/, nuxt/, public_html/ …)
 *
 * They run as the panel user (the scripts' owner on a normal install, so nothing is
 * gained over the shell they were written for), detached, one at a time: two builds
 * in parallel can run a small server out of memory. Each run's output is kept and
 * the result goes to the activity log.
 */
class DeployScripts
{
    public const NAME = 'all.sh';

    /** @return array<int, array{id: string, project: string, path: string, dir: string, modified: int}> */
    public function list(): array
    {
        if ($this->fake()) {
            return $this->demo();
        }
        $self = realpath(dirname(base_path()));
        $found = [];
        $roots = $this->projectRoots();
        $rootPaths = array_map(fn ($r) => realpath($r), $roots);
        foreach ($roots as $root) {
            foreach (glob(rtrim($root, '/') . '/*', GLOB_ONLYDIR) ?: [] as $project) {
                if (realpath($project) === $self || in_array(realpath($project), $rootPaths, true)
                    || in_array(basename($project), ['html', 'letsencrypt', 'phpmyadmin', 'roundcube', 'roundcubemail', 'cgi-bin', 'backups'], true)) {
                    continue; // the panel updates itself (Updates screen); other roots are walked on their own
                }
                // The project's own all.sh (often runs its parts in turn) and each part's (api/, nuxt/ …).
                $scripts = [...(is_file("{$project}/" . self::NAME) ? ["{$project}/" . self::NAME] : []), ...(glob("{$project}/*/" . self::NAME) ?: [])];
                foreach ($scripts as $script) {
                    $real = realpath($script);
                    if (! $real || isset($found[$real])) {
                        continue;
                    }
                    $label = basename($project) . (dirname($script) === $project ? '' : '/' . basename(dirname($script)));
                    $found[$real] = ['id' => $this->id($real), 'project' => $label, 'path' => $real,
                        'dir' => dirname($real), 'modified' => (int) filemtime($real)];
                }
            }
        }
        $list = array_values($found);
        usort($list, fn ($a, $b) => strcmp($a['project'], $b['project']));

        return $list;
    }

    public function find(string $id): ?array
    {
        return collect($this->list())->firstWhere('id', $id);
    }

    /** The script whose folder holds this path (a site's root), if any. */
    public function forPath(?string $path): ?array
    {
        if (! $path || ! str_starts_with($path, '/')) {
            return null;
        }
        // A script in the site's own folder beats the project-level match (…/pay4me/api
        // for …/pay4me/api/public, not …/pay4me/nuxt), then the deepest folder wins.
        $best = null;
        $bestScore = -1;
        foreach ($this->list() as $s) {
            $base = basename($s['dir']) === 'public_html' ? $s['dir'] : (str_contains($s['project'], '/') ? dirname($s['dir']) : $s['dir']);
            $score = str_starts_with($path . '/', $s['dir'] . '/') ? 1000 + strlen($s['dir'])
                : (str_starts_with($path . '/', $base . '/') ? strlen($base) : -1);
            if ($score > $bestScore) {
                [$best, $bestScore] = [$s, $score];
            }
        }

        return $best;
    }

    /** Every folder projects may live in: the deploy-script roots plus /var/www (prod keeps /var/www/<project>). Longest first. */
    public function projectRoots(): array
    {
        $roots = array_values(array_unique([...$this->roots(), ...(is_dir('/var/www') && ! $this->fake() ? ['/var/www'] : [])]));
        usort($roots, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $roots;
    }

    public function roots(): array
    {
        if ($this->fake()) {
            return ['/var/www/sites', '/var/www/hosted'];
        }
        return array_values(array_unique(array_filter(array_map(fn ($r) => rtrim(trim($r), '/'),
            config('panel.scripts.roots') ?: [dirname(base_path(), 2), (string) config('panel.sites_root')]), 'is_dir')));
    }

    // ---- runs ----------------------------------------------------------------------

    public function state(): array
    {
        $state = json_decode((string) @file_get_contents($this->stateFile()), true) ?: [];
        $state += ['running' => false, 'queue' => [], 'current' => null, 'results' => []];
        if ($state['running'] && isset($state['pid']) && ! $this->fake() && ! file_exists("/proc/{$state['pid']}")) {
            if ($state['current']) {
                $state['results'][$state['current']] = ['status' => 'failed', 'finished_at' => now()->toIso8601String(),
                    'message' => 'The run stopped unexpectedly.'] + ($state['results'][$state['current']] ?? []);
            }
            $state['running'] = false;
            $state['current'] = null;
            $state['queue'] = [];
        }

        return $state;
    }

    public function writeState(array $state): void
    {
        @mkdir(dirname($this->stateFile()), 0775, true);
        file_put_contents($this->stateFile(), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** Queue scripts and start the runner in the background. */
    public function start(array $ids, ?int $adminId): void
    {
        $state = $this->state();
        if ($state['running']) {
            throw new HelperException('A deploy script is already running (' . ($this->find((string) ($state['current'] ?? $state['queue'][0] ?? ''))['project'] ?? 'another project')
                . '). Wait for it to finish — builds run one at a time.');
        }
        $state = ['running' => true, 'queue' => array_values($ids), 'current' => null, 'by' => $adminId,
            'started_at' => now()->toIso8601String(), 'results' => $state['results']];
        foreach ($ids as $id) {
            $state['results'][$id] = ['status' => 'queued'];
        }
        $this->writeState($state);

        $versioned = PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $php = PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server' ? PHP_BINARY : (is_executable($versioned) ? $versioned : PHP_BINDIR . '/php');
        $cmd = 'setsid nohup ' . escapeshellarg($php) . ' artisan panel:run-scripts' . ($adminId ? ' --by=' . (int) $adminId : '')
            . ' > /dev/null 2>&1 < /dev/null &';
        Process::fromShellCommandline($cmd, base_path(), $this->env())->run();
    }

    /** Run one script now (called by the runner), streaming into its log. */
    public function run(array $script): array
    {
        @mkdir(dirname($this->logFile($script['id'])), 0775, true);
        $log = fopen($this->logFile($script['id']), 'w');
        fwrite($log, "$ cd {$script['dir']} && bash " . self::NAME . "\n");
        $started = hrtime(true);

        if ($this->fake()) {
            foreach (['Already up to date.', 'Lockfile is up to date, resolution step is skipped', 'Done in 2.1s',
                '✔ Server built in 14200ms', '[PM2] Applying action reloadProcessId on app [DemoShop:3000](ids: [ 0 ])', '[PM2] [DemoShop:3000](0) ✓'] as $line) {
                fwrite($log, $line . "\n");
                usleep(350_000);
            }
            $ok = true;
            $code = 0;
        } else {
            // nvm's node, pnpm and pm2 as in the panel user's own shell, where these scripts were written.
            $process = new Process(['bash', '-c', 'export NVM_DIR="$HOME/.nvm"; [ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh" >/dev/null 2>&1; exec bash ' . self::NAME],
                $script['dir'], $this->env());
            $process->setTimeout(3600);
            try {
                $process->run(function ($type, $chunk) use ($log) {
                    fwrite($log, $chunk);
                    fflush($log);
                });
                $code = $process->getExitCode();
            } catch (\Throwable $e) {
                fwrite($log, "\n✘ " . $e->getMessage() . "\n");
                $code = -1;
            }
            $ok = $code === 0;
        }
        $ms = (int) ((hrtime(true) - $started) / 1e6);
        fwrite($log, ($ok ? '✔ finished' : "✘ exit code {$code}") . ' in ' . round($ms / 1000) . " s\n");
        fclose($log);

        return ['ok' => $ok, 'code' => $code, 'ms' => $ms];
    }

    public function log(string $id, int $maxBytes = 200000): string
    {
        $file = $this->logFile($id);
        if (! is_file($file)) {
            return '';
        }
        $size = filesize($file);

        return ($size > $maxBytes ? "…\n" : '') . self::plain((string) file_get_contents($file, false, null, max(0, $size - $maxBytes)));
    }

    /** Terminal output without colour codes, cursor moves and progress-bar redraws. */
    public static function plain(string $text): string
    {
        $text = preg_replace('/\e\[[0-9;?]*[ -\/]*[@-~]|\e\][^\a\e]*(?:\a|\e\\\\)|\e[()][A-Za-z0-9]|\e[=>78]/', '', $text);
        // A line redrawn with \r (progress bars) keeps only its last state.
        $text = preg_replace('/^[^\n]*\r(?!\n)/m', '', str_replace("\r\n", "\n", $text));

        return preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $text);
    }

    public function env(): array
    {
        $home = dirname((string) config('panel.pm2.home'));
        $bin = dirname((string) config('panel.pm2.bin'));

        return ['HOME' => $home, 'PM2_HOME' => (string) config('panel.pm2.home'), 'PNPM_HOME' => "{$home}/.local/share/pnpm",
            'PATH' => ($bin !== '.' ? "{$bin}:" : '') . "{$home}/.local/share/pnpm:{$home}/.config/composer/vendor/bin:/usr/local/bin:/usr/bin:/bin",
            'LANG' => 'C.UTF-8', 'CI' => '1', 'NO_COLOR' => '1', 'TERM' => 'dumb'];
    }

    public function logFile(string $id): string
    {
        return storage_path('logs/deploy-scripts/' . preg_replace('/[^a-f0-9]/', '', $id) . '.log');
    }

    private function stateFile(): string
    {
        return storage_path('app/deploy-scripts.json');
    }

    private function id(string $path): string
    {
        return substr(sha1($path), 0, 12);
    }

    public function fake(): bool
    {
        return config('panel.helper.mode') === 'fake';
    }

    private function demo(): array
    {
        $t = now()->subDays(3)->timestamp;

        return array_map(fn ($p) => ['id' => $this->id($p), 'project' => str_replace(['/var/www/sites/', '/all.sh'], '', $p),
            'path' => $p, 'dir' => dirname($p), 'modified' => $t], [
                '/var/www/sites/demo-crm/all.sh',
                '/var/www/sites/demo-docs/nuxt/all.sh',
                '/var/www/sites/demo-shop/api/all.sh',
                '/var/www/sites/demo-shop/nuxt/all.sh',
            ]);
    }
}
