<?php

namespace App\Repositories;

use App\Services\AppErrors;
use App\Services\Metrics;
use App\Services\ServerHelper;
use App\Services\Settings;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Dashboard\ChartSeries;
use AriyaTech\DynamicUI\Models\Dashboard\ChartWidget;
use AriyaTech\DynamicUI\Models\Dashboard\DynamicDashboard;
use AriyaTech\DynamicUI\Models\Dashboard\StatCard;
use AriyaTech\DynamicUI\Models\Form\DynamicForm;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Models\Show\DynamicShow;
use AriyaTech\DynamicUI\Models\Show\Sections\KeyValueSection;
use AriyaTech\DynamicUI\Models\Show\Sections\TableSection;
use AriyaTech\DynamicUI\Models\Show\ShowAction;
use AriyaTech\DynamicUI\Models\Show\ShowColumn;
use AriyaTech\DynamicUI\Models\Show\ShowField;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Server graphs and alert limits, errors in the hosted apps, system package updates. */
class HealthRepository
{
    public const ALERTS = ['alert_cpu' => 90, 'alert_mem' => 90, 'alert_disk' => 90, 'alert_minutes' => 10];

    public function __construct(
        private readonly Metrics $metrics,
        private readonly Settings $settings,
        private readonly ServerHelper $helper,
        private readonly AppErrors $errors,
    ) {
    }

    public function limit(string $key): int
    {
        return (int) ($this->settings->get($key) ?: self::ALERTS[$key]);
    }

    // ---- graphs ---------------------------------------------------------------------

    public function graphs(bool $week = false): DynamicDashboard
    {
        $s = $week ? $this->metrics->series(24 * 7, 360) : $this->metrics->series(24, 60);
        $last = fn (string $k) => collect($s[$k])->filter(fn ($v) => $v !== null)->last();
        $peak = fn (string $k) => collect($s[$k])->filter(fn ($v) => $v !== null)->max();
        $range = $week ? 'last 7 days, 6-hour averages' : 'last 24 hours, hourly averages';
        $color = fn ($v, $limit) => $v === null ? BadgeColor::Gray : ($v >= $limit ? BadgeColor::Red : ($v >= $limit * 0.8 ? BadgeColor::Amber : BadgeColor::Green));
        $spark = fn (string $k) => array_values(array_slice(array_map(fn ($v) => $v ?? 0, $s[$k]), -24));

        return DynamicDashboard::make('Server graphs')->icon(LucideIcons::ChartLine)
            ->description("CPU, memory, disk, load and traffic: {$range}. Telegram warns when a limit is passed.")
            ->stats(
                StatCard::make('cpu', 'CPU now', $last('cpu') ?? '—')->affix(null, '%')->icon(LucideIcons::Cpu)->color($color($last('cpu'), $this->limit('alert_cpu')))->sparkline($spark('cpu')),
                StatCard::make('mem', 'Memory now', $last('mem') ?? '—')->affix(null, '%')->icon(LucideIcons::MemoryStick)->color($color($last('mem'), $this->limit('alert_mem')))->sparkline($spark('mem')),
                StatCard::make('disk', 'Disk used', $last('disk') ?? '—')->affix(null, '%')->icon(LucideIcons::HardDrive)->color($color($last('disk'), $this->limit('alert_disk')))->link('/disk'),
                StatCard::make('alerts', 'Alert limits', $this->limit('alert_cpu') . '/' . $this->limit('alert_mem') . '/' . $this->limit('alert_disk') . '%')->icon(LucideIcons::Bell)->link('/metrics/alerts'),
            )
            ->widgets(
                ChartWidget::area($s['labels'])->title('CPU and memory')->subtitle('Peak CPU ' . ($peak('cpu') ?? '—') . '%, peak memory ' . ($peak('mem') ?? '—') . '%')
                    ->series(ChartSeries::make('CPU', $s['cpu']), ChartSeries::make('Memory', $s['mem']))->valueSuffix('%')->icon(LucideIcons::Cpu)->span(12)
                    ->link($week ? '/metrics' : '/metrics/week', $week ? 'Last 24 hours' : 'Last 7 days'),
                ChartWidget::line($s['labels'])->title('Load average (1 min)')->subtitle('Above the number of CPU cores, work waits')->series(ChartSeries::make('Load', $s['load1']))->icon(LucideIcons::Gauge)->half(),
                ChartWidget::area($s['labels'])->title('Network traffic')->subtitle('Megabits per second')
                    ->series(ChartSeries::make('In', $s['in']), ChartSeries::make('Out', $s['out']))->valueSuffix(' Mbit/s')->icon(LucideIcons::Network)->half(),
                ChartWidget::line($s['labels'])->title('Disk used')->series(ChartSeries::make('Disk', $s['disk']))->valueSuffix('%')->icon(LucideIcons::HardDrive)->span(12),
            );
    }

    public function alertsForm(): DynamicForm
    {
        return DynamicForm::make(route('admin.health.alerts'), '/metrics')->method(FormMethods::Put)->title('Alert limits')->actionButton('Save')->addMany([
            DynamicInput::number('alert_cpu', 'CPU (%)')->value($this->limit('alert_cpu'))->required()->helper('Warn when the average stays above this.'),
            DynamicInput::number('alert_mem', 'Memory (%)')->value($this->limit('alert_mem'))->required()->helper('Used memory, without the cache Linux frees on demand.'),
            DynamicInput::number('alert_disk', 'Disk (%)')->value($this->limit('alert_disk'))->required()->helper('Warned once a day while it stays above.'),
            DynamicInput::number('alert_minutes', 'For at least (minutes)')->value($this->limit('alert_minutes'))->required()->helper('Short spikes (a build, the nightly backup) are not worth a message.'),
        ]);
    }

    // ---- app errors -------------------------------------------------------------------

    public function errorsPage(): DynamicShow
    {
        $muted = $this->errors->muted();
        $apps = app(ToolsRepository::class)->laravelApps();
        $day = DB::table('app_errors')->where('last_at', '>=', now()->subDay())->selectRaw('app, SUM(count) as n')->groupBy('app')->pluck('n', 'app');
        $rows = DB::table('app_errors')->orderByDesc('last_at')->limit(200)->get();
        $off = $this->settings->get('error_alerts') === '0';

        return DynamicShow::make('App errors', 'Errors logged by the Laravel apps on this server (storage/logs/laravel*.log), checked every minute.', LucideIcons::Bug)
            ->actions([
                ShowAction::link($off ? 'Turn Telegram alerts on' : 'Turn Telegram alerts off', route('admin.health.errors.toggle'), $off ? LucideIcons::Bell : LucideIcons::BellOff, FormMethods::Post),
                $rows->isNotEmpty() ? ShowAction::link('Clear the list', route('admin.health.errors.clear'), LucideIcons::Trash2, FormMethods::Post, TailwindClasses::TextDanger) : null,
            ])
            ->section(TableSection::make('Errors', LucideIcons::Bug, 'No errors logged since watching started. 🎉')->columns([
                ShowColumn::make('app', 'App'), ShowColumn::badge('level', 'Level', ['ERROR' => BadgeColor::Amber, 'CRITICAL' => BadgeColor::Red, 'ALERT' => BadgeColor::Red, 'EMERGENCY' => BadgeColor::Red]),
                ShowColumn::make('message', 'Message'), ShowColumn::make('count', 'Times'), ShowColumn::make('last', 'Last seen'), ShowColumn::actions(),
            ])->rows($rows->map(fn ($r) => [
                'id' => $r->id, 'app' => AppErrors::label($r->app), 'level' => $r->level,
                'message' => mb_substr($r->message, 0, 260) . ($r->location ? ' — ' . str_replace($r->app . '/', '', $r->location) : ''),
                'count' => $r->count, 'last' => Carbon::parse($r->last_at)->diffForHumans(),
                'actions' => [(new ColumnAction(route('admin.health.errors.destroy', $r->id), ColumnAction::deleteButtonClickedEventName, LucideIcons::Check, null, TailwindClasses::TextSuccess))->tooltip('Fixed: remove')->toArray()],
            ])->all())->sortableColumns([]))
            ->section(TableSection::make('Apps watched', LucideIcons::Eye, 'No Laravel apps found in the project folders.')->columns([
                ShowColumn::make('app', 'App'), ShowColumn::make('folder', 'Folder'), ShowColumn::badge('alerts', 'Telegram', ['on' => BadgeColor::Green, 'muted' => BadgeColor::Gray, 'off for all' => BadgeColor::Gray]),
                ShowColumn::make('day', 'Errors in 24 h'), ShowColumn::actions(),
            ])->rows(array_map(fn ($dir) => [
                'id' => md5($dir), 'app' => AppErrors::label($dir), 'folder' => $dir,
                'alerts' => $off ? 'off for all' : (in_array($dir, $muted, true) ? 'muted' : 'on'), 'day' => (int) ($day[$dir] ?? 0),
                'actions' => [ColumnAction::linkAction(route('admin.health.errors.mute') . '?app=' . urlencode($dir), in_array($dir, $muted, true) ? LucideIcons::Bell : LucideIcons::BellOff,
                    in_array($dir, $muted, true) ? 'Unmute' : 'Mute', null, null, FormMethods::Post)],
            ], $apps))->sortableColumns([]));
    }

    // ---- system updates ---------------------------------------------------------------

    public function packagesStatus(): array
    {
        return $this->helper->call('apt', ['status'], null, 180);
    }

    public function packagesPage(): DynamicShow
    {
        $show = DynamicShow::make('System updates', 'Ubuntu package updates for this server: security fixes first.', LucideIcons::PackageCheck);
        try {
            $s = $this->packagesStatus();
        } catch (\Throwable $e) {
            return $show->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Error', $e->getMessage())]));
        }
        $job = cache('panel.apt.job');
        $security = array_values(array_filter($s['packages'], fn ($p) => $p['security']));
        $show->actions($job ? [] : array_values(array_filter([
            ShowAction::link('Check now', route('admin.health.apt', 'refresh'), LucideIcons::RefreshCw, FormMethods::Post),
            $security ? ShowAction::link('Install ' . count($security) . ' security ' . (count($security) === 1 ? 'update' : 'updates'), route('admin.health.apt', 'security'), LucideIcons::ShieldCheck, FormMethods::Post, TailwindClasses::TextSuccess) : null,
            $s['packages'] ? ShowAction::link('Install all ' . count($s['packages']), route('admin.health.apt', 'all'), LucideIcons::Package, FormMethods::Post, TailwindClasses::TextWarning) : null,
        ])));
        $show->section(KeyValueSection::make('This server', LucideIcons::Server)->addMany(array_values(array_filter([
            $job ? ShowField::badge('Now', $job, BadgeColor::Blue) : null,
            ShowField::text('System', ($s['os'] ?? '?') . ' · kernel ' . ($s['kernel'] ?? '?')),
            ShowField::text('Last checked', $s['checked_at'] ? Carbon::createFromTimestamp($s['checked_at'])->diffForHumans() : 'never'),
            ShowField::badge('Security updates', (string) count($security), $security ? BadgeColor::Amber : BadgeColor::Green),
            ShowField::badge('All updates', (string) count($s['packages']), $s['packages'] ? BadgeColor::Blue : BadgeColor::Green),
            ShowField::badge('Restart needed', $s['reboot'] ? 'yes' . ($s['reboot_for'] ? ' — ' . implode(', ', array_slice($s['reboot_for'], 0, 4)) : '') : 'no', $s['reboot'] ? BadgeColor::Amber : BadgeColor::Green),
            ShowField::badge('Automatic security updates', $s['unattended'] ? 'on' : 'off', $s['unattended'] ? BadgeColor::Green : BadgeColor::Gray),
            $s['held'] ? ShowField::text('Held back on purpose', implode(', ', $s['held'])) : null,
            ShowField::text('Good to know', 'Updates keep your changed config files and never remove a package. nginx, PHP or MySQL restart for a second when they are updated. '
                . ($s['reboot'] ? 'A new kernel only takes effect after a restart: run sudo reboot over SSH at a quiet hour (sites are down for about a minute).' : ''))->colSpan(2),
        ]))));

        return $show->section(TableSection::make('Waiting', LucideIcons::Package, 'Everything is up to date.')->columns([
            ShowColumn::make('name', 'Package'), ShowColumn::make('from', 'Installed'), ShowColumn::make('version', 'New'),
            ShowColumn::badge('kind', 'Kind', ['security' => BadgeColor::Amber, 'update' => BadgeColor::Gray]),
        ])->rows(array_map(fn ($p) => ['id' => $p['name'], 'name' => $p['name'], 'from' => $p['from'], 'version' => $p['version'], 'kind' => $p['security'] ? 'security' : 'update'],
            [...$security, ...array_filter($s['packages'], fn ($p) => ! $p['security'])]))->sortableColumns([]));
    }
}
