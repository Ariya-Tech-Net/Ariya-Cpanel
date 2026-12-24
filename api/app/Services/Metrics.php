<?php

namespace App\Services;

use AriyaTech\DynamicUI\Support\ServerStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Server load over time: a sample a minute (panel:metrics), averaged into buckets for the graphs. */
class Metrics
{
    public function fake(): bool
    {
        return config('panel.helper.mode') === 'fake';
    }

    public function record(): void
    {
        $snap = (new ServerStatus(diskPath: '/'))->snapshot();
        [$rx, $tx] = $this->network();
        DB::table('metrics')->insert([
            'taken_at' => now(), 'cpu' => $snap['cpu']['percent'] ?? null, 'mem' => $snap['memory']['percent'] ?? null,
            'disk' => $snap['disk']['percent'] ?? null, 'load1' => $snap['cpu']['load'][0] ?? null, 'rx' => $rx, 'tx' => $tx,
        ]);
        if (now()->minute === 7) {
            DB::table('metrics')->where('taken_at', '<', now()->subDays(8))->delete();
        }
    }

    /** Bytes in/out since boot, every interface but loopback. */
    private function network(): array
    {
        $rx = $tx = 0;
        foreach (@file('/proc/net/dev') ?: [] as $line) {
            if (preg_match('/^\s*([^:\s]+):\s*(\d+)(?:\s+\d+){7}\s+(\d+)/', $line, $m) && $m[1] !== 'lo') {
                $rx += (int) $m[2];
                $tx += (int) $m[3];
            }
        }

        return $rx || $tx ? [$rx, $tx] : [null, null];
    }

    /** Average of a column over the last minutes (null without samples). */
    public function average(string $column, int $minutes): ?float
    {
        if (! in_array($column, ['cpu', 'mem', 'disk', 'load1'], true)) {
            return null;
        }
        $rows = DB::table('metrics')->where('taken_at', '>=', now()->subMinutes($minutes))->pluck($column)->filter(fn ($v) => $v !== null);

        return $rows->count() >= max(1, intdiv($minutes, 2)) ? round($rows->avg(), 1) : null;
    }

    /**
     * Buckets for the last $hours, $bucket minutes each:
     * ['labels' => [...], 'cpu' => [...], 'mem' => [...], 'disk' => [...], 'load1' => [...], 'in' => Mbit/s, 'out' => Mbit/s].
     */
    public function series(int $hours, int $bucket): array
    {
        $from = now()->subHours($hours)->startOfMinute();
        $rows = $this->fake() && ! DB::table('metrics')->exists() ? $this->demo($from, $hours)
            : DB::table('metrics')->where('taken_at', '>=', $from)->orderBy('taken_at')->get()->map(fn ($r) => (array) $r)->all();
        $n = intdiv($hours * 60, $bucket);
        $out = ['labels' => [], 'cpu' => [], 'mem' => [], 'disk' => [], 'load1' => [], 'in' => [], 'out' => []];
        $groups = [];
        foreach ($rows as $r) {
            $i = intdiv((int) Carbon::parse($r['taken_at'])->diffInMinutes($from, true), $bucket);
            if ($i >= 0 && $i < $n) {
                $groups[$i][] = $r;
            }
        }
        $prev = null;
        for ($i = 0; $i < $n; $i++) {
            $at = $from->copy()->addMinutes($i * $bucket);
            $out['labels'][] = $hours > 24 ? $at->format('D H') . 'h' : $at->format('H:i');
            $g = $groups[$i] ?? [];
            foreach (['cpu', 'mem', 'disk', 'load1'] as $k) {
                $vals = array_filter(array_column($g, $k), fn ($v) => $v !== null);
                $out[$k][] = $vals ? round(array_sum($vals) / count($vals), $k === 'load1' ? 2 : 1) : null;
            }
            // Traffic: bytes between the last sample before this bucket and the last one in it.
            $last = $g ? end($g) : null;
            foreach (['in' => 'rx', 'out' => 'tx'] as $k => $col) {
                $out[$k][] = $last && $prev && $last[$col] !== null && $prev[$col] !== null && $last[$col] >= $prev[$col]
                    ? round(($last[$col] - $prev[$col]) * 8 / max(60, Carbon::parse($prev['taken_at'])->diffInSeconds(Carbon::parse($last['taken_at']), true)) / 1e6, 2) : null;
            }
            $prev = $last ?: $prev;
        }

        return $out;
    }

    /** Local development: a believable day (busy afternoon, nightly backup spike). */
    private function demo(Carbon $from, int $hours): array
    {
        $rows = [];
        $rx = $tx = 0;
        for ($m = 0; $m < $hours * 60; $m += 5) {
            $at = $from->copy()->addMinutes($m);
            $h = $at->hour + $at->minute / 60;
            $day = max(0, sin(($h - 7) / 24 * 2 * M_PI));
            $spike = abs($h - 2.7) < 0.3 ? 45 : 0;
            $noise = (sin($m * 0.37) + sin($m * 0.11)) * 3;
            $rx += (int) ((2 + 18 * $day) * 1e6 / 8 * 300);
            $tx += (int) ((1 + 9 * $day) * 1e6 / 8 * 300);
            $rows[] = ['taken_at' => $at, 'cpu' => round(8 + 30 * $day + $spike + $noise, 1), 'mem' => round(41 + 14 * $day + $noise / 2, 1),
                'disk' => round(35.2 + $m / ($hours * 60) * 0.6, 1), 'load1' => round(0.4 + 2.2 * $day + $spike / 20, 2), 'rx' => $rx, 'tx' => $tx];
        }

        return $rows;
    }
}
