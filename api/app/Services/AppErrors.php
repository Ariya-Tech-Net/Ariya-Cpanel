<?php

namespace App\Services;

use App\Repositories\ToolsRepository;
use App\Services\Telegram\Telegram;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Watches the hosted Laravel apps' logs (storage/logs/laravel*.log) for ERROR and worse
 * (panel:log-watch, every minute). Each new kind of error goes to Telegram at once; one
 * that keeps happening is summed up at most once an hour, so a broken app never floods.
 */
class AppErrors
{
    public const LEVELS = ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];

    public function __construct(private readonly Settings $settings)
    {
    }

    public static function label(string $dir): string
    {
        $roots = app(DeployScripts::class)->projectRoots();

        return in_array(dirname($dir), $roots, true) ? basename($dir) : basename(dirname($dir)) . '/' . basename($dir);
    }

    public function muted(): array
    {
        return json_decode((string) $this->settings->get('error_alerts_muted'), true) ?: [];
    }

    public function setMuted(string $app, bool $muted): void
    {
        $list = array_values(array_unique(array_filter($this->muted(), fn ($a) => $a !== $app)));
        if ($muted) {
            $list[] = $app;
        }
        $this->settings->set('error_alerts_muted', json_encode($list));
    }

    /** Read what the logs gained since last time; returns the Telegram messages sent. */
    public function scan(): array
    {
        $found = [];
        foreach (app(ToolsRepository::class)->laravelApps() as $dir) {
            foreach ($this->logFiles($dir) as $file) {
                foreach ($this->newEntries($file) as $e) {
                    $found[] = $this->store($dir, $e);
                }
            }
        }

        return $this->notify(array_filter($found));
    }

    private function logFiles(string $dir): array
    {
        return array_values(array_filter(glob("{$dir}/storage/logs/laravel*.log") ?: [], fn ($f) => is_file($f) && is_readable($f) && filemtime($f) > time() - 2 * 86400));
    }

    /** Parse entries added to $file since the last read (the first read starts at the end). */
    public function newEntries(string $file): array
    {
        $key = 'logwatch.' . md5($file);
        clearstatcache(true, $file);
        $stat = @stat($file);
        if (! $stat) {
            return [];
        }
        $seen = Cache::get($key);
        Cache::forever($key, ['ino' => $stat['ino'], 'pos' => $stat['size']]);
        if (! $seen) {
            return [];
        }
        $pos = $seen['ino'] === $stat['ino'] && $seen['pos'] <= $stat['size'] ? $seen['pos'] : 0;
        if ($stat['size'] - $pos > 4_000_000) {
            $pos = $stat['size'] - 4_000_000; // a flood: only the latest 4 MB
        }
        if ($stat['size'] <= $pos) {
            return [];
        }
        $fh = fopen($file, 'r');
        fseek($fh, $pos);
        $text = (string) fread($fh, $stat['size'] - $pos);
        fclose($fh);

        return self::parse($text);
    }

    /** @return array<int, array{level: string, message: string, location: ?string, at: string}> */
    public static function parse(string $text): array
    {
        $out = [];
        preg_match_all('/^\[(\d{4}-\d\d-\d\d[ T][\d:.]+)[^\]]*\]\s+[\w.-]+\.(' . implode('|', self::LEVELS) . '):\s?(.*)$/m', $text, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $line = $hit[3];
            $location = preg_match('/ at (\/[^\s)"]+:\d+)\)/', $line, $loc) ? $loc[1] : null;
            $message = trim(preg_replace('/\s\{"(exception|userId|url)".*$/s', '', $line)) ?: $line;
            $out[] = ['level' => $hit[2], 'message' => mb_substr($message, 0, 1500), 'location' => $location ? mb_substr(stripslashes($location), 0, 400) : null, 'at' => $hit[1]];
        }

        return $out;
    }

    public static function signature(string $message, ?string $location): string
    {
        $norm = preg_replace(['/\b[0-9a-f]{8,}\b/i', '/\d+/', "/'[^']{0,200}'/", '/"[^"]{0,200}"/'], ['#', '#', "'…'", '"…"'], mb_substr($message, 0, 300));

        return sha1($norm . '|' . preg_replace('/:\d+$/', '', (string) $location));
    }

    private function store(string $dir, array $e): ?int
    {
        $sig = self::signature($e['message'], $e['location']);
        $row = DB::table('app_errors')->where('app', $dir)->where('signature', $sig)->first();
        if ($row) {
            DB::table('app_errors')->where('id', $row->id)->update(['count' => $row->count + 1, 'unsent' => $row->unsent + 1, 'last_at' => now(), 'level' => $e['level']]);

            return $row->id;
        }

        return DB::table('app_errors')->insertGetId(['app' => $dir, 'signature' => $sig, 'level' => $e['level'], 'message' => $e['message'],
            'location' => $e['location'], 'count' => 1, 'unsent' => 1, 'first_at' => now(), 'last_at' => now()]);
    }

    private function notify(array $ids): array
    {
        $tg = app(Telegram::class);
        if (! $ids || ! $tg->configured() || $this->settings->get('error_alerts') === '0') {
            DB::table('app_errors')->whereIn('id', $ids)->update(['unsent' => 0]);

            return [];
        }
        $muted = $this->muted();
        $sent = [];
        $rows = DB::table('app_errors')->whereIn('id', array_unique($ids))->where('unsent', '>', 0)->orderBy('id')->get();
        foreach ($rows->groupBy('app') as $app => $list) {
            if (in_array($app, $muted, true)) {
                DB::table('app_errors')->whereIn('id', $list->pluck('id'))->update(['unsent' => 0]);
                continue;
            }
            $lines = [];
            foreach ($list as $r) {
                $new = $r->notified_at === null;
                if (! $new && $r->notified_at > now()->subHour()) {
                    continue; // repeats wait for the hourly summary
                }
                $lines[] = ($new ? '🆕 ' : '🔁 ' . $r->unsent . '× ') . '<b>' . e($r->level) . '</b> ' . e(mb_substr($r->message, 0, 300))
                    . ($r->location ? "\n<code>" . e(str_replace($app . '/', '', $r->location)) . '</code>' : '');
                DB::table('app_errors')->where('id', $r->id)->update(['unsent' => 0, 'notified_at' => now()]);
            }
            if (! $lines) {
                continue;
            }
            $more = count($lines) > 5 ? "\n…and " . (count($lines) - 5) . ' more kinds' : '';
            $html = '🐞 <b>' . e(self::label($app)) . '</b> on <b>' . e(DeployHooks::host()) . "</b>\n\n" . implode("\n\n", array_slice($lines, 0, 5)) . $more;
            $tg->notifyAdmins($html, [[['text' => '🐞 App errors', 'url' => config('panel.ui_url') . '/app-errors']]]);
            $sent[] = strip_tags($html);
        }

        return $sent;
    }

    /** The hourly pass: repeats that waited get their summary. */
    public function flush(): array
    {
        $ids = DB::table('app_errors')->where('unsent', '>', 0)->where('notified_at', '<=', now()->subHour())->pluck('id')->all();

        return $ids ? $this->notify($ids) : [];
    }
}
