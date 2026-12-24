<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * The panel user's crontab (the user PHP-FPM runs as, who owns the projects' cron
 * lines). Jobs can be "tracked": run through server/cron-run, which records the
 * exit code, timing and output for the Cron page and keeps cron from mailing it.
 * Paused jobs stay in the file, commented out with "#ariya-off# ".
 */
class CronTab
{
    public const OFF = '#ariya-off# ';
    private const SCHEDULE = '(@(?:reboot|yearly|annually|monthly|weekly|daily|midnight|hourly)|(?:\S+\s+){4}\S+)';

    public function lines(): array
    {
        if ($this->fake()) {
            return Cache::get('fake.crontab', [
                '* * * * * php /var/www/sites/demo-shop/api/artisan schedule:run',
                '* * * * * sh ' . $this->runner() . " a1b2c3d4e5 sh -c 'php /var/www/sites/demo-blog/artisan schedule:run'",
                '30 3 * * * cd /var/www/sites/demo-shop/api && php artisan backup:clean',
                self::OFF . '0 * * * * php /var/www/sites/demo-blog/artisan sitemap:generate',
                '* * * * * cd /var/www/sites/cpanel/api && /usr/bin/php artisan schedule:run >/dev/null 2>&1 # ariya-cpanel',
            ]);
        }
        $p = new Process(['crontab', '-l']);
        $p->run();
        if (! $p->isSuccessful()) {
            if (str_contains($p->getErrorOutput(), 'no crontab')) {
                return [];
            }
            throw new HelperException('crontab -l failed: ' . trim($p->getErrorOutput()));
        }

        return preg_split('/\r?\n/', rtrim($p->getOutput(), "\n"));
    }

    public function save(array $lines, string $why): void
    {
        $text = implode("\n", $lines) . "\n";
        if ($this->fake()) {
            Cache::forever('fake.crontab', $lines);
        } else {
            $p = new Process(['crontab', '-']);
            $p->setInput($text);
            $p->run();
            if (! $p->isSuccessful()) {
                throw new HelperException('crontab refused the change: ' . trim($p->getErrorOutput()));
            }
        }
        Activity::log('cron.' . $why, 'crontab', true, $text);
    }

    /** @return array<int, array<string, mixed>> */
    public function jobs(): array
    {
        $jobs = [];
        foreach ($this->lines() as $n => $raw) {
            $enabled = ! str_starts_with($raw, self::OFF);
            $line = $enabled ? $raw : substr($raw, strlen(self::OFF));
            if (! preg_match('/^\s*' . self::SCHEDULE . '\s+(.+)$/', $line, $m) || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $command = $m[2];
            $tracked = null;
            if (preg_match('#^sh \S*cron-run ([a-z0-9]{10}) sh -c \'(.*)\'$#', $command, $t)) {
                $tracked = $t[1];
                $command = str_replace("'\\''", "'", $t[2]);
            }
            $panel = str_contains($line, '# ariya-cpanel');
            $jobs[] = [
                'key' => substr(sha1($raw), 0, 12), 'n' => $n, 'raw' => $raw, 'schedule' => trim($m[1]), 'command' => $command,
                'enabled' => $enabled, 'tracked' => $tracked, 'panel' => $panel, 'project' => $this->project($command),
                'quiet' => $tracked !== null || (bool) preg_match('#>\s*/dev/null|>>?\s*\S+\.log#', $command),
                'last' => $tracked ? $this->last($tracked) : null,
            ];
        }

        return $jobs;
    }

    public function mailOff(): bool
    {
        return collect($this->lines())->contains(fn ($l) => preg_match('/^\s*MAILTO\s*=\s*(""|\'\')?\s*$/', $l));
    }

    public function setMail(bool $off): void
    {
        $lines = array_values(array_filter($this->lines(), fn ($l) => ! preg_match('/^\s*MAILTO\s*=/', $l)));
        if ($off) {
            array_unshift($lines, 'MAILTO=""');
        }
        $this->save($lines, $off ? 'mail-off' : 'mail-on');
    }

    public function add(string $schedule, string $command, bool $track = true): void
    {
        $lines = $this->lines();
        $lines[] = trim($schedule) . ' ' . ($track ? $this->wrap(Str::lower(Str::random(10)), $command) : $command);
        $this->save($lines, 'add');
    }

    public function remove(string $key): array
    {
        return $this->change($key, 'remove', fn () => null);
    }

    public function toggle(string $key): array
    {
        return $this->change($key, 'toggle', fn ($job) => $job['enabled'] ? self::OFF . $job['raw'] : substr($job['raw'], strlen(self::OFF)));
    }

    public function track(string $key): array
    {
        return $this->change($key, 'track', fn ($job) => ($job['enabled'] ? '' : self::OFF) . $job['schedule'] . ' '
            . ($job['tracked'] ? $job['command'] : $this->wrap(Str::lower(Str::random(10)), $job['command'])));
    }

    public function last(string $id): ?array
    {
        $dir = storage_path('app/cron');
        $last = @file_get_contents("{$dir}/{$id}.last");
        if (! $last || ! preg_match('/^(\d+) (\d+) (\d+)/', $last, $m)) {
            return $this->fake() ? ['at' => now()->subSeconds(42)->getTimestamp(), 'seconds' => 1, 'code' => 0, 'output' => ['No scheduled commands are ready to run.']] : null;
        }

        return ['at' => (int) $m[1], 'seconds' => (int) $m[2] - (int) $m[1], 'code' => (int) $m[3],
            'output' => array_slice(preg_split('/\r?\n/', rtrim((string) @file_get_contents("{$dir}/{$id}.out"))), -50)];
    }

    public static function human(string $s): string
    {
        $f = preg_split('/\s+/', trim($s));
        if (str_starts_with($s, '@')) {
            return ['@reboot' => 'At boot', '@hourly' => 'Every hour', '@daily' => 'Every day at 00:00', '@midnight' => 'Every day at 00:00', '@weekly' => 'Every Sunday at 00:00', '@monthly' => 'On the 1st at 00:00', '@yearly' => 'Every 1 January', '@annually' => 'Every 1 January'][$s] ?? $s;
        }
        [$min, $hour, $dom, $mon, $dow] = $f + [null, null, null, null, null];
        $rest = "{$dom} {$mon} {$dow}";
        if ($s === '* * * * *') {
            return 'Every minute';
        }
        if (preg_match('#^\*/(\d+)$#', $min) && $hour === '*' && $rest === '* * *') {
            return 'Every ' . substr($min, 2) . ' minutes';
        }
        if (ctype_digit($min) && $hour === '*' && $rest === '* * *') {
            return 'Every hour at :' . str_pad($min, 2, '0', STR_PAD_LEFT);
        }
        if (ctype_digit($min) && ctype_digit($hour) && $rest === '* * *') {
            return 'Every day at ' . str_pad($hour, 2, '0', STR_PAD_LEFT) . ':' . str_pad($min, 2, '0', STR_PAD_LEFT);
        }
        if (ctype_digit($min) && ctype_digit($hour) && $dom === '*' && $mon === '*' && ctype_digit($dow)) {
            return 'Every ' . (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'][(int) $dow] ?? $dow) . ' at ' . str_pad($hour, 2, '0', STR_PAD_LEFT) . ':' . str_pad($min, 2, '0', STR_PAD_LEFT);
        }

        return $s;
    }

    public static function validSchedule(string $s): bool
    {
        $s = trim($s);
        if (preg_match('/^@(reboot|yearly|annually|monthly|weekly|daily|midnight|hourly)$/', $s)) {
            return true;
        }
        $f = preg_split('/\s+/', $s);

        return count($f) === 5 && collect($f)->every(fn ($x) => preg_match('#^(\*|\d{1,2}(-\d{1,2})?)(/\d{1,2})?(,(\*|\d{1,2}(-\d{1,2})?)(/\d{1,2})?)*$#', $x));
    }

    public function runner(): string
    {
        return dirname(base_path()) . '/server/cron-run';
    }

    private function wrap(string $id, string $command): string
    {
        return 'sh ' . $this->runner() . " {$id} sh -c '" . str_replace("'", "'\\''", $command) . "'";
    }

    private function change(string $key, string $why, callable $fn): array
    {
        $job = collect($this->jobs())->firstWhere('key', $key) ?? throw new HelperException('That cron job changed or is gone — reload the page.');
        if ($job['panel']) {
            throw new HelperException("That is the panel's own scheduler line; it is managed by the panel.");
        }
        $lines = $this->lines();
        $new = $fn($job);
        if ($new === null) {
            unset($lines[$job['n']]);
        } else {
            $lines[$job['n']] = $new;
        }
        $this->save(array_values($lines), $why);

        return $job;
    }

    private function project(string $command): ?string
    {
        foreach (app(DeployScripts::class)->projectRoots() as $root) {
            if (preg_match('#' . preg_quote(rtrim($root, '/'), '#') . '/([A-Za-z0-9._-]+)#', $command, $m) && ! in_array($m[1], ['cpanel', 'sites', 'hosted'], true)) {
                return $m[1];
            }
        }

        return null;
    }

    private function fake(): bool
    {
        return config('panel.helper.mode') === 'fake';
    }
}
