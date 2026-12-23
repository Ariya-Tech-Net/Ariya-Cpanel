<?php

namespace App\Services;

use App\Models\Site;
use App\Services\Telegram\Telegram;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Uptime monitoring (panel:uptime, every minute): each enabled site's front page
 * is fetched; a site is down after two failed checks in a row (one lost packet is
 * not an outage), and Telegram hears when it goes down and when it is back.
 *
 * "Up" means it answered below 500: a 404 or a login redirect is a working server.
 */
class Uptime
{
    public const FAILS_TO_ALERT = 2;

    /** @return array<int, array{site: string, ok: bool, status: ?int, ms: ?int, error: ?string}> */
    public function check(): array
    {
        $sites = Site::query()->where('enabled', true)->where('monitor', true)->get();
        if ($sites->isEmpty()) {
            return [];
        }
        $results = config('panel.helper.mode') === 'fake' ? $this->fake($sites) : $this->fetch($sites);
        $now = now();
        $out = [];
        foreach ($sites as $site) {
            $r = $results[$site->id];
            DB::table('uptime_checks')->insert(['site_id' => $site->id, 'ok' => $r['ok'], 'status' => $r['status'], 'ms' => $r['ms'],
                'error' => $r['error'] ? mb_substr($r['error'], 0, 250) : null, 'checked_at' => $now]);
            $this->addToDay($site->id, $now, $r);
            $this->transition($site, $r);
            $out[] = ['site' => $site->domain] + $r;
        }
        if ($now->minute === 7) {
            DB::table('uptime_checks')->where('checked_at', '<', $now->copy()->subDays(3))->delete();
            DB::table('uptime_days')->where('day', '<', $now->copy()->subDays(90)->toDateString())->delete();
        }

        return $out;
    }

    public function url(Site $site): string
    {
        return ($site->ssl ? 'https://' : 'http://') . $site->domain . '/';
    }

    /** Figures for a site page, the bot and the sites list. */
    public function stats(Site $site): array
    {
        $since = now()->subDay();
        $day = DB::table('uptime_checks')->where('site_id', $site->id)->where('checked_at', '>=', $since)
            ->selectRaw('count(*) as n, sum(case when ok then 1 else 0 end) as up, avg(ms) as ms')->first();
        $month = DB::table('uptime_days')->where('site_id', $site->id)->where('day', '>=', now()->subDays(29)->toDateString())
            ->selectRaw('sum(checks) as n, sum(up) as up')->first();
        $last = DB::table('uptime_checks')->where('site_id', $site->id)->latest('checked_at')->first();
        $days = DB::table('uptime_days')->where('site_id', $site->id)->where('day', '>=', now()->subDays(29)->toDateString())->get()->keyBy(fn ($d) => (string) $d->day);
        $chart = [];
        foreach (range(29, 0) as $ago) {
            $date = now()->subDays($ago)->toDateString();
            $d = $days[$date] ?? null;
            $chart[] = ['day' => $date, 'pct' => $d && $d->checks ? round($d->up / $d->checks * 100, 2) : null, 'ms' => $d && $d->checks ? (int) round($d->ms_total / max(1, $d->up ?: $d->checks)) : null];
        }

        return [
            'state' => $site->uptime_state,
            'since' => $site->uptime_since,
            'day_pct' => $day->n ? round($day->up / $day->n * 100, 2) : null,
            'month_pct' => $month->n ? round($month->up / $month->n * 100, 2) : null,
            'avg_ms' => $day->ms !== null ? (int) round($day->ms) : null,
            'last' => $last,
            'chart' => $chart,
        ];
    }

    /** 30 small bars, green to red, for a site page (Tailwind classes: the page's HTML sanitizer drops style attributes). */
    public function chartHtml(array $chart): string
    {
        $bars = '';
        foreach ($chart as $d) {
            $color = $d['pct'] === null ? 'bg-gray-200 dark:bg-gray-700' : ($d['pct'] >= 99.9 ? 'bg-emerald-500' : ($d['pct'] >= 99 ? 'bg-lime-500' : ($d['pct'] >= 95 ? 'bg-amber-500' : 'bg-red-500')));
            $title = Carbon::parse($d['day'])->format('D j M') . ': ' . ($d['pct'] === null ? 'no data' : $d['pct'] . '% up' . ($d['ms'] ? ", {$d['ms']} ms" : ''));
            $bars .= '<span title="' . e($title) . '" class="h-9 flex-1 rounded-sm ' . $color . '"></span>';
        }

        return '<div class="flex items-end gap-[3px]">' . $bars . '</div>'
            . '<div class="mt-1 flex justify-between text-[11px] text-gray-400"><span>30 days ago</span><span>today</span></div>';
    }

    private function fetch($sites): array
    {
        $responses = Http::pool(fn (Pool $pool) => $sites->map(fn (Site $s) => $pool->as((string) $s->id)
            ->timeout(15)->connectTimeout(8)->withUserAgent('AriyaPanel-Uptime/1.0')->withOptions(['allow_redirects' => ['max' => 3]])
            ->get($this->url($s)))->all());
        $out = [];
        foreach ($sites as $site) {
            $r = $responses[(string) $site->id] ?? null;
            if ($r instanceof \Illuminate\Http\Client\Response) {
                $ms = (int) round(($r->handlerStats()['total_time'] ?? 0) * 1000);
                $out[$site->id] = ['ok' => $r->status() < 500, 'status' => $r->status(), 'ms' => $ms, 'error' => $r->status() >= 500 ? "HTTP {$r->status()}" : null];
            } else {
                $msg = $r instanceof \Throwable ? $r->getMessage() : 'no answer';
                $out[$site->id] = ['ok' => false, 'status' => null, 'ms' => null, 'error' => preg_replace('/ \(see https?:[^)]*\)/', '', $msg)];
            }
        }

        return $out;
    }

    private function fake($sites): array
    {
        return $sites->mapWithKeys(fn (Site $s) => [$s->id => ['ok' => true, 'status' => 200, 'ms' => 60 + crc32($s->domain . now()->minute) % 240, 'error' => null]])->all();
    }

    private function addToDay(int $siteId, Carbon $now, array $r): void
    {
        $day = $now->toDateString();
        $row = ['checks' => DB::raw('checks + 1'), 'up' => DB::raw('up + ' . ($r['ok'] ? 1 : 0)), 'ms_total' => DB::raw('ms_total + ' . ($r['ok'] ? (int) $r['ms'] : 0))];
        if (! DB::table('uptime_days')->where('site_id', $siteId)->where('day', $day)->update($row)) {
            DB::table('uptime_days')->insertOrIgnore(['site_id' => $siteId, 'day' => $day, 'checks' => 1, 'up' => $r['ok'] ? 1 : 0, 'ms_total' => $r['ok'] ? (int) $r['ms'] : 0]);
        }
    }

    private function transition(Site $site, array $r): void
    {
        $tg = app(Telegram::class);
        if ($r['ok']) {
            if ($site->uptime_state === 'down') {
                $down = $site->uptime_since ? $site->uptime_since->diffForHumans(null, true) : 'a while';
                $tg->notifyAdmins('🟢 <b>' . e($site->domain) . "</b> is back up after {$down} (HTTP {$r['status']}, {$r['ms']} ms).");
                Activity::log('uptime.up', $site->domain, true, "back after {$down}");
            }
            if ($site->uptime_state !== 'up' || $site->uptime_fails) {
                $site->forceFill(['uptime_state' => 'up', 'uptime_since' => $site->uptime_state === 'up' ? $site->uptime_since : now(), 'uptime_fails' => 0])->saveQuietly();
            }

            return;
        }
        $fails = $site->uptime_fails + 1;
        if ($fails >= self::FAILS_TO_ALERT && $site->uptime_state !== 'down') {
            $site->forceFill(['uptime_state' => 'down', 'uptime_since' => now(), 'uptime_fails' => $fails])->saveQuietly();
            $tg->notifyAdmins('🔴 <b>' . e($site->domain) . '</b> is DOWN — ' . e($r['error'] ?? 'no answer') . "\nChecked {$fails} times in a row from this server.",
                [[['text' => '🌐 Site', 'callback_data' => 'site:' . $site->id], ['text' => '🟢 Node apps', 'callback_data' => 'apps']]]);
            Activity::log('uptime.down', $site->domain, false, $r['error']);
        } else {
            $site->forceFill(['uptime_fails' => min($fails, 60000)])->saveQuietly();
        }
    }
}
