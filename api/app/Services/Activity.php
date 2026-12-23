<?php

namespace App\Services;

use App\Models\ActivityLog;

/**
 * The activity log. Every privileged action ends with {@see log()}; whatever the
 * server did on the way (root-helper commands, pm2, Cloudflare writes) was
 * collected by {@see trace()} and is stored with it as the action's log: each
 * command, its exact output, whether it worked and how long it took.
 *
 * The buffer lives for one request (PHP-FPM), so a log entry only carries the
 * commands of the action that wrote it.
 */
class Activity
{
    /** @var array<int, array{command: string, ok: bool, output: string, ms: int}> */
    private static array $trace = [];

    /** Who background work (the updater) acts for; null = the signed-in admin. */
    private static ?int $actor = null;

    public static function as(?int $adminId): void
    {
        self::$actor = $adminId;
    }

    public static function trace(string $command, bool $ok, string $output, int $ms): void
    {
        self::$trace[] = ['command' => $command, 'ok' => $ok, 'output' => trim($output), 'ms' => $ms];
    }

    public static function log(string $action, ?string $subject = null, bool $success = true, ?string $details = null): ActivityLog
    {
        $steps = self::$trace;
        self::$trace = [];

        $output = collect($steps)->map(fn ($s) => '$ ' . $s['command'] . "\n"
            . ($s['output'] !== '' ? $s['output'] . "\n" : '')
            . '→ ' . ($s['ok'] ? 'ok' : 'FAILED') . ' in ' . $s['ms'] . ' ms')->implode("\n\n");

        return ActivityLog::query()->create([
            'admin_id' => self::$actor ?? auth('sanctum')->id(),
            'action' => $action,
            'subject' => $subject ? mb_substr($subject, 0, 250) : null,
            'success' => $success,
            'details' => $details ? mb_substr($details, 0, 8000) : null,
            'output' => $output !== '' ? mb_substr($output, 0, 65000) : null,
            'duration_ms' => $steps ? array_sum(array_column($steps, 'ms')) : null,
            'ip' => request()->ip(),
        ]);
    }
}
