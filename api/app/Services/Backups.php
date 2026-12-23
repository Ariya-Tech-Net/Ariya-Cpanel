<?php

namespace App\Services;

use App\Services\Telegram\Telegram;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

/**
 * Nightly backups of every project: a gzip'd mysqldump of each local database its
 * .env files name, plus one tar.gz of the .env files, uploads (storage/app/public)
 * and, for hosted sites, public_html. Made by the root helper into its backup folder
 * (owned by the panel user, 0700), kept N days there, and copied to S3-compatible
 * storage (Cloudflare R2, AWS S3, Backblaze B2…) when set up. Telegram gets the
 * nightly report, and an alert when anything fails.
 *
 * Runs detached (`panel:backup`), like the updater and the deploy scripts.
 */
class Backups
{
    public function __construct(private readonly ServerHelper $helper, private readonly Settings $settings)
    {
    }

    // ---- settings -------------------------------------------------------------------

    public function enabled(): bool
    {
        return (string) $this->settings->get('backup_enabled', '1') !== '0';
    }

    public function time(): string
    {
        $t = (string) $this->settings->get('backup_time', '02:40');

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) ? $t : '02:40';
    }

    public function keepDays(): int
    {
        return max(1, min(90, (int) $this->settings->get('backup_keep_days', 7)));
    }

    public function remoteKeepDays(): int
    {
        return max(1, min(3650, (int) $this->settings->get('s3_keep_days', 30)));
    }

    public function prefix(): string
    {
        $p = trim((string) $this->settings->get('s3_prefix'), '/');

        return ($p !== '' ? $p : (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'panel')) . '/';
    }

    public function remote(): ?S3
    {
        return S3::fromSettings();
    }

    // ---- what exists ----------------------------------------------------------------

    public function targets(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('panel.backup.targets');
        }

        return Cache::remember('panel.backup.targets', 300, fn () => $this->helper->call('backup-scan', [], null, 120)['targets'] ?? []);
    }

    /** Local archives, newest first: [{file, bytes, stamp, name, kind, target, database}] */
    public function local(): array
    {
        $r = $this->helper->call('backup-list', [], null, 60);

        return ['free' => $r['free'] ?? null, 'files' => array_map(fn ($f) => $this->describe($f['file'], $f['bytes'], true), $r['files'] ?? [])];
    }

    /** Off-site archives (cached 10 minutes; a list costs a request). */
    public function remoteFiles(bool $fresh = false): array
    {
        if (! $s3 = $this->remote()) {
            return [];
        }
        if ($fresh) {
            Cache::forget('panel.backup.remote');
        }

        return Cache::remember('panel.backup.remote', 600, fn () => array_map(
            fn ($o) => $this->describe(substr($o['key'], strlen($this->prefix())), $o['bytes'], false) + ['modified' => $o['modified']],
            array_filter($s3->list($this->prefix()), fn ($o) => preg_match('#^\d{4}-\d{2}-\d{2}_\d{4}/#', substr($o['key'], strlen($this->prefix()))))));
    }

    public function describe(string $file, int $bytes, bool $local): array
    {
        [$stamp, $name] = array_pad(explode('/', $file, 2), 2, '');
        $db = preg_match('/^(.+)\.db\.([A-Za-z0-9_]+)\.sql\.gz$/', $name, $m) ? $m : null;
        $files = ! $db && preg_match('/^(.+)\.files\.tar\.gz$/', $name, $f) ? $f : null;

        return ['file' => $file, 'bytes' => $bytes, 'stamp' => $stamp, 'name' => $name, 'local' => $local,
            'target' => $db[1] ?? $files[1] ?? null, 'kind' => $db ? 'database' : ($files ? 'files' : 'other'), 'database' => $db[2] ?? null,
            'at' => \DateTime::createFromFormat('Y-m-d_Hi', $stamp) ?: null];
    }

    public function history(int $limit = 15)
    {
        return DB::table('backup_runs')->orderByDesc('id')->limit($limit)->get();
    }

    // ---- background job -------------------------------------------------------------

    public function state(): array
    {
        $file = storage_path('app/panel-backup.json');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $state += ['running' => false, 'log' => []];
        // A job that died (reboot, OOM) must not block the button forever.
        if ($state['running'] && ! empty($state['pid']) && function_exists('posix_kill') && ! @posix_kill((int) $state['pid'], 0)) {
            $state['running'] = false;
        }

        return $state;
    }

    public function writeState(array $state): void
    {
        file_put_contents(storage_path('app/panel-backup.json'), json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function log(string $line): void
    {
        $state = $this->state();
        $state['log'][] = now()->format('H:i:s') . ' ' . $line;
        $state['log'] = array_slice($state['log'], -200);
        $this->writeState($state);
    }

    /** Start a run (or a restore) in the background. */
    public function start(string $trigger, ?string $target = null, ?string $restore = null, ?int $adminId = null): void
    {
        if ($this->state()['running']) {
            throw new HelperException('A backup or restore is already running.');
        }
        $this->writeState(['running' => true, 'trigger' => $trigger, 'target' => $target, 'restore' => $restore, 'started_at' => now()->toIso8601String(), 'log' => []]);
        $args = ['--trigger=' . $trigger] + array_filter(['t' => $target ? '--target=' . $target : null, 'r' => $restore ? '--restore=' . $restore : null, 'a' => $adminId ? '--admin=' . $adminId : null]);
        $cmd = 'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin setsid nohup ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(base_path('artisan'))
            . ' panel:backup ' . implode(' ', array_map('escapeshellarg', array_values($args))) . ' > ' . escapeshellarg(storage_path('logs/panel-backup.log')) . ' 2>&1 &';
        if (config('panel.helper.mode') === 'fake' && app()->runningUnitTests()) {
            return;
        }
        exec($cmd);
    }

    /** The run itself (inside panel:backup). Returns the backup_runs row id. */
    public function run(string $trigger, ?string $only = null, ?int $adminId = null): int
    {
        $stamp = now()->format('Y-m-d_Hi');
        $id = DB::table('backup_runs')->insertGetId(['trigger' => $trigger, 'target' => $only, 'status' => 'running', 'stamp' => $stamp,
            'admin_id' => $adminId, 'started_at' => now()]);
        $this->markRunning();
        $files = [];
        $errors = [];
        $uploaded = 0;
        try {
            $targets = collect($this->targets(true))->when($only, fn ($c) => $c->where('name', $only));
            if ($only && $targets->isEmpty()) {
                throw new HelperException("Nothing to back up for {$only}.");
            }
            foreach ($targets as $t) {
                foreach ($t['missing_databases'] ?? [] as $db) {
                    $errors[] = "{$t['name']}: database {$db} (named in its .env) does not exist";
                }
                $this->log("▶ {$t['name']}" . ($t['databases'] ? ' — ' . implode(', ', $t['databases']) : ''));
                try {
                    $r = $this->helper->call('backup-run', [$t['name'], $stamp], null, 7200);
                    foreach ($r['files'] as $f) {
                        $files[] = $f;
                        $this->log('  ✔ ' . basename($f['file']) . ' ' . Number::fileSize($f['bytes'], 1));
                    }
                    foreach ($r['errors'] ?? [] as $e) {
                        $errors[] = "{$t['name']}: {$e}";
                        $this->log("  ✘ {$e}");
                    }
                } catch (HelperException $e) {
                    $errors[] = "{$t['name']}: " . $e->getMessage();
                    $this->log('  ✘ ' . $e->getMessage());
                }
            }
            if ($s3 = $this->remote()) {
                $this->log('☁ copying to off-site storage…');
                $root = $this->root();
                foreach ($files as $f) {
                    try {
                        $s3->put($this->prefix() . $f['file'], "{$root}/{$f['file']}");
                        $uploaded++;
                    } catch (\Throwable $e) {
                        $errors[] = 'upload ' . basename($f['file']) . ': ' . $e->getMessage();
                        $this->log('  ✘ ' . $e->getMessage());
                    }
                }
                $this->log("  ✔ {$uploaded} of " . count($files) . ' copied');
                $this->pruneRemote($s3, $errors);
            }
            $pruned = $this->helper->call('backup-prune', [(string) $this->keepDays()])['removed'] ?? [];
            if ($pruned) {
                $this->log('🧹 removed local backups older than ' . $this->keepDays() . ' days: ' . implode(', ', $pruned));
            }
        } catch (\Throwable $e) {
            $errors[] = $e->getMessage();
            $this->log('✘ ' . $e->getMessage());
        }
        $bytes = array_sum(array_column($files, 'bytes'));
        $status = ! $errors ? 'ok' : ($files ? 'partial' : 'failed');
        DB::table('backup_runs')->where('id', $id)->update(['status' => $status, 'bytes' => $bytes, 'files' => json_encode($files),
            'errors' => $errors ? json_encode($errors) : null, 'uploaded' => $uploaded, 'finished_at' => now()]);
        Cache::forget('panel.backup.remote');
        Activity::log('backup.' . $trigger, $only ?? 'all projects', $status !== 'failed',
            count($files) . ' files, ' . Number::fileSize($bytes, 1) . ($errors ? "\n" . implode("\n", $errors) : ''));
        $this->report($id);

        return $id;
    }

    /** Restore one archive (fetched from off-site storage first if it is no longer here). */
    public function restore(string $file, ?int $adminId = null): void
    {
        $item = $this->describe($file, 0, true);
        abort_unless($item['kind'] !== 'other' && $item['target'], 422, 'Not a backup archive.');
        $local = collect($this->local()['files'])->firstWhere('file', $file);
        if (! $local) {
            $s3 = $this->remote() ?? throw new HelperException('That backup is no longer on this server, and no off-site storage is set up.');
            $this->log('☁ downloading ' . $file . ' from off-site storage…');
            $dir = $this->root() . '/' . $item['stamp'];
            is_dir($dir) || mkdir($dir, 0700, true);
            $s3->get($this->prefix() . $file, $this->root() . '/' . $file);
            chmod($this->root() . '/' . $file, 0600);
        }
        // A safety copy of what is there now, so a wrong restore can be undone.
        $this->log('🛟 safety backup of ' . $item['target'] . ' first…');
        $this->run('before-restore', $item['target'], $adminId);
        $this->markRunning();
        $this->log('♻ restoring ' . $item['name'] . '…');
        $started = now();
        try {
            $r = $this->helper->call('backup-restore', [$file], null, 7200);
            $ok = true;
            $msg = $r['restored'] === 'database' ? "database {$r['database']} restored" : "files restored into {$r['dir']}";
        } catch (\Throwable $e) {
            $ok = false;
            $msg = $e->getMessage();
        }
        $this->log(($ok ? '✔ ' : '✘ ') . $msg);
        DB::table('backup_runs')->insert(['trigger' => 'restore', 'target' => $item['target'], 'status' => $ok ? 'ok' : 'failed', 'stamp' => $item['stamp'],
            'files' => json_encode([['file' => $file, 'bytes' => $local['bytes'] ?? 0]]), 'errors' => $ok ? null : json_encode([$msg]),
            'admin_id' => $adminId, 'started_at' => $started, 'finished_at' => now()]);
        Activity::log('backup.restore', $file, $ok, $msg);
        app(Telegram::class)->notifyAdmins(($ok ? '♻️ <b>Restored</b> ' : '❌ <b>Restore failed</b> ') . '<code>' . e($file) . "</code>\n" . e($msg));
    }

    public function root(): string
    {
        return config('panel.helper.mode') === 'fake' ? storage_path('app/fake-backups') : '/var/backups/ariya-panel';
    }

    private function markRunning(): void
    {
        $state = $this->state();
        $state['running'] = true;
        $state['pid'] = getmypid();
        $this->writeState($state);
    }

    private function pruneRemote(S3 $s3, array &$errors): void
    {
        try {
            $cutoff = now()->subDays($this->remoteKeepDays())->getTimestamp();
            $old = array_filter($s3->list($this->prefix()), fn ($o) => $o['modified'] < $cutoff);
            foreach ($old as $o) {
                $s3->delete($o['key']);
            }
            if ($old) {
                $this->log('🧹 removed ' . count($old) . ' off-site files older than ' . $this->remoteKeepDays() . ' days');
            }
        } catch (\Throwable $e) {
            $errors[] = 'off-site clean-up: ' . $e->getMessage();
        }
    }

    private function report(int $id): void
    {
        $run = DB::table('backup_runs')->find($id);
        $errors = json_decode((string) $run->errors, true) ?: [];
        $files = json_decode((string) $run->files, true) ?: [];
        $projects = collect($files)->map(fn ($f) => $this->describe($f['file'], 0, true)['target'])->unique()->count();
        $took = \Illuminate\Support\Carbon::parse($run->started_at)->diffForHumans(\Illuminate\Support\Carbon::parse($run->finished_at), true);
        $head = match ($run->status) { 'ok' => '💾 <b>Backup done</b>', 'partial' => '⚠️ <b>Backup finished with problems</b>', default => '❌ <b>Backup FAILED</b>' };
        if ($run->trigger === 'before-restore') {
            return; // the restore message says it all
        }
        $remote = $this->remote() ? ($run->uploaded === count($files) ? ' · off-site ✔' : " · off-site {$run->uploaded}/" . count($files)) : ' · <i>no off-site copy set up</i>';
        app(Telegram::class)->notifyAdmins($head . ($run->target ? ' — ' . e($run->target) : '') . "\n"
            . "{$projects} projects · " . count($files) . ' files · ' . Number::fileSize((int) $run->bytes, 1) . $remote . " · {$took}"
            . ($errors ? "\n\n" . collect($errors)->take(8)->map(fn ($e) => '• ' . e(mb_substr($e, 0, 300)))->implode("\n") : ''),
            [[['text' => '💾 Backups', 'callback_data' => 'backups']]]);
    }
}
