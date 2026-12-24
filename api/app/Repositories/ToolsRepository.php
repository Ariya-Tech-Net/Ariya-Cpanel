<?php

namespace App\Repositories;

use App\Services\CronTab;
use App\Services\DotEnv;
use App\Services\HelperException;
use App\Services\Pm2;
use App\Services\ServerHelper;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Form\DynamicForm;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Models\Form\SelectInputValue;
use AriyaTech\DynamicUI\Models\Show\DynamicShow;
use AriyaTech\DynamicUI\Models\Show\Sections\KeyValueSection;
use AriyaTech\DynamicUI\Models\Show\Sections\TableSection;
use AriyaTech\DynamicUI\Models\Show\ShowAction;
use AriyaTech\DynamicUI\Models\Show\ShowColumn;
use AriyaTech\DynamicUI\Models\Show\ShowField;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/** Tools: cron jobs, disk usage, nginx logs, .env files, queue workers. */
class ToolsRepository
{
    public function __construct(private readonly ServerHelper $helper)
    {
    }

    private function problem(DynamicShow $show, \Throwable $e): DynamicShow
    {
        return $show->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Error', $e->getMessage())]));
    }

    private function pre(array $lines): string
    {
        return '<pre class="m-0 max-h-80 overflow-auto whitespace-pre-wrap text-xs leading-relaxed">' . e(implode("\n", $lines) ?: '(nothing)') . '</pre>';
    }

    // ---- cron ---------------------------------------------------------------------------

    public function cronPage(): DynamicShow
    {
        $cron = app(CronTab::class);
        $user = config('panel.helper.mode') === 'fake' ? 'deploy' : (posix_getpwuid(posix_geteuid())['name'] ?? 'the panel user');
        $show = DynamicShow::make('Cron jobs', "The scheduled commands of {$user}'s crontab — the user the projects run as.", LucideIcons::Clock);
        try {
            $jobs = $cron->jobs();
            $mailOff = $cron->mailOff();
        } catch (HelperException $e) {
            return $this->problem($show, $e);
        }
        $noisy = collect($jobs)->filter(fn ($j) => $j['enabled'] && ! $j['quiet'])->count();
        $show->actions([
            ShowAction::link('Add cron job', '/cron/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess),
            ShowAction::link($mailOff ? 'Allow cron mail' : 'Stop cron mail', route('admin.cron.mail') . '?off=' . ($mailOff ? 0 : 1), LucideIcons::MailX, FormMethods::Post),
        ]);
        $show->section(KeyValueSection::make('Mail', LucideIcons::Mail)->addMany([
            ShowField::badge('Cron output by mail', $mailOff ? 'Off (MAILTO="")' : 'On', $mailOff ? BadgeColor::Green : ($noisy ? BadgeColor::Amber : BadgeColor::Gray)),
            ShowField::text('Why it matters', $mailOff ? 'Cron sends no mail for any job.'
                : ($noisy ? "{$noisy} jobs print output that cron mails to the panel user on every run — for an every-minute job that is 1,440 mails a day. Click \"Stop cron mail\", or \"Track\" a job."
                    : 'Every job is quiet (tracked, or its output goes to a file).')),
        ]));

        return $show->section(TableSection::make('Jobs', LucideIcons::Clock, 'No cron jobs.')->columns([
            ShowColumn::make('when', 'When'),
            ShowColumn::make('command', 'Command'),
            ShowColumn::make('project', 'Project'),
            ShowColumn::make('last', 'Last run'),
            ShowColumn::badge('state', 'State', ['Active' => BadgeColor::Green, 'Paused' => BadgeColor::Gray, 'Panel' => BadgeColor::Blue, 'Failing' => BadgeColor::Red]),
            ShowColumn::actions(),
        ])->rows(array_map(fn ($j) => [
            'id' => $j['key'],
            'when' => CronTab::human($j['schedule']),
            'command' => mb_strimwidth($j['command'], 0, 110, '…'),
            'project' => $j['panel'] ? 'this panel' : ($j['project'] ?? '—'),
            'last' => $j['last'] ? Carbon::createFromTimestamp($j['last']['at'])->diffForHumans() . ' · ' . ($j['last']['code'] === 0 ? 'ok' : 'exit ' . $j['last']['code']) . ' · ' . $j['last']['seconds'] . ' s'
                : ($j['tracked'] ? 'not run yet' : ($j['panel'] ? '—' : 'not tracked')),
            'state' => $j['panel'] ? 'Panel' : (! $j['enabled'] ? 'Paused' : (($j['last']['code'] ?? 0) !== 0 ? 'Failing' : 'Active')),
            'actions' => $j['panel'] ? [] : array_values(array_filter([
                $j['tracked'] ? ColumnAction::linkAction('/cron/' . $j['key'], LucideIcons::Eye) : ColumnAction::linkAction(route('admin.cron.track', $j['key']), LucideIcons::Activity, null, TailwindClasses::TextSuccess, null, FormMethods::Post),
                ColumnAction::linkAction(route('admin.cron.toggle', $j['key']), $j['enabled'] ? LucideIcons::Pause : LucideIcons::Play, null, TailwindClasses::TextWarning, null, FormMethods::Post),
                (new ColumnAction(route('admin.cron.destroy', $j['key']), ColumnAction::deleteButtonClickedEventName, LucideIcons::Trash2, null, TailwindClasses::TextDanger))->tooltip('Delete')->toArray(),
            ])),
        ], $jobs))->sortableColumns([]));
    }

    public function cronJobPage(string $key): ?DynamicShow
    {
        $j = collect(app(CronTab::class)->jobs())->firstWhere('key', $key);
        if (! $j || ! $j['tracked']) {
            return null;
        }
        $l = $j['last'];

        return DynamicShow::make(CronTab::human($j['schedule']), $j['command'], LucideIcons::Clock)
            ->actions([ShowAction::link('Back', '/cron', LucideIcons::ArrowLeft)])
            ->section(KeyValueSection::make('Last run', LucideIcons::Activity)->addMany([
                ShowField::text('When', $l ? Carbon::createFromTimestamp($l['at'])->format('D j M H:i:s') . ' (' . Carbon::createFromTimestamp($l['at'])->diffForHumans() . ')' : 'Not run yet'),
                ShowField::badge('Result', $l ? ($l['code'] === 0 ? 'Exit 0 (ok)' : 'Exit ' . $l['code']) : '—', $l && $l['code'] === 0 ? BadgeColor::Green : ($l ? BadgeColor::Red : BadgeColor::Gray)),
                ShowField::text('Took', $l ? $l['seconds'] . ' s' : '—'),
                ShowField::text('Schedule', $j['schedule']),
                ShowField::html('Output (last 50 lines)', $this->pre($l['output'] ?? []))->colSpan(2),
            ]));
    }

    public function cronForm(): DynamicForm
    {
        return DynamicForm::make(route('admin.cron.store'), '/cron')->title('Add cron job')->actionButton('Add')->addMany([
            DynamicInput::select('preset', 'When')->staticOptions([
                new SelectInputValue('* * * * *', 'Every minute'),
                new SelectInputValue('*/5 * * * *', 'Every 5 minutes'),
                new SelectInputValue('*/15 * * * *', 'Every 15 minutes'),
                new SelectInputValue('0 * * * *', 'Every hour'),
                new SelectInputValue('30 3 * * *', 'Every day at 03:30'),
                new SelectInputValue('0 4 * * 0', 'Every Sunday at 04:00'),
                new SelectInputValue('custom', 'Custom (below)'),
            ])->value('* * * * *')->required(),
            DynamicInput::text('schedule', 'Custom schedule')->optional()->helper('Five fields: minute hour day month weekday, e.g. 15 2 * * 1-5. Or @reboot, @daily.'),
            DynamicInput::text('command', 'Command')->required()->colSpan(2)
                ->helper('For a Laravel project: php /var/www/sites/<project>/api/artisan schedule:run'),
            DynamicInput::boolean('track', 'Track runs (last run, exit code and output on this page; no cron mail)')->value(true)->optional()->colSpan(2),
        ]);
    }

    // ---- disk ---------------------------------------------------------------------------

    public function diskPage(): DynamicShow
    {
        $show = DynamicShow::make('Disk usage', 'What takes space on this server, by project.', LucideIcons::HardDrive);
        $file = storage_path('app/disk.json');
        $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $running = (bool) cache('panel.disk.running');
        $show->actions(array_filter([! $running ? ShowAction::link('Measure now', route('admin.disk.refresh'), LucideIcons::RefreshCw, FormMethods::Post, TailwindClasses::TextSuccess) : null]));
        if (! $d) {
            return $show->section(KeyValueSection::make('Not measured yet', LucideIcons::HardDrive)->addMany([
                ShowField::text('Status', $running ? 'Measuring… (a minute or two; refresh)' : 'Click "Measure now". It also runs every night.'),
            ]));
        }
        $disk = $d['disk'];
        $pct = $disk['size'] ? round($disk['used'] / $disk['size'] * 100) : 0;
        $bar = fn (int $bytes, int $max, string $color = 'bg-blue-500') => '<div class="flex items-center gap-3"><div class="h-2.5 w-48 shrink-0 rounded-full bg-gray-100 dark:bg-gray-800">'
            . '<div class="h-2.5 rounded-full ' . $color . ' w-[' . max(5, (int) (round($bytes / max(1, $max) * 20) * 5)) . '%]"></div></div>'
            . '<span class="w-20 text-end text-sm tabular-nums">' . Number::fileSize($bytes, 1) . '</span></div>';
        $show->section(KeyValueSection::make('Disk', LucideIcons::HardDrive)->addMany([
            ShowField::badge('Used', "{$pct}% · " . Number::fileSize($disk['used'], 1) . ' of ' . Number::fileSize($disk['size'], 1), $pct >= 90 ? BadgeColor::Red : ($pct >= 75 ? BadgeColor::Amber : BadgeColor::Green)),
            ShowField::text('Free', Number::fileSize($disk['free'], 1)),
            ShowField::text('Measured', Carbon::createFromTimestamp($d['at'])->diffForHumans() . ($running ? ' — measuring again…' : '')),
        ]));
        $max = max(array_column($d['projects'], 'bytes') ?: [1]);
        $show->section(TableSection::make('Projects', LucideIcons::FolderKanban)->columns([
            ShowColumn::make('name', 'Project'),
            ShowColumn::make('size', 'Size', \AriyaTech\DynamicUI\enums\ShowFieldType::Html),
            ShowColumn::make('parts', 'Biggest parts'),
        ])->rows(array_map(fn ($p) => [
            'id' => $p['name'], 'name' => $p['name'], 'size' => $bar($p['bytes'], $max),
            'parts' => collect($p['parts'])->take(4)->map(fn ($b, $k) => $k . ' ' . Number::fileSize($b, 1))->implode(' · ') ?: '—',
        ], $d['projects']))->sortableColumns([]));
        $omax = max($d['other'] ?: [1]);

        return $show->section(TableSection::make('Elsewhere', LucideIcons::Server)->columns([
            ShowColumn::make('name', 'What'), ShowColumn::make('size', 'Size', \AriyaTech\DynamicUI\enums\ShowFieldType::Html),
        ])->rows(collect($d['other'])->map(fn ($b, $k) => ['id' => $k, 'name' => $k, 'size' => $bar($b, $omax, 'bg-gray-400')])->values()->all())->sortableColumns([]));
    }

    // ---- logs ---------------------------------------------------------------------------

    public function logsPage(): DynamicShow
    {
        $show = DynamicShow::make('Logs', 'nginx access and error logs of every site.', LucideIcons::ScrollText);
        try {
            $files = $this->helper->call('log-files')['files'];
        } catch (HelperException $e) {
            return $this->problem($show, $e);
        }

        return $show->section(TableSection::make('nginx logs', LucideIcons::ScrollText, 'No logs in /var/log/nginx.')->columns([
            ShowColumn::make('name', 'File'), ShowColumn::make('size', 'Size'), ShowColumn::make('changed', 'Last written'), ShowColumn::actions(),
        ])->rows(array_map(fn ($f) => [
            'id' => $f['name'], 'name' => $f['name'], 'size' => Number::fileSize($f['bytes'], 1),
            'changed' => Carbon::createFromTimestamp($f['modified'])->diffForHumans(),
            'actions' => [ColumnAction::linkAction('/logs/' . $f['name'], LucideIcons::Eye)],
        ], collect($files)->sortByDesc('modified')->values()->all()))->sortableColumns([]));
    }

    public function logPage(string $name, ?string $q): ?DynamicShow
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.log(\.1)?$/', $name)) {
            return null;
        }
        $q = $q !== null ? mb_substr(trim($q), 0, 200) : null;
        $show = DynamicShow::make($name, $q ? "Lines matching \"{$q}\"" : 'The newest lines', LucideIcons::ScrollText);
        $access = ! str_contains($name, 'error');
        $base = '/logs/' . $name;
        $show->actions(array_values(array_filter([
            ShowAction::link('Search…', $base . '/search', LucideIcons::Search),
            $access ? ShowAction::link('404s', $base . '?q=status:404', LucideIcons::FileQuestion) : null,
            $access ? ShowAction::link('5xx errors', $base . '?q=status:5xx', LucideIcons::TriangleAlert, null, TailwindClasses::TextDanger) : null,
            $q ? ShowAction::link('All lines', $base, LucideIcons::X) : null,
            ShowAction::link('All logs', '/logs', LucideIcons::ArrowLeft),
        ])));
        try {
            $read = $this->helper->call('log-read', array_values(array_filter([$name, '300', ...($q ? preg_split('/\s+/', $q) : [])])));
            $stats = $access && ! $q ? $this->helper->call('log-stats', [$name], null, 60) : null;
        } catch (HelperException $e) {
            return $this->problem($show, $e);
        }
        if ($stats && $stats['requests']) {
            $s = $stats['status'];
            $show->section(KeyValueSection::make('Last ' . number_format($stats['requests']) . ' requests', LucideIcons::ChartPie)->addMany([
                ShowField::text('Period', $stats['first'] . ' → ' . $stats['last']),
                ShowField::text('Status codes', collect(['2xx', '3xx', '4xx', '5xx'])->map(fn ($k) => $k . ' ' . number_format($s[$k] ?? 0))->implode(' · ')),
                ShowField::html('Top 404s', $this->pre(array_map(fn ($r) => str_pad((string) $r['count'], 6) . $r['key'], $stats['not_found']))),
                ShowField::html('Top 5xx', $this->pre(array_map(fn ($r) => str_pad((string) $r['count'], 6) . $r['key'], $stats['errors']))),
                ShowField::html('Busiest IPs', $this->pre(array_map(fn ($r) => str_pad((string) $r['count'], 8) . $r['key'], $stats['ips'])))->colSpan(2),
            ]));
        }

        return $show->section(KeyValueSection::make(($q ? number_format($read['matched']) . ' matches — newest ' . count($read['lines']) : 'Newest ' . count($read['lines']) . ' lines') . ' (oldest first)', LucideIcons::Terminal)->addMany([
            ShowField::html('Lines', '<pre class="m-0 max-h-[32rem] overflow-auto whitespace-pre text-xs leading-relaxed">' . e(implode("\n", $read['lines']) ?: '(no lines)') . '</pre>')->colSpan(2),
        ]));
    }

    public function logSearchForm(string $name): ?DynamicForm
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.log(\.1)?$/', $name)) {
            return null;
        }

        return DynamicForm::make(route('admin.logs.search'), '/logs/' . $name)->title('Search ' . $name)->actionButton('Search')->addMany([
            DynamicInput::hidden('file')->value($name),
            DynamicInput::text('q', 'Find')->required()->colSpan(2)->helper('Words that must all be on the line (an IP, a path, "POST /login"), or status:404, status:5xx, status:301.'),
        ]);
    }

    // ---- .env ---------------------------------------------------------------------------

    /** @return array<int, array{path: string, project: string}> */
    public function envFiles(): array
    {
        return collect(app(\App\Services\Backups::class)->targets())
            ->flatMap(fn ($t) => collect($t['files'])->filter(fn ($f) => basename($f) === '.env')
                ->map(fn ($f) => ['path' => rtrim($t['dir'], '/') . '/' . $f, 'project' => $t['name']]))
            ->values()->all();
    }

    public function envPage(): DynamicShow
    {
        $show = DynamicShow::make('.env files', 'Each project\'s settings. Secrets are hidden; every save keeps the previous version.', LucideIcons::FileLock);
        try {
            $files = $this->envFiles();
        } catch (HelperException $e) {
            return $this->problem($show, $e);
        }

        return $show->section(TableSection::make('Files', LucideIcons::FileLock, 'No project .env files found.')->columns([
            ShowColumn::make('project', 'Project'), ShowColumn::make('path', 'File'), ShowColumn::actions(),
        ])->rows(array_map(fn ($f) => [
            'id' => $f['path'], 'project' => $f['project'], 'path' => $f['path'],
            'actions' => [ColumnAction::linkAction('/env/view?file=' . urlencode($f['path']), LucideIcons::Eye), ColumnAction::linkAction('/env/edit?file=' . urlencode($f['path']), LucideIcons::Pen)],
        ], $files))->sortableColumns([]));
    }

    public function envView(string $path): ?DynamicShow
    {
        try {
            $r = $this->helper->call('env-read', [$path]);
        } catch (HelperException) {
            return null;
        }
        $pairs = collect(DotEnv::parse($r['content']))->where('type', 'pair')->values();

        return DynamicShow::make('.env', $r['path'], LucideIcons::FileLock)
            ->actions([
                ShowAction::link('Edit', '/env/edit?file=' . urlencode($r['path']), LucideIcons::Pen, null, TailwindClasses::TextSuccess),
                ShowAction::link('All .env files', '/env', LucideIcons::ArrowLeft),
            ])
            ->section(TableSection::make($pairs->count() . ' settings', LucideIcons::ListChecks)->columns([
                ShowColumn::make('key', 'Key'), ShowColumn::make('value', 'Value'),
            ])->rows($pairs->map(fn ($p) => ['id' => $p['key'], 'key' => $p['key'], 'value' => DotEnv::secret($p['key']) ? DotEnv::mask($p['value']) : mb_strimwidth($p['value'], 0, 120, '…')])->all())->sortableColumns([]))
            ->section(TableSection::make('Previous versions', LucideIcons::History, 'None yet — the first save keeps one.')->columns([
                ShowColumn::make('when', 'Saved before'), ShowColumn::actions(),
            ])->rows(array_map(fn ($v) => [
                'id' => $v, 'when' => Carbon::createFromFormat('Y-m-d_His', $v)->format('D j M Y, H:i:s'),
                'actions' => [ColumnAction::linkAction(route('admin.env.restore') . '?file=' . urlencode($r['path']) . '&version=' . $v, LucideIcons::ArchiveRestore, null, TailwindClasses::TextWarning, null, FormMethods::Post)],
            ], $r['versions']))->sortableColumns([]));
    }

    public function envForm(string $path): ?DynamicForm
    {
        try {
            $r = $this->helper->call('env-read', [$path]);
        } catch (HelperException) {
            return null;
        }
        $pairs = collect(DotEnv::parse($r['content']))->where('type', 'pair')->unique('key')->values();
        $fields = [DynamicInput::hidden('file')->value($r['path']), DynamicInput::hidden('keys')->value(json_encode($pairs->pluck('key')))];
        foreach ($pairs as $i => $p) {
            $fields[] = DotEnv::secret($p['key'])
                ? DynamicInput::password("v{$i}", $p['key'])->optional()->helper('Hidden (' . DotEnv::mask($p['value']) . '). Leave empty to keep it.')
                : DynamicInput::text("v{$i}", $p['key'])->value($p['value'])->optional();
        }
        $fields[] = DynamicInput::textarea('add', 'Add settings')->optional()->colSpan(2)->helper('One per line: KEY=value');
        $fields[] = DynamicInput::textarea('remove', 'Remove settings')->optional()->colSpan(2)->helper('Key names, one per line.');

        return DynamicForm::make(route('admin.env.update'), '/env/view?file=' . urlencode($r['path']))->method(FormMethods::Put)
            ->title('Edit ' . $r['path'])->actionButton('Save (keeps a copy of the current file)')->addMany($fields);
    }

    // ---- queue workers ------------------------------------------------------------------

    /** Laravel apps (folders with artisan) under the project roots. */
    public function laravelApps(): array
    {
        if (config('panel.helper.mode') === 'fake') {
            return ['/var/www/sites/demo-shop/api', '/var/www/sites/demo-blog'];
        }
        $self = dirname(base_path());
        $apps = [];
        foreach (app(\App\Services\DeployScripts::class)->projectRoots() as $root) {
            foreach ([...glob("{$root}/*/artisan") ?: [], ...glob("{$root}/*/*/artisan") ?: []] as $artisan) {
                if (! str_starts_with($artisan, $self . '/')) {
                    $apps[] = dirname($artisan);
                }
            }
        }

        return array_values(array_unique($apps));
    }

    public function workersPage(): DynamicShow
    {
        $show = DynamicShow::make('Queue workers', 'Laravel queue workers kept running by pm2 (restarted if they crash, and after a reboot).', LucideIcons::Layers);
        try {
            $workers = app(Pm2::class)->workers();
        } catch (HelperException $e) {
            return $this->problem($show, $e);
        }
        $show->actions([ShowAction::link('Add worker', '/queue-workers/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess)]);

        return $show->section(TableSection::make('Workers', LucideIcons::Layers, 'No queue workers yet. Apps that dispatch jobs (mail, notifications, imports) need one, unless QUEUE_CONNECTION=sync.')->columns([
            ShowColumn::make('name', 'Name'), ShowColumn::make('app', 'App'), ShowColumn::make('command', 'Runs'),
            ShowColumn::badge('status', 'Status', ['online' => BadgeColor::Green, 'stopped' => BadgeColor::Gray, 'errored' => BadgeColor::Red]),
            ShowColumn::make('uptime', 'Up for'), ShowColumn::make('restarts', 'Restarts'), ShowColumn::actions(),
        ])->rows(array_map(fn ($w) => [
            'id' => $w['id'], 'name' => $w['name'], 'app' => $w['cwd'], 'command' => 'php ' . implode(' ', $w['args']), 'status' => $w['status'],
            'uptime' => $w['uptime_since'] ? Carbon::createFromTimestamp($w['uptime_since'])->diffForHumans(null, true) : '—', 'restarts' => $w['restarts'],
            'actions' => [
                ColumnAction::linkAction(route('admin.pm2.action', [$w['id'], 'restart']), LucideIcons::RotateCcw, null, TailwindClasses::TextSuccess, null, FormMethods::Post),
                ColumnAction::linkAction(route('admin.pm2.action', [$w['id'], $w['status'] === 'online' ? 'stop' : 'start']), $w['status'] === 'online' ? LucideIcons::Pause : LucideIcons::Play, null, TailwindClasses::TextWarning, null, FormMethods::Post),
                ColumnAction::linkAction('/services/pm2/' . $w['id'] . '/logs', LucideIcons::ScrollText),
                (new ColumnAction(route('admin.workers.destroy', $w['id']), ColumnAction::deleteButtonClickedEventName, LucideIcons::Trash2, null, TailwindClasses::TextDanger))->tooltip('Remove worker')->toArray(),
            ],
        ], $workers))->sortableColumns([]));
    }

    public function workerForm(): DynamicForm
    {
        return DynamicForm::make(route('admin.workers.store'), '/queue-workers')->title('Add queue worker')->actionButton('Start worker')->addMany([
            DynamicInput::select('dir', 'Laravel app')->staticOptions(array_map(fn ($d) => new SelectInputValue($d, $d), $this->laravelApps()))->required()->colSpan(2),
            DynamicInput::text('queue', 'Queues')->optional()->helper('Comma-separated, highest priority first (e.g. high,default). Empty = the default queue.'),
            DynamicInput::number('tries', 'Tries per job')->value(3)->required(),
        ]);
    }
}
