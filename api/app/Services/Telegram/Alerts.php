<?php

namespace App\Services\Telegram;

use App\Repositories\CertificateRepository;
use App\Repositories\ServerRepository;
use App\Services\HelperException;
use App\Services\Pm2;
use App\Services\Updater;
use Illuminate\Support\Facades\Cache;

/**
 * What the bot tells admins without being asked (panel:telegram-watch, every
 * 10 minutes). Each alert fires once: on a change of state, or once a day while a
 * problem lasts, so a chat never floods.
 */
class Alerts
{
    public function __construct(
        private readonly Telegram $tg,
        private readonly CertificateRepository $certificates,
        private readonly ServerRepository $server,
        private readonly Pm2 $pm2,
        private readonly Updater $updater,
    ) {
    }

    /** @return array<int, string> the alerts sent */
    public function run(): array
    {
        if (! $this->tg->configured()) {
            return [];
        }
        $alerts = [...$this->certificates(), ...$this->services(), ...$this->apps(), ...$this->disk(), ...$this->load(), ...$this->packages(), ...$this->update()];
        foreach ($alerts as [$html, $keyboard]) {
            $this->tg->notifyAdmins($html, $keyboard);
        }

        return array_map(fn ($a) => strip_tags($a[0]), $alerts);
    }

    private function certificates(): array
    {
        try {
            $certs = $this->certificates->all(true);
        } catch (HelperException) {
            return [];
        }
        $out = [];
        foreach ($certs as $c) {
            $days = $c['days_left'] ?? null;
            if ($days === null || $days > 14 || ! $this->once("cert.{$c['name']}." . now()->toDateString())) {
                continue;
            }
            $out[] = [($days <= 3 ? '🔴' : '🟡') . ' <b>Certificate ' . Telegram::e($c['name']) . "</b> expires in {$days} day" . ($days === 1 ? '' : 's')
                . '. Certbot renews automatically at 30 days, so it is probably failing — check that its names still reach this server.',
                [[['text' => '🔒 Certificates', 'callback_data' => 'certs']]]];
        }

        return $out;
    }

    private function services(): array
    {
        $status = $this->server->status(true);
        $out = [];
        foreach ($status['services'] ?? [] as $name => $state) {
            if (ServerRepository::hiddenService($name)) {
                continue;
            }
            $before = Cache::get("tg.svc.{$name}");
            Cache::forever("tg.svc.{$name}", $state);
            if ($before === null || $before === $state) {
                continue;
            }
            $out[] = $state === 'active'
                ? ['🟢 <b>' . Telegram::e($name) . '</b> is running again.', null]
                : ['🔴 <b>' . Telegram::e($name) . '</b> is ' . Telegram::e($state) . ' (was ' . Telegram::e($before) . ').', [[['text' => '⚙️ Services', 'callback_data' => 'services']]]];
        }

        return $out;
    }

    private function apps(): array
    {
        try {
            $apps = $this->pm2->list();
        } catch (HelperException) {
            return [];
        }
        $out = [];
        foreach ($apps as $a) {
            $key = "tg.pm2.{$a['name']}";
            $before = Cache::get($key);
            Cache::forever($key, ['status' => $a['status'], 'restarts' => $a['restarts']]);
            if ($before === null) {
                continue;
            }
            if ($before['status'] !== $a['status']) {
                $out[] = $a['status'] === 'online'
                    ? ['🟢 Node app <b>' . Telegram::e($a['name']) . '</b> is online again.', null]
                    : ['🔴 Node app <b>' . Telegram::e($a['name']) . '</b> is ' . Telegram::e($a['status']) . '.', [[['text' => '📜 Logs', 'callback_data' => 'applog:' . $a['id']], ['text' => '🟢 Node apps', 'callback_data' => 'apps']]]];
            } elseif ($a['restarts'] - $before['restarts'] >= 5) {
                $out[] = ['🔁 Node app <b>' . Telegram::e($a['name']) . '</b> restarted ' . ($a['restarts'] - $before['restarts']) . ' times in the last minutes — it may be crashing.',
                    [[['text' => '📜 Logs', 'callback_data' => 'applog:' . $a['id']]]]];
            }
        }

        return $out;
    }

    private function disk(): array
    {
        $disk = $this->server->liveStatus()['disk'] ?? null;
        if (! $disk || ($disk['percent'] ?? 0) < app(\App\Repositories\HealthRepository::class)->limit('alert_disk') || ! $this->once('disk.' . now()->toDateString())) {
            return [];
        }

        return [['💽 <b>Disk ' . round($disk['percent']) . '% full</b> — ' . number_format($disk['free'] / 1024 ** 3, 1) . ' GB left on ' . Telegram::e($disk['path']) . '.', null]];
    }

    /** CPU or memory above its limit for the set minutes (from the per-minute samples); and back to normal. */
    private function load(): array
    {
        $health = app(\App\Repositories\HealthRepository::class);
        $metrics = app(\App\Services\Metrics::class);
        $minutes = $health->limit('alert_minutes');
        $out = [];
        foreach (['cpu' => ['CPU', 'alert_cpu'], 'mem' => ['Memory', 'alert_mem']] as $col => [$label, $key]) {
            $avg = $metrics->average($col, $minutes);
            if ($avg === null) {
                continue;
            }
            $high = $avg >= $health->limit($key);
            $was = Cache::get("tg.high.{$col}", false);
            Cache::forever("tg.high.{$col}", $high);
            if ($high && ! $was) {
                $busiest = $col === 'cpu' ? array_filter($metrics->busiest($minutes), fn ($b) => $b['share'] >= 1) : [];
                $out[] = ['🔥 <b>' . $label . ' at ' . round($avg) . '%</b> on average for ' . $minutes . ' minutes (limit ' . $health->limit($key) . '%).'
                    . ($col === 'mem' ? ' If it reaches 100%, Linux starts killing processes.' : ' Sites may be slow.')
                    . ($busiest ? "\nBusiest: " . implode(', ', array_map(fn ($b) => Telegram::e(\App\Repositories\ProcessRepository::label($b['kind'], $b['name'])) . ' ' . round($b['share']) . '%', $busiest)) : ''),
                    [[['text' => '🔍 Processes', 'url' => config('panel.ui_url') . '/processes'], ['text' => '📈 Server graphs', 'url' => config('panel.ui_url') . '/metrics']],
                        [['text' => '🟢 Node apps', 'callback_data' => 'apps']]]];
            } elseif (! $high && $was) {
                $out[] = ['🟢 ' . $label . ' is back to normal (' . round($avg) . '%).', null];
            }
        }

        return $out;
    }

    /** Once a day: is the apt list worth a look (security fixes waiting, a restart needed)? */
    private function packages(): array
    {
        if (config('panel.helper.mode') === 'fake' || ! Cache::add('tg.apt.checked', true, now()->addDay())) {
            return [];
        }
        try {
            $s = app(\App\Repositories\HealthRepository::class)->packagesStatus();
        } catch (\Throwable) {
            return [];
        }
        $security = count(array_filter($s['packages'] ?? [], fn ($p) => $p['security']));
        $lines = [];
        if ($security && $this->once('apt.' . now()->format('o-W'))) {
            $lines[] = "📦 <b>{$security} security " . ($security === 1 ? 'update' : 'updates') . '</b> waiting for this server.';
        }
        if (($s['reboot'] ?? false) && $this->once('reboot.' . now()->format('o-W'))) {
            $lines[] = '🔄 <b>A restart is needed</b> to finish earlier updates (' . Telegram::e(implode(', ', array_slice($s['reboot_for'] ?? [], 0, 3)) ?: 'kernel') . ').';
        }

        return $lines ? [[implode("\n", $lines), [[['text' => '📦 System updates', 'url' => config('panel.ui_url') . '/packages']]]]] : [];
    }

    private function update(): array
    {
        $check = $this->updater->check();
        if (! ($check['available'] ?? false) || ! $check['version'] || ! $this->once('update.' . $check['version'])) {
            return [];
        }

        return [['⬆️ <b>Ariya cPanel ' . Telegram::e($check['version']) . '</b> is available (you have ' . Telegram::e(config('panel.version')) . ').',
            [[['text' => '⬆️ See what\'s new', 'callback_data' => 'update']]]]];
    }

    private function once(string $key): bool
    {
        return Cache::add("tg.once.{$key}", true, now()->addDays(2));
    }
}
