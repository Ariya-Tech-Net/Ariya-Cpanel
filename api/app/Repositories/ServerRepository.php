<?php

namespace App\Repositories;

use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\Mail\Forwarder;
use App\Models\Mail\MailDomain;
use App\Models\Mail\Mailbox;
use App\Models\Site;
use App\Schemas\Admin\ActivityTable;
use App\Schemas\Sites\ServerSiteTable;
use App\Schemas\Mail\MailboxTable;
use App\Services\Cloudflare;
use App\Services\HelperException;
use App\Services\NginxInventory;
use App\Services\Pm2;
use App\Services\ServerHelper;
use App\Services\Settings;
use App\Support\ArrayTable;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Form\DynamicForm;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Models\Show\DynamicShow;
use AriyaTech\DynamicUI\Models\Show\Sections\TableSection;
use AriyaTech\DynamicUI\Models\Show\ShowField;
use AriyaTech\DynamicUI\Models\Show\Sections\KeyValueSection;
use AriyaTech\DynamicUI\Models\Show\ShowAction;
use AriyaTech\DynamicUI\Models\Show\ShowColumn;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableFilter;
use AriyaTech\DynamicUI\Support\ServerStatus;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class ServerRepository
{
    public const SERVICE_LABELS = [
        'nginx' => 'Web server (nginx)',
        'php8.2-fpm' => 'PHP 8.2 (FPM)',
        'mariadb' => 'Database (MariaDB)',
        'postfix' => 'Mail transfer (Postfix)',
        'dovecot' => 'Mailboxes, IMAP/POP3 (Dovecot)',
        'opendkim' => 'DKIM signing (OpenDKIM)',
        'redis-server' => 'Cache (Redis)',
        'fail2ban' => 'Intrusion protection (fail2ban)',
        'pdns' => 'DNS server (PowerDNS)',
    ];

    /** A panel without email does not show (or restart) the mail services. */
    public static function hiddenService(string $name): bool
    {
        return ! config('panel.mail') && in_array($name, ['postfix', 'dovecot', 'opendkim'], true);
    }

    public function __construct(
        private readonly ServerHelper $helper,
        private readonly NginxInventory $inventory,
        private readonly Settings $settings,
        private readonly Cloudflare $cloudflare,
        private readonly CertificateRepository $certificates,
        private readonly Pm2 $pm2,
    ) {
    }

    public function status(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('panel.status');
        }
        try {
            return Cache::remember('panel.status', 30, fn () => $this->helper->call('status'));
        } catch (HelperException $e) {
            return ['services' => [], 'mail_queue' => null, 'error' => $e->getMessage()];
        }
    }

    /** Live CPU / memory / disk / load for the home status card (polled every few seconds). */
    public function liveStatus(): array
    {
        if (config('panel.helper.mode') === 'fake') {
            // Local development: steady demo figures, not the workstation's.
            $gb = 1024 ** 3;

            return [
                'cpu' => ['percent' => 12.4, 'cores' => 8, 'load' => [0.62, 0.71, 0.66]],
                'memory' => ['total' => 32 * $gb, 'used' => (int) (11.6 * $gb), 'available' => (int) (20.4 * $gb), 'percent' => 36.3],
                'disk' => ['path' => '/', 'total' => 480 * $gb, 'used' => 171 * $gb, 'free' => 309 * $gb, 'percent' => 35.6],
                'uptime' => 41 * 86400 + 5 * 3600,
                'taken_at' => now()->toIso8601String(),
            ];
        }
        $snap = (new ServerStatus(diskPath: '/'))->snapshot();

        return array_intersect_key($snap, array_flip(['cpu', 'memory', 'disk', 'uptime', 'taken_at']));
    }

    /** Everything the cPanel-style home screen shows, in one request. */
    public function home(): array
    {
        $status = $this->status();
        try {
            $certs = $this->certificates->all();
        } catch (HelperException) {
            $certs = [];
        }
        $expiring = collect($certs)->filter(fn ($c) => ($c['days_left'] ?? 0) <= 20)
            ->map(fn ($c) => ['name' => $c['name'], 'days_left' => $c['days_left']])->values();

        try {
            $mail = config('panel.mail') ? ['domains' => MailDomain::count(), 'accounts' => Mailbox::count(), 'forwarders' => Forwarder::count()]
                : ['domains' => null, 'accounts' => null, 'forwarders' => null];
        } catch (\Throwable) {
            $mail = ['domains' => null, 'accounts' => null, 'forwarders' => null];
        }

        return [
            'server' => array_merge((new ServerStatus(diskPath: '/'))->snapshot(), [
                'ip' => $this->settings->get('server_ip'),
                'mail_host' => $this->settings->get('mail_host'),
                'panel_version' => config('panel.version'),
            ], config('panel.helper.mode') === 'fake'
                // Local development: show demo machine details, not the workstation's.
                ? ['hostname' => 'demo-server', 'os' => 'Ubuntu 22.04.5 LTS', 'php' => '8.2.29', 'ip' => '203.0.113.10', 'mail_host' => 'mail.demo-company.com']
                : []),
            'features' => ['mail' => (bool) config('panel.mail')],
            'two_factor' => ($me = auth('sanctum')->user()) ? \App\Services\TwoFactor::enabled($me) : true,
            'services' => collect($status['services'] ?? [])->reject(fn ($s, $name) => self::hiddenService($name))->map(fn ($state, $name) => [
                'name' => $name, 'label' => self::SERVICE_LABELS[$name] ?? $name, 'state' => $state,
            ])->values(),
            'helper_error' => $status['error'] ?? (($status['helper_version'] ?? 0) < config('panel.helper.version')
                ? ServerHelper::outdated() : null),
            'counts' => [
                'sites' => Site::count(),
                'server_sites' => count($this->inventory->unmanaged()),
                'certificates' => count($certs),
                'expiring' => $expiring->count(),
                'mail_queue' => $status['mail_queue'] ?? null,
                ...$mail,
            ],
            'expiring' => $expiring,
            'cloudflare' => $this->cloudflare->configured(),
            'recent' => ActivityLog::query()->with('admin')->latest()->limit(8)->get()->map(fn ($l) => [
                'action' => $l->action, 'subject' => $l->subject, 'success' => $l->success,
                'admin' => $l->admin?->name ?? 'system', 'at' => $l->created_at?->diffForHumans(),
            ]),
        ];
    }

    public function serverSites(Request $request): LengthAwarePaginator
    {
        return ArrayTable::paginate($this->inventory->unmanaged(), (new ServerSiteTable)->build(), $request);
    }

    public function activity(Request $request): LengthAwarePaginator
    {
        $filters = $request->all();
        if (is_string($filters['filters'] ?? null)) {
            $filters['filters'] = json_decode($filters['filters'], true) ?: [];
        }
        $page = TableFilter::for((new ActivityTable)->build())->apply(ActivityLog::query()->with('admin'), $filters);
        $page->setCollection($page->getCollection()->map(fn ($l) => ActivityTable::row($l)));

        return $page;
    }

    public const SCRIPT_COLORS = ['Running…' => BadgeColor::Amber, 'Queued' => BadgeColor::Blue, 'OK' => BadgeColor::Green, 'Failed' => BadgeColor::Red, 'Never run' => BadgeColor::Gray];

    /** Table rows for deploy scripts: last run, when, how long, Run and log buttons. */
    public function scriptRows(array $list, array $state): array
    {
        return array_map(function (array $s) use ($state) {
            $r = $state['results'][$s['id']] ?? null;
            $status = match ($r['status'] ?? null) {
                'running' => 'Running…', 'queued' => 'Queued', 'succeeded' => 'OK', 'failed' => 'Failed', default => 'Never run',
            };

            return [
                'id' => $s['id'],
                'project' => $s['project'],
                'path' => $s['path'],
                'status' => $status,
                'last' => isset($r['finished_at']) ? \Carbon\Carbon::parse($r['finished_at'])->diffForHumans() : (isset($r['started_at']) ? 'started ' . \Carbon\Carbon::parse($r['started_at'])->diffForHumans() : '—'),
                'took' => isset($r['ms']) ? ActivityTable::took($r['ms']) : '—',
                'actions' => array_values(array_filter([
                    ! $state['running'] ? (new ColumnAction(link: route('admin.scripts.run', $s['id']), iconName: LucideIcons::Play,
                        label: 'Run', tailwindClasses: TailwindClasses::TextSuccess))->method(FormMethods::Post)->tooltip('Run ' . $s['project'] . '/all.sh')->toArray() : null,
                    (new ColumnAction(link: "/deploy-scripts/{$s['id']}", iconName: LucideIcons::ScrollText))->tooltip('Script and log')->toArray(),
                ])),
            ];
        }, $list);
    }

    /** Deploy scripts: every project's all.sh, with Run / Run all and each one's last result. */
    public function deployScriptsPage(): DynamicShow
    {
        $scripts = app(\App\Services\DeployScripts::class);
        $list = $scripts->list();
        $state = $scripts->state();
        $colors = self::SCRIPT_COLORS;

        $rows = $this->scriptRows($list, $state);

        $running = $state['running'] ? ($scripts->find((string) $state['current'])['project'] ?? 'starting') : null;

        return DynamicShow::make('Deploy scripts',
            'Each project\'s all.sh (git pull, install, build, reload). They run as the panel user, one at a time, in the background. '
            . 'Folders scanned: ' . implode(', ', $scripts->roots()) . '.', LucideIcons::Rocket)
            ->actions(array_values(array_filter([
                $list && ! $state['running'] ? ShowAction::link('Run all (' . count($list) . ')', route('admin.scripts.run-all'), LucideIcons::Play,
                    FormMethods::Post, TailwindClasses::TextSuccess) : null,
                ShowAction::link('Refresh', '/deploy-scripts', LucideIcons::RefreshCw),
            ])))
            ->section(TableSection::make($running ? "Running now: {$running}" : 'Projects', LucideIcons::FolderGit2,
                'No all.sh found. Put one in a project folder (or its api/, nuxt/ … folders) to deploy it from here.')
                ->columns([
                    ShowColumn::make('project', 'Project'),
                    ShowColumn::badge('status', 'Last run', $colors),
                    ShowColumn::make('last', 'When'),
                    ShowColumn::make('took', 'Took'),
                    ShowColumn::make('path', 'Script'),
                    ShowColumn::actions(),
                ])
                ->rows($rows)
                ->sortableColumns([]))
            ->refreshInterval($state['running'] ? 4 : null);
    }

    /** One deploy script: its content and the output of its last run. */
    public function deployScriptPage(string $id): DynamicShow
    {
        $scripts = app(\App\Services\DeployScripts::class);
        $s = $scripts->find($id) ?? abort(404);
        $state = $scripts->state();
        $r = $state['results'][$id] ?? null;
        $pre = fn (string $text) => '<pre style="white-space:pre-wrap;word-break:break-word;max-height:40rem;overflow:auto;font-size:12px;line-height:1.55;margin:0">' . e($text) . '</pre>';
        $log = $scripts->log($id);
        $content = $scripts->fake() ? "cd nuxt\nbash all.sh\ncd ../api\nbash all.sh\n" : (string) @file_get_contents($s['path'], false, null, 0, 20000);

        return DynamicShow::make($s['project'] . '/all.sh', $s['path'], LucideIcons::Rocket)
            ->actions(array_values(array_filter([
                ! $state['running'] ? ShowAction::link('Run now', route('admin.scripts.run', $id), LucideIcons::Play, FormMethods::Post, TailwindClasses::TextSuccess) : null,
                ShowAction::link('Refresh', "/deploy-scripts/{$id}", LucideIcons::RefreshCw),
                ShowAction::link('All deploy scripts', '/deploy-scripts', LucideIcons::ArrowLeft),
            ])))
            ->refreshInterval(in_array($r['status'] ?? '', ['running', 'queued'], true) ? 3 : null)
            ->section(KeyValueSection::make(($r['status'] ?? '') === 'running' ? 'Log (running… updates by itself)' : (($r['status'] ?? '') === 'queued' ? 'Waiting for the build before it' : 'Last run log'), LucideIcons::Terminal)->addMany(array_filter([
                $r && isset($r['finished_at']) ? ShowField::badge('Result', $r['status'] === 'succeeded' ? 'OK' : 'Failed', $r['status'] === 'succeeded' ? BadgeColor::Green : BadgeColor::Red) : null,
                $r && isset($r['finished_at']) ? ShowField::text('Finished', \Carbon\Carbon::parse($r['finished_at'])->diffForHumans() . (isset($r['ms']) ? ' — took ' . ActivityTable::took($r['ms']) : '')) : null,
                ShowField::html('Output', $log !== '' ? $pre($log) : '<p style="margin:0;color:#6b7280">Not run from the panel yet.</p>')->colSpan(2),
            ])))
            ->section(KeyValueSection::make('Script', LucideIcons::FileCode)->addMany([
                ShowField::html('all.sh', $pre($content))->colSpan(2),
                ShowField::text('Runs in', $s['dir']),
                ShowField::dateTime('Last changed', date('Y-m-d H:i:s', $s['modified'])),
            ]));
    }

    /** Updates screen: installed vs latest, what changed, automatic updates, last run's log. */
    public function updatesPage(): DynamicShow
    {
        $updater = app(\App\Services\Updater::class);
        $installed = $updater->installed();
        $check = $updater->check();
        $state = $updater->state();
        $auto = $this->settings->get('auto_update', '1') === '1';
        $running = $state['status'] === 'running';
        $pre = fn (string $text) => '<pre style="white-space:pre-wrap;word-break:break-word;max-height:30rem;overflow:auto;font-size:12px;line-height:1.55;margin:0">' . e($text) . '</pre>';

        $status = match (true) {
            $running => ['Updating now…', BadgeColor::Amber],
            (bool) $check['error'] => ['Cannot check', BadgeColor::Red],
            $check['available'] => ["Version {$check['version']} available", BadgeColor::Blue],
            default => ['Up to date', BadgeColor::Green],
        };

        $page = DynamicShow::make('Updates', 'Ariya cPanel ' . $installed['version'] . ($installed['commit'] ? " ({$installed['commit']})" : ''), LucideIcons::RefreshCw)
            ->actions(array_values(array_filter([
                $check['available'] && ! $running
                    ? ShowAction::link('Update now to ' . $check['version'], route('admin.update.start'), LucideIcons::Download, FormMethods::Post, TailwindClasses::TextSuccess) : null,
                ShowAction::link('Check now', route('admin.update.check'), LucideIcons::RefreshCw, FormMethods::Post),
                ShowAction::link($auto ? 'Turn automatic updates off' : 'Turn automatic updates on', route('admin.update.auto'),
                    $auto ? LucideIcons::PowerOff : LucideIcons::Power, FormMethods::Post, $auto ? TailwindClasses::TextWarning : TailwindClasses::TextSuccess),
            ])))
            ->section(KeyValueSection::make('Version', LucideIcons::Package)->addMany(array_filter([
                ShowField::badge('Status', $status[0], $status[1]),
                ShowField::text('Installed', $installed['version']),
                ShowField::text('Latest', $check['version'] ?? '—'),
                ShowField::text('Last checked', $check['checked_at'] ? \Carbon\Carbon::parse($check['checked_at'])->diffForHumans() : '—'),
                ShowField::badge('Automatic updates', $auto ? 'On — every night at 04:23' : 'Off', $auto ? BadgeColor::Green : BadgeColor::Gray),
                ShowField::text('Last update', isset($state['finished_at'])
                    ? ucfirst($state['status']) . ' ' . \Carbon\Carbon::parse($state['finished_at'])->diffForHumans() . " ({$state['from']} → {$state['to']})" : '—'),
                $check['error'] ? ShowField::text('Problem', $check['error'])->colSpan(2) : null,
                $check['helper_changed'] ? ShowField::text('Needs root afterwards',
                    'This update needs one root step (setup-root.sh changed, or the installed root helper is too old to update itself). Everything else installs by itself; then run on the server: sudo bash '
                    . $updater->root() . '/server/setup-root.sh')->colSpan(2) : null,
            ])));

        if ($check['changes']) {
            $page->section(TableSection::make('What is new', LucideIcons::ListChecks, '')
                ->columns([ShowColumn::make('commit', 'Commit'), ShowColumn::make('subject', 'Change')])
                ->rows(array_map(fn ($c, $i) => ['id' => $i] + $c, $check['changes'], array_keys($check['changes'])))
                ->sortableColumns([]));
        }

        $log = implode("\n", $updater->logTail(400));

        return $page->section(KeyValueSection::make($running ? 'Update log (running…)' : 'Last update log', LucideIcons::Terminal)->addMany([
            ShowField::html('Output', $log !== '' ? $pre($log) : '<p style="margin:0;color:#6b7280">No update has run yet.</p>')->colSpan(2),
        ]));
    }

    /** One action's log: who, when, from where, and every command it ran with its output. */
    public function activityPage(ActivityLog $log): DynamicShow
    {
        $pre = fn (?string $text) => '<pre style="white-space:pre-wrap;word-break:break-word;max-height:36rem;overflow:auto;'
            . 'font-size:12px;line-height:1.55;margin:0">' . e($text) . '</pre>';

        $logSection = KeyValueSection::make('Log', LucideIcons::Terminal)->addMany([
            ShowField::html('Commands and output', $log->output
                ? $pre($log->output)
                : '<p style="margin:0;color:#6b7280">This action ran no server commands (or was logged before action logs existed).</p>')->colSpan(2),
        ]);

        // The log first: it is what you open this page for.
        return DynamicShow::make($log->action, ($log->subject ?: 'No subject') . ' — ' . $log->created_at?->toDayDateTimeString(), LucideIcons::ScrollText)
            ->actions([ShowAction::link('Back to the activity log', '/activity', LucideIcons::ArrowLeft)])
            ->section($logSection)
            ->section(KeyValueSection::make('Action', LucideIcons::History)->addMany(array_filter([
                ShowField::badge('Result', $log->success ? 'OK' : 'Failed', $log->success ? BadgeColor::Green : BadgeColor::Red),
                ShowField::text('Admin', $log->admin ? "{$log->admin->name} ({$log->admin->email})" : 'system'),
                ShowField::dateTime('When', $log->created_at?->toDateTimeString()),
                ShowField::text('From IP', $log->ip ?: '—'),
                ShowField::text('Server time', ActivityTable::took($log->duration_ms)),
                ShowField::text('Subject', $log->subject ?: '—'),
                $log->details ? ShowField::html('Details', $pre($log->details))->colSpan(2) : null,
            ])));
    }

    public function servicesPage(): DynamicShow
    {
        $status = $this->status(true);
        $colors = ['active' => BadgeColor::Green, 'inactive' => BadgeColor::Gray, 'failed' => BadgeColor::Red];

        $rows = collect($status['services'] ?? [])->reject(fn ($s, $name) => self::hiddenService($name))->map(fn ($state, $name) => [
            'id' => $name,
            'label' => self::SERVICE_LABELS[$name] ?? $name,
            'name' => $name,
            'state' => $state,
            'actions' => isset(\App\Http\Controllers\Admin\ServerController::ACTIONS[$name])
                ? [(new ColumnAction(link: route('admin.services.restart', $name), iconName: LucideIcons::RotateCw,
                    label: ucfirst(\App\Http\Controllers\Admin\ServerController::ACTIONS[$name]), tailwindClasses: TailwindClasses::TextWarning))
                    ->method(FormMethods::Post)->toArray()]
                : [],
        ])->values()->all();

        $section = TableSection::make('Services', LucideIcons::Server, $status['error'] ?? 'No services reported.')
            ->columns([
                ShowColumn::make('label', 'Service'),
                ShowColumn::make('name', 'Unit'),
                ShowColumn::badge('state', 'State', $colors),
                ShowColumn::actions(),
            ])
            ->rows($rows)
            ->sortableColumns([]);

        $host = config('panel.helper.mode') === 'fake' ? 'demo-server' : gethostname();

        return DynamicShow::make('Services', 'System services and Node apps on ' . $host, LucideIcons::Server)
            ->section($section)
            ->section($this->pm2Section());
    }

    /** Services → Node apps: the panel user's pm2 processes. */
    private function pm2Section(): TableSection
    {
        try {
            $apps = $this->pm2->list();
            $empty = 'pm2 runs no processes.';
        } catch (HelperException $e) {
            $apps = [];
            $empty = $e->getMessage();
        }
        $colors = ['online' => BadgeColor::Green, 'stopped' => BadgeColor::Gray, 'errored' => BadgeColor::Red,
            'launching' => BadgeColor::Amber, 'stopping' => BadgeColor::Amber];
        $act = fn (array $a, string $action, LucideIcons $icon, TailwindClasses $color) => (new ColumnAction(
            link: route('admin.pm2.action', [$a['id'], $action]), iconName: $icon, tailwindClasses: $color))
            ->method(FormMethods::Post)->tooltip(ucfirst($action))->toArray();

        $rows = array_map(fn (array $a) => [
            'id' => $a['id'],
            'pm_id' => (string) $a['id'],
            'name' => $a['name'] . ($this->pm2->isSelf($a) ? ' (this panel)' : ''),
            'port' => $a['port'] ? (string) $a['port'] : '—',
            'status' => $a['status'],
            'uptime' => $a['uptime_since'] ? \Carbon\Carbon::createFromTimestamp($a['uptime_since'])->diffForHumans(null, true) : '—',
            'restarts' => (string) $a['restarts'],
            'cpu' => $a['cpu'] . '%',
            'memory' => $a['memory'] ? round($a['memory'] / 1048576, 1) . ' MB' : '—',
            'actions' => array_values(array_filter([
                $a['status'] === 'online'
                    ? $act($a, 'restart', LucideIcons::RotateCw, TailwindClasses::TextWarning)
                    : $act($a, 'start', LucideIcons::Play, TailwindClasses::TextSuccess),
                $a['status'] === 'online' && ! $this->pm2->isSelf($a)
                    ? $act($a, 'stop', LucideIcons::Square, TailwindClasses::TextDanger) : null,
                (new ColumnAction(link: "/services/pm2/{$a['id']}/logs", iconName: LucideIcons::ScrollText))->tooltip('Logs')->toArray(),
            ])),
        ], $apps);

        return TableSection::make('Node apps (pm2)', LucideIcons::Cpu, $empty)
            ->columns([
                ShowColumn::make('pm_id', 'ID'),
                ShowColumn::make('name', 'Name'),
                ShowColumn::make('port', 'Port'),
                ShowColumn::badge('status', 'Status', $colors),
                ShowColumn::make('uptime', 'Uptime'),
                ShowColumn::make('restarts', 'Restarts'),
                ShowColumn::make('cpu', 'CPU'),
                ShowColumn::make('memory', 'Memory'),
                ShowColumn::actions(),
            ])
            ->rows($rows)
            ->sortableColumns([]);
    }

    public function pm2LogsPage(int $id): ?DynamicShow
    {
        try {
            $app = $this->pm2->find($id);
        } catch (HelperException) {
            return null;
        }
        if (! $app) {
            return null;
        }
        $logs = $this->pm2->logs($app);
        $table = fn (string $title, array $lines, LucideIcons $icon) => TableSection::make($title, $icon, 'Nothing logged.')
            ->columns([ShowColumn::make('line', 'Line')])
            ->rows(array_map(fn ($l, $i) => ['id' => $i, 'line' => $l], array_reverse($lines), array_keys($lines)))
            ->sortableColumns([]);

        return DynamicShow::make($app['name'], 'pm2 process ' . $app['id'] . ' — newest lines first', LucideIcons::ScrollText)
            ->actions([
                ShowAction::link('Back to services', '/services', LucideIcons::ArrowLeft),
                ShowAction::link('Restart', route('admin.pm2.action', [$app['id'], 'restart']), LucideIcons::RotateCw, FormMethods::Post, TailwindClasses::TextWarning),
            ])
            ->section(KeyValueSection::make('Process', LucideIcons::Cpu)->addMany([
                ShowField::badge('Status', $app['status'], $app['status'] === 'online' ? BadgeColor::Green : BadgeColor::Gray),
                ShowField::text('Port', $app['port'] ? (string) $app['port'] : '—'),
                ShowField::text('Folder', $app['cwd'] ?? '—'),
                ShowField::text('Script', $app['script'] ?? '—'),
            ]))
            ->section($table('Errors (stderr)', $logs['err'], LucideIcons::TriangleAlert))
            ->section($table('Output (stdout)', $logs['out'], LucideIcons::ScrollText));
    }

    /** "All nginx sites": the server's own vhosts, with the Import buttons. */
    public function serverSitesPage(): DynamicShow
    {
        $rows = $this->inventory->unmanaged();
        $importable = array_filter($rows, fn ($r) => $r['importable']);

        $section = TableSection::make('nginx files not managed by the panel', LucideIcons::Server, 'Every nginx site is managed by the panel.')
            ->columns([
                ShowColumn::make('hosts', 'Hostnames'),
                ShowColumn::make('target', 'Serves'),
                ShowColumn::badge('https', 'HTTPS', ['Yes' => BadgeColor::Green, 'No' => BadgeColor::Gray]),
                ShowColumn::make('certificate', 'Certificate'),
                ShowColumn::make('file', 'nginx file'),
                ShowColumn::actions(),
            ])
            ->rows(array_map(fn ($r) => [
                'id' => $r['id'],
                'hosts' => $r['hosts'] ?: '—',
                'target' => $r['target'],
                'https' => $r['ssl'] ? 'Yes' : 'No',
                'certificate' => $r['certificate'] ?? '—',
                'file' => $r['file'],
                'actions' => $r['importable']
                    ? [(new ColumnAction(link: route('admin.server-sites.import', $r['file']), iconName: LucideIcons::Download,
                        label: 'Import', tailwindClasses: TailwindClasses::TextSuccess))->method(FormMethods::Post)
                        ->tooltip('Move this file under the panel, unchanged')->toArray()]
                    : [],
            ], $rows))
            ->sortableColumns([]);

        return DynamicShow::make('All nginx sites',
            'Sites configured by hand on this server. Import moves a file under the panel unchanged '
            . '(checked with nginx -t, rolled back on failure) so you can edit, disable or hand it back from Sites. '
            . 'Default and wildcard servers stay where they are.', LucideIcons::Server)
            ->actions($importable ? [
                ShowAction::link('Import all (' . count($importable) . ')', route('admin.server-sites.import-all'),
                    LucideIcons::Download, FormMethods::Post, TailwindClasses::TextSuccess),
            ] : [])
            ->section($section);
    }

    public function queuePage(): DynamicShow
    {
        try {
            $queue = $this->helper->call('mail-queue')['queue'] ?? [];
            $error = null;
        } catch (HelperException $e) {
            $queue = [];
            $error = $e->getMessage();
        }

        $rows = array_map(fn ($q) => [
            'id' => $q['id'],
            'queue' => $q['queue'],
            'arrival' => $q['arrival'] ? date('Y-m-d H:i', (int) $q['arrival']) : '',
            'sender' => $q['sender'] ?: '(bounce)',
            'recipients' => implode(', ', $q['recipients'] ?? []),
            'size' => MailboxTable::bytes((int) $q['size']),
            'reason' => $q['reason'] ?: '—',
            'actions' => [(new ColumnAction(link: route('admin.mail-queue.destroy', $q['id']), emitName: ColumnAction::deleteButtonClickedEventName,
                iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete message')->toArray()],
        ], $queue);

        $section = TableSection::make('Messages waiting (' . count($rows) . ')', LucideIcons::Mails, $error ?? 'The mail queue is empty.')
            ->columns([
                ShowColumn::make('arrival', 'Queued'),
                ShowColumn::badge('queue', 'Queue', ['deferred' => BadgeColor::Amber, 'active' => BadgeColor::Blue, 'hold' => BadgeColor::Gray]),
                ShowColumn::make('sender', 'From'),
                ShowColumn::make('recipients', 'To'),
                ShowColumn::make('size', 'Size'),
                ShowColumn::make('reason', 'Why it is waiting'),
                ShowColumn::actions(),
            ])
            ->rows($rows);

        return DynamicShow::make('Mail queue', 'Outgoing mail Postfix has not delivered yet', LucideIcons::Mails)
            ->actions([
                ShowAction::link('Retry all now', route('admin.mail-queue.flush'), LucideIcons::Send, FormMethods::Post),
                ShowAction::link('Delete all', route('admin.mail-queue.purge'), LucideIcons::Trash2, FormMethods::Post, TailwindClasses::TextDanger),
            ])
            ->section($section);
    }

    public function settingsForm(): DynamicForm
    {
        return DynamicForm::make(route('admin.settings.update'), '/settings')
            ->method(FormMethods::Put)
            ->title('Panel settings')
            ->actionButton('Save settings')
            ->addMany([
                ...(config('panel.mail') ? [DynamicInput::boolean('mail_enabled', 'Mail service enabled')->value(app(\App\Services\Webmail::class)->mailOn() ?? true)->optional()->colSpan(2)
                    ->helper('Off stops and disables Postfix, Dovecot and OpenDKIM, removes Roundcube and disables the webmail sites. '
                        . 'Mailboxes, accounts, aliases, DKIM keys, Roundcube\'s settings and every database are kept, and turning it back on restores them. '
                        . 'While off, this server neither receives mail nor sends it (apps that send through it too).')] : []),
                DynamicInput::password('cloudflare_token', 'Cloudflare API token')->optional()
                    ->helper($this->cloudflare->configured()
                        ? 'A token is saved (encrypted). Leave empty to keep it; type a new one to replace it.'
                        : 'Create one at dash.cloudflare.com → My Profile → API Tokens with Zone:Read and DNS:Edit.'),
                DynamicInput::boolean('cloudflare_remove', 'Remove the saved Cloudflare token')->value(false)->optional(),
                DynamicInput::password('telegram_token', 'Telegram bot token')->optional()
                    ->helper(app(\App\Services\Telegram\Telegram::class)->configured()
                        ? 'Connected as @' . app(\App\Services\Telegram\Telegram::class)->botName() . ' (token saved encrypted). Leave empty to keep it. Link your chat on Settings → Telegram bot.'
                        : 'Control the panel from Telegram: make a bot with @BotFather (/newbot) and paste its token here.'),
                DynamicInput::boolean('telegram_remove', 'Disconnect the Telegram bot')->value(false)->optional(),
                DynamicInput::text('server_ip', 'Server public IPv4')->value($this->settings->get('server_ip'))->required()
                    ->helper('Used for the A records of new sites and the SPF record.'),
                ...(config('panel.mail') ? [DynamicInput::text('mail_host', 'Mail server hostname')->value($this->settings->get('mail_host'))->required()
                    ->helper('The MX target of every email domain.')] : []),
                DynamicInput::email('certbot_email', "Let's Encrypt contact email")->value($this->settings->get('certbot_email'))->required(),
                DynamicInput::select('dmarc_policy', 'DMARC policy for new records')->staticOptions([
                    new \AriyaTech\DynamicUI\Models\Form\SelectInputValue('none', 'none — monitor only'),
                    new \AriyaTech\DynamicUI\Models\Form\SelectInputValue('quarantine', 'quarantine — send failures to spam'),
                    new \AriyaTech\DynamicUI\Models\Form\SelectInputValue('reject', 'reject — refuse failures'),
                ])->value($this->settings->get('dmarc_policy'))->required(),
            ]);
    }

    public function adminForm(?Admin $admin = null)
    {
        return (new \App\Schemas\Admin\AdminForm)->build($admin);
    }
}
