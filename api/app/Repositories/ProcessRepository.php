<?php

namespace App\Repositories;

use App\Services\HelperException;
use App\Services\ServerHelper;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\ShowFieldType;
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
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Processes: an htop-like live view, "why is the CPU busy" findings, the busiest
 * apps over time (panel:metrics records them each minute), and one process in
 * detail with strace, signals and priority. Everything comes from the root helper
 * (proc-top, proc-show, proc-trace, proc-signal, proc-nice, proc-sql-kill).
 */
class ProcessRepository
{
    public const SIGNALS = [
        'TERM' => 'Stop (TERM): ask it to finish and exit',
        'KILL' => 'Kill (KILL): end it at once, no clean-up',
        'HUP' => 'Reload (HUP): many daemons re-read their config',
        'STOP' => 'Pause (STOP): freeze it until resumed',
        'CONT' => 'Resume (CONT): continue a paused process',
    ];

    private const STATES = ['R' => 'Running', 'S' => 'Sleeping', 'I' => 'Idle', 'D' => 'Waiting for disk', 'Z' => 'Zombie',
        'T' => 'Paused', 't' => 'Traced', 'X' => 'Dead'];

    private const KINDS = ['pm2' => 'Node app (pm2)', 'php' => 'PHP app', 'project' => 'Project', 'service' => 'Service',
        'kernel' => 'Kernel', 'session' => 'SSH sessions', 'other' => 'Program'];

    public function __construct(private readonly ServerHelper $helper)
    {
    }

    /** "PHP · eimane/api.eimane.net", "Database (MariaDB)", "pm2 · Otlub:3001". */
    public static function label(string $kind, string $name): string
    {
        return match ($kind) {
            'pm2' => 'pm2 · ' . $name,
            'php' => 'PHP · ' . $name,
            'service' => ServerRepository::SERVICE_LABELS[$name]
                ?? (preg_match('/^php([\d.]+)-fpm$/', $name, $m) ? "PHP {$m[1]} (FPM)" : (['mysql' => 'Database (MySQL)'][$name] ?? $name . ' (service)')),
            default => $name,
        };
    }

    public static function bytes(?int $b): string
    {
        if ($b === null) {
            return '—';
        }
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $i => $unit) {
            if ($b < 1024 ** ($i + 1) || $unit === 'TB') {
                return round($b / 1024 ** $i, $i >= 2 ? 1 : 0) . ' ' . $unit;
            }
        }

        return (string) $b;
    }

    public static function duration(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;

        return $h ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    }

    private static function bar(float $pct): string
    {
        $n = (int) round(max(0, min(100, $pct)) / 10);

        return str_repeat('█', $n) . str_repeat('░', 10 - $n) . ' ' . round($pct) . '%';
    }

    private static function level(float $v, float $warn, float $bad): BadgeColor
    {
        return $v >= $bad ? BadgeColor::Red : ($v >= $warn ? BadgeColor::Amber : BadgeColor::Green);
    }

    // ---- the live page ------------------------------------------------------------

    public function page(Request $request): DynamicShow
    {
        $live = $request->query('live', '1') !== '0';
        $all = $request->boolean('all');
        $group = (string) $request->query('group', '');
        $hours = in_array((int) $request->query('hours'), [1, 24, 168], true) ? (int) $request->query('hours') : 24;
        $query = fn (array $over) => '/processes?' . http_build_query(array_filter(array_merge(
            ['live' => $live ? null : '0', 'all' => $all ? '1' : null, 'group' => $group ?: null, 'hours' => $hours === 24 ? null : $hours], $over),
            fn ($v) => $v !== null && $v !== ''));

        try {
            $top = $this->helper->call('proc-top', ['400'], null, 30);
        } catch (HelperException $e) {
            return DynamicShow::make('Processes', $e->getMessage(), LucideIcons::Activity);
        }
        $history = $this->history($hours);

        $show = DynamicShow::make('Processes', 'What is using the CPU and memory, refreshed every 5 seconds. CPU of a process: 100% = one full core ('
            . $top['cores'] . ' cores here).', LucideIcons::Activity)
            ->refreshInterval($live ? 5 : null)
            ->actions([
                $live ? ShowAction::link('Pause live updates', $query(['live' => '0']), LucideIcons::Pause)
                    : ShowAction::link('Resume live updates', $query(['live' => null]), LucideIcons::Play, null, TailwindClasses::TextSuccess),
                ShowAction::link('Server graphs', '/metrics', LucideIcons::ChartLine),
            ])
            ->section($this->summary($top))
            ->section($this->findings($top, $history));

        if (count($top['per_core'] ?? []) > 1) {
            $cores = KeyValueSection::make('CPU cores', LucideIcons::Cpu);
            foreach ($top['per_core'] as $i => $pct) {
                $cores->add(ShowField::text('Core ' . ($i + 1), self::bar((float) $pct)));
            }
            $show->section($cores);
        }

        $show->section($this->groupsTable($top, $query))
            ->section($this->historyTable($history, $hours, $query))
            ->section($this->processTable($top, $all, $group, $query, $live));

        return $show;
    }

    private function summary(array $top): KeyValueSection
    {
        $c = $top['cpu'];
        $m = $top['memory'];
        $t = $top['tasks'];
        $p = $top['pressure'] ?? [];
        $memPct = $m['total'] ? round(100 * $m['used'] / $m['total'], 1) : 0;
        $load = $top['load'];

        $section = KeyValueSection::make('Right now', LucideIcons::Gauge)->addMany([
            ShowField::badge('CPU', $c['busy'] . '%', self::level($c['busy'], 60, 85)),
            ShowField::text('CPU time spent on', "apps {$c['user']}% · system {$c['system']}% · waiting for disk {$c['iowait']}% · stolen by the host {$c['steal']}%"),
            ShowField::badge('Load (1 / 5 / 15 min)', implode(' / ', $load) . ' on ' . $top['cores'] . ' cores',
                self::level($load[0] / max(1, $top['cores']), 1, 1.5)),
            ShowField::badge('Memory', self::bytes($m['used']) . ' of ' . self::bytes($m['total']) . " ({$memPct}%)", self::level($memPct, 80, 92)),
            ShowField::text('Swap', $m['swap_total'] ? self::bytes($m['swap_used']) . ' of ' . self::bytes($m['swap_total']) : 'None'),
            ShowField::text('Processes', "{$t['total']} · {$t['running']} running · {$t['disk_wait']} waiting for disk · {$t['zombie']} zombie"
                . ($t['stopped'] ? " · {$t['stopped']} paused" : '')),
            ShowField::text('Up for', Carbon::now()->subSeconds($top['uptime'])->diffForHumans(null, true)),
        ]);
        if (($p['cpu'] ?? null) !== null) {
            $section->add(ShowField::text('Waiting (last minute)', "for CPU {$p['cpu']}% · for disk {$p['io']}% · for memory {$p['memory']}% of the time"));
        }

        return $section;
    }

    /**
     * Plain-language reasons the server is busy, most important first.
     *
     * @return array<int, array{0: string, 1: string, 2: string}>  [level, finding, what to do]
     */
    public function diagnose(array $top, array $history = []): array
    {
        $out = [];
        $c = $top['cpu'];
        $cores = max(1, (int) $top['cores']);
        $groups = array_values(array_filter($top['groups'] ?? [], fn ($g) => $g['kind'] !== 'other' || $g['cpu'] > 0));
        $lead = $groups[0] ?? null;

        if ($c['steal'] >= 10) {
            $out[] = ['Host', "The provider's machine is overloaded: {$c['steal']}% of the time this server waited for a real CPU (steal).",
                'Nothing on this server causes it. Ask the hosting provider, or move to a plan with dedicated CPU.'];
        }
        if ($c['iowait'] >= 10 || ($top['tasks']['disk_wait'] ?? 0) >= 3) {
            $waiting = array_column(array_filter($top['processes'], fn ($p) => $p['state'] === 'D'), 'comm');
            $out[] = ['Disk', "The CPU is waiting for the disk ({$c['iowait']}%)" . ($waiting ? ': ' . implode(', ', array_slice(array_unique($waiting), 0, 5)) : '') . '.',
                'A backup, a big database query or heavy logging is reading/writing a lot. Inspect those processes; Disk usage shows what fills the disk.'];
        }
        if ($lead && $lead['share'] >= 15) {
            $label = self::label($lead['kind'], $lead['name']);
            $advice = match (true) {
                $lead['kind'] === 'php' => 'Requests to this app keep PHP busy. Check its traffic in Logs (top IPs and URLs): bots or one slow page are the usual cause. Trace a busy worker to see the files and queries it touches.',
                $lead['kind'] === 'service' && str_contains($lead['name'], 'fpm') => 'PHP is busy answering requests. Open the busiest php-fpm worker and Trace it: the files it opens show which site it serves. Then check that site\'s access log.',
                $lead['kind'] === 'service' && in_array($lead['name'], ['mariadb', 'mysql'], true) => 'The database is working hard. Open the mariadbd process to see the queries running now: one that runs for many seconds usually needs an index.',
                $lead['kind'] === 'pm2' => 'A Node app is busy. Look at its logs (Services & pm2); restart it if it is stuck in a loop.',
                $lead['kind'] === 'service' && $lead['name'] === 'nginx' => 'Lots of web traffic. Check the access logs and the Firewall for bots or an attack.',
                $lead['kind'] === 'kernel' => 'The kernel itself: usually memory pressure (kswapd) or heavy disk/network traffic.',
                default => 'Inspect its busiest process below to see its command, its parent and what it is doing.',
            };
            $out[] = ['Busiest', "{$label} uses {$lead['share']}% of the server's CPU ({$lead['count']} " . ($lead['count'] === 1 ? 'process' : 'processes') . ').', $advice];
        }
        foreach ($top['processes'] as $p) {
            if ($p['cpu'] >= 90 && $p['time'] >= 600 && $p['kind'] !== 'kernel') {
                $out[] = ['Runaway', "PID {$p['pid']} ({$p['comm']}) is using a full core and has used " . self::duration($p['time']) . ' of CPU time.',
                    'It may be stuck in a loop. Open it and Trace it; if it is not doing useful work, Stop it.'];
                break;
            }
        }
        if ($top['load'][0] > $cores * 1.5) {
            $out[] = ['Queue', "There is more work than cores: load {$top['load'][0]} on {$cores} cores, so requests wait in line.",
                'Fix the busiest app above, or give the server more CPU.'];
        }
        $m = $top['memory'];
        if ($m['total'] && $m['available'] / $m['total'] < 0.1) {
            $out[] = ['Memory', 'Memory is nearly full (' . self::bytes($m['available']) . ' left). Swapping makes the CPU busy too.',
                'Sort the processes by memory and restart or limit the biggest one.'];
        }
        if (($top['tasks']['zombie'] ?? 0) > 0) {
            $out[] = ['Zombies', "{$top['tasks']['zombie']} finished " . ($top['tasks']['zombie'] === 1 ? 'process was' : 'processes were') . ' not collected by their parent (zombies).',
                'Harmless unless the number keeps growing; then restart the parent program.'];
        }
        $past = $history[0] ?? null;
        if ($past && $past['avg'] >= 10 && (! $lead || $past['kind'] !== $lead['kind'] || $past['name'] !== $lead['name'])) {
            $out[] = ['History', self::label($past['kind'], $past['name']) . " used the most CPU recently: {$past['avg']}% of the server on average, peak {$past['peak']}%.",
                'It is quiet at this moment; check it when the graphs show the CPU high, or Trace it then.'];
        }
        if (! $out || ($c['busy'] < 25 && count($out) === 1 && $out[0][0] === 'History')) {
            array_unshift($out, ['OK', "The CPU is not busy right now ({$c['busy']}%).",
                'If the graphs often show it high, see "Busiest apps" below: it is recorded every minute.']);
        }

        return $out;
    }

    private function findings(array $top, array $history): TableSection
    {
        $colors = ['OK' => BadgeColor::Green, 'Host' => BadgeColor::Red, 'Disk' => BadgeColor::Amber, 'Busiest' => BadgeColor::Orange,
            'Runaway' => BadgeColor::Red, 'Queue' => BadgeColor::Amber, 'Memory' => BadgeColor::Red, 'Zombies' => BadgeColor::Gray, 'History' => BadgeColor::Blue];

        $found = $this->diagnose($top, $history);

        return TableSection::make('Why is it busy?', LucideIcons::Search)
            ->columns([ShowColumn::badge('kind', '', $colors), ShowColumn::make('finding', 'Finding'), ShowColumn::make('todo', 'What to do')])
            ->rows(array_map(fn ($f, $i) => ['id' => $i, 'kind' => $f[0], 'finding' => $f[1], 'todo' => $f[2]], $found, array_keys($found)))
            ->sortableColumns([]);
    }

    private function groupsTable(array $top, \Closure $query): TableSection
    {
        $rows = [];
        foreach (array_slice($top['groups'], 0, 15) as $i => $g) {
            $rows[] = ['id' => $i, 'app' => self::label($g['kind'], $g['name']), 'kind' => self::KINDS[$g['kind']] ?? $g['kind'],
                'count' => $g['count'], 'share' => $g['share'], 'memory' => round($g['rss'] / 1048576),
                'actions' => [(new ColumnAction(link: $query(['group' => $g['kind'] . ':' . $g['name'], 'all' => '1']), iconName: LucideIcons::Filter))
                    ->tooltip('Show only its processes')->toArray()]];
        }

        return TableSection::make('By app, right now', LucideIcons::Layers)
            ->columns([
                ShowColumn::make('app', 'App'),
                ShowColumn::make('kind', 'Kind'),
                ShowColumn::make('count', 'Processes', ShowFieldType::Number),
                ShowColumn::make('share', 'CPU (% of server)', ShowFieldType::Number),
                ShowColumn::make('memory', 'Memory (MB)', ShowFieldType::Number),
                ShowColumn::actions(),
            ])
            ->rows($rows);
    }

    /** CPU per app over the last hours, from the per-minute samples (busiest first). */
    public function history(int $hours): array
    {
        $since = now()->subHours($hours);
        if (config('panel.helper.mode') === 'fake' && ! DB::table('process_samples')->exists()) {
            return [
                ['kind' => 'php', 'name' => 'demo-shop', 'avg' => 21.4, 'peak' => 63.0, 'busy' => 95, 'rss' => 412 << 20],
                ['kind' => 'service', 'name' => 'mariadb', 'avg' => 9.8, 'peak' => 41.2, 'busy' => 12, 'rss' => 640 << 20],
                ['kind' => 'pm2', 'name' => 'demo-shop:3001', 'avg' => 4.1, 'peak' => 18.5, 'busy' => 0, 'rss' => 236 << 20],
                ['kind' => 'service', 'name' => 'nginx', 'avg' => 1.2, 'peak' => 6.3, 'busy' => 0, 'rss' => 48 << 20],
            ];
        }
        $minutes = max(1, DB::table('metrics')->where('taken_at', '>=', $since)->count());

        return DB::table('process_samples')->where('taken_at', '>=', $since)
            ->selectRaw('kind, name, SUM(share) AS total, MAX(share) AS peak, SUM(CASE WHEN share >= 25 THEN 1 ELSE 0 END) AS busy, MAX(rss) AS rss')
            ->groupBy('kind', 'name')->orderByDesc('total')->limit(15)->get()
            ->map(fn ($r) => ['kind' => $r->kind, 'name' => $r->name, 'avg' => round($r->total / $minutes, 1), 'peak' => round((float) $r->peak, 1),
                'busy' => (int) $r->busy, 'rss' => (int) $r->rss])
            ->all();
    }

    private function historyTable(array $history, int $hours, \Closure $query): TableSection
    {
        $names = [1 => 'last hour', 24 => 'last 24 hours', 168 => 'last 7 days'];
        $section = TableSection::make('Busiest apps, ' . $names[$hours], LucideIcons::History,
            'Nothing recorded yet. The panel samples the processes once a minute (panel:metrics); come back in a few minutes.')
            ->columns([
                ShowColumn::make('app', 'App'),
                ShowColumn::make('avg', 'Average CPU (% of server)', ShowFieldType::Number),
                ShowColumn::make('peak', 'Peak (1 min)', ShowFieldType::Number),
                ShowColumn::make('busy', 'Minutes above 25%', ShowFieldType::Number),
                ShowColumn::make('memory', 'Memory (MB, peak)', ShowFieldType::Number),
            ])
            ->rows(array_map(fn ($h, $i) => ['id' => $i, 'app' => self::label($h['kind'], $h['name']), 'avg' => $h['avg'], 'peak' => $h['peak'],
                'busy' => $h['busy'], 'memory' => round($h['rss'] / 1048576)], $history, array_keys($history)));
        foreach ($names as $h => $name) {
            if ($h !== $hours) {
                $section->action(ShowAction::link(ucfirst($name), $query(['hours' => $h === 24 ? null : $h]), LucideIcons::Clock));
            }
        }

        return $section;
    }

    private function processTable(array $top, bool $all, string $group, \Closure $query, bool $live): TableSection
    {
        $procs = $top['processes'];
        if ($group !== '') {
            [$kind, $name] = array_pad(explode(':', $group, 2), 2, '');
            $procs = array_values(array_filter($procs, fn ($p) => $p['kind'] === $kind && $p['group'] === $name));
        }
        $total = count($procs);
        $procs = $all ? $procs : array_slice($procs, 0, 40);
        $stateColors = ['Running' => BadgeColor::Green, 'Sleeping' => BadgeColor::Gray, 'Idle' => BadgeColor::Gray, 'Waiting for disk' => BadgeColor::Amber,
            'Zombie' => BadgeColor::Red, 'Paused' => BadgeColor::Blue, 'Traced' => BadgeColor::Blue];

        $rows = array_map(fn ($p) => [
            'id' => $p['pid'],
            'pid' => $p['pid'],
            'app' => self::label($p['kind'], $p['group']),
            'user' => $p['user'],
            'command' => mb_strimwidth($p['cmd'], 0, 110, '…'),
            'cpu' => $p['cpu'],
            'memory' => round($p['rss'] / 1048576, 1),
            'mem' => $p['mem'],
            'threads' => $p['threads'],
            'state' => self::STATES[$p['state']] ?? $p['state'],
            'nice' => $p['nice'],
            'time' => self::duration($p['time']),
            'started' => Carbon::createFromTimestamp($p['started_at'])->diffForHumans(null, true),
            'actions' => [
                (new ColumnAction(link: "/processes/{$p['pid']}", iconName: LucideIcons::Eye))->tooltip('Inspect')->toArray(),
                ...($p['kind'] === 'kernel' ? [] : [(new ColumnAction(link: route('admin.processes.signal-form', [$p['pid'], $p['start']]), iconName: LucideIcons::CircleStop,
                    tailwindClasses: TailwindClasses::TextDanger))->tooltip('Stop, kill or pause…')->toArray()]),
            ],
        ], $procs);

        $title = ($group !== '' ? 'Processes of ' . self::label(...array_pad(explode(':', $group, 2), 2, '')) : 'Processes') . ' (' . $total . ')';
        $section = TableSection::make($title, LucideIcons::ListTree, 'No processes.')
            ->columns([
                ShowColumn::make('pid', 'PID', ShowFieldType::Number),
                ShowColumn::make('app', 'App'),
                ShowColumn::make('user', 'User'),
                ShowColumn::make('cpu', 'CPU %', ShowFieldType::Number),
                ShowColumn::make('memory', 'Memory (MB)', ShowFieldType::Number),
                ShowColumn::make('mem', 'Mem %', ShowFieldType::Number),
                ShowColumn::badge('state', 'State', $stateColors),
                ShowColumn::make('time', 'CPU time'),
                ShowColumn::make('started', 'Running for'),
                ShowColumn::make('threads', 'Threads', ShowFieldType::Number),
                ShowColumn::make('nice', 'Nice', ShowFieldType::Number),
                ShowColumn::make('command', 'Command'),
                ShowColumn::actions(),
            ])
            ->rows($rows);
        if (! $all && $total > count($procs)) {
            $section->action(ShowAction::link("Show all {$total}", $query(['all' => '1']), LucideIcons::ChevronsDown));
        }
        if ($group !== '') {
            $section->action(ShowAction::link('Every app', $query(['group' => null, 'all' => null]), LucideIcons::Layers));
        }

        return $section;
    }

    // ---- one process --------------------------------------------------------------

    public function show(int $pid): ?DynamicShow
    {
        try {
            $d = $this->helper->call('proc-show', [(string) $pid], null, 30);
        } catch (HelperException $e) {
            if (str_contains($e->getMessage(), 'has ended')) {
                return DynamicShow::make("Process {$pid}", 'This process has ended.', LucideIcons::Activity)
                    ->actions([ShowAction::link('All processes', '/processes', LucideIcons::ArrowLeft)]);
            }

            return null;
        }
        $p = $d['process'];
        $start = $p['start'];
        $actions = [ShowAction::link('All processes', '/processes', LucideIcons::ArrowLeft)];
        if ($p['kind'] !== 'kernel') {
            $actions[] = ShowAction::link('Trace (5 s)', "/processes/{$pid}/trace?start={$start}", LucideIcons::Microscope);
        }
        if (! $d['protected']) {
            $actions[] = ShowAction::link('Stop, kill or pause…', route('admin.processes.signal-form', [$pid, $start]), LucideIcons::CircleStop, null, TailwindClasses::TextDanger);
            $actions[] = ShowAction::link('Priority…', route('admin.processes.nice-form', [$pid, $start]), LucideIcons::Turtle);
        }
        if ($p['kind'] === 'service' && isset(\App\Http\Controllers\Admin\ServerController::ACTIONS[$p['group']])) {
            $actions[] = ShowAction::link('Service', '/services', LucideIcons::Server);
        }

        $io = $d['io'];
        $show = DynamicShow::make("{$p['comm']} · PID {$pid}", self::label($p['kind'], $p['group']) . ' — refreshed every 5 seconds', LucideIcons::Activity)
            ->refreshInterval(5)
            ->actions($actions)
            ->section(KeyValueSection::make('Process', LucideIcons::Cpu)->addMany([
                ShowField::badge('CPU now', $p['cpu'] . '%', self::level($p['cpu'], 50, 90)),
                ShowField::text('Memory', self::bytes($p['rss']) . " ({$p['mem']}%)" . (($d['status']['VmSwap'] ?? '0 kB') !== '0 kB' ? ' · swap ' . $d['status']['VmSwap'] : '')),
                ShowField::text('State', (self::STATES[$p['state']] ?? $p['state']) . ($d['wchan'] ? " (waiting in {$d['wchan']})" : '')),
                ShowField::text('User', $p['user']),
                ShowField::text('CPU time', self::duration($d['user_time'] + $d['system_time']) . ' (app ' . self::duration($d['user_time']) . ', system ' . self::duration($d['system_time']) . ')'),
                ShowField::text('Started', Carbon::createFromTimestamp($p['started_at'])->format('Y-m-d H:i:s') . ' (' . Carbon::createFromTimestamp($p['started_at'])->diffForHumans() . ')'),
                ShowField::text('Threads', (string) $d['thread_count']),
                ShowField::text('Priority (nice)', $p['nice'] . ($p['nice'] > 0 ? ' (lowered)' : '')),
                ShowField::text('Disk I/O now', self::bytes($io['read_rate']) . '/s read · ' . self::bytes($io['write_rate']) . '/s written'),
                ShowField::text('Disk I/O total', self::bytes($io['read_total']) . ' read · ' . self::bytes($io['write_total']) . ' written'),
                ShowField::text('Open', "{$d['fds']['total']} handles: " . count($d['fds']['files']) . " files, {$d['fds']['sockets']} sockets, {$d['fds']['pipes']} pipes"),
                ShowField::text('Service (systemd)', $p['unit'] ?? '—'),
                ShowField::text('Program', $d['exe'] ?? '—'),
                ShowField::text('Working folder', $d['cwd'] ?? '—'),
                ShowField::text('Command line', $d['cmdline'] ?: "[{$p['comm']}]")->colSpan(2),
                ...($d['protected'] ? [ShowField::badge('Protected', 'Not stopped from the panel: ' . $d['protected'], BadgeColor::Gray)->colSpan(2)] : []),
            ]));

        if ($d['queries'] !== null || $d['queries_error']) {
            $show->section(TableSection::make('Queries running now', LucideIcons::Database, $d['queries_error'] ?? 'No query is running (every connection is idle).')
                ->columns([
                    ShowColumn::make('seconds', 'Seconds', ShowFieldType::Number),
                    ShowColumn::make('db', 'Database'),
                    ShowColumn::make('user', 'User'),
                    ShowColumn::make('state', 'State'),
                    ShowColumn::make('query', 'Query'),
                    ShowColumn::actions(),
                ])
                ->rows(array_map(fn ($q) => ['id' => $q['id'], 'seconds' => $q['seconds'], 'db' => $q['db'] ?: '—', 'user' => $q['user'],
                    'state' => trim($q['command'] . ' ' . $q['state']), 'query' => mb_strimwidth($q['query'] ?: '—', 0, 400, '…'),
                    'actions' => [(new ColumnAction(link: route('admin.processes.kill-query', $q['id']), emitName: ColumnAction::deleteButtonClickedEventName,
                        iconName: LucideIcons::OctagonX, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Stop this query')->toArray()]],
                    $d['queries'] ?? [])));
        }

        $show->section(TableSection::make('Threads (' . $d['thread_count'] . ')', LucideIcons::Layers)
            ->columns([ShowColumn::make('tid', 'Thread ID', ShowFieldType::Number), ShowColumn::make('name', 'Name'),
                ShowColumn::make('cpu', 'CPU %', ShowFieldType::Number), ShowColumn::make('time', 'CPU time'), ShowColumn::make('state', 'State')])
            ->rows(array_map(fn ($t) => ['id' => $t['tid'], 'tid' => $t['tid'], 'name' => $t['name'], 'cpu' => $t['cpu'], 'time' => self::duration($t['time']),
                'state' => self::STATES[$t['state']] ?? $t['state']], $d['threads'])));

        if ($d['children']) {
            $show->section(TableSection::make('Child processes (' . $d['child_count'] . ')', LucideIcons::ListTree)
                ->columns([ShowColumn::make('pid', 'PID', ShowFieldType::Number), ShowColumn::make('command', 'Command'),
                    ShowColumn::make('memory', 'Memory (MB)', ShowFieldType::Number), ShowColumn::make('time', 'CPU time'), ShowColumn::make('state', 'State'), ShowColumn::actions()])
                ->rows(array_map(fn ($c) => ['id' => $c['pid'], 'pid' => $c['pid'], 'command' => mb_strimwidth($c['cmd'] ?: $c['comm'], 0, 120, '…'),
                    'memory' => round($c['rss'] / 1048576, 1), 'time' => self::duration($c['time']), 'state' => self::STATES[$c['state']] ?? $c['state'],
                    'actions' => [(new ColumnAction(link: "/processes/{$c['pid']}", iconName: LucideIcons::Eye))->tooltip('Inspect')->toArray()]], $d['children'])));
        }

        $show->section(TableSection::make('Started by', LucideIcons::ArrowLeft, 'Started by the system.')
            ->columns([ShowColumn::make('pid', 'PID', ShowFieldType::Number), ShowColumn::make('user', 'User'), ShowColumn::make('command', 'Command'), ShowColumn::actions()])
            ->rows(array_map(fn ($a) => ['id' => $a['pid'], 'pid' => $a['pid'], 'user' => $a['user'], 'command' => mb_strimwidth($a['cmd'] ?: $a['comm'], 0, 140, '…'),
                'actions' => [(new ColumnAction(link: "/processes/{$a['pid']}", iconName: LucideIcons::Eye))->tooltip('Inspect')->toArray()]], $d['parents']))
            ->sortableColumns([]));

        $show->section(TableSection::make('Network connections (' . count($d['connections']) . ')', LucideIcons::Network, 'No network connections.')
            ->columns([ShowColumn::make('proto', 'Protocol'), ShowColumn::make('state', 'State'), ShowColumn::make('local', 'Local address'), ShowColumn::make('peer', 'Remote address')])
            ->rows(array_map(fn ($c, $i) => ['id' => $i] + $c, $d['connections'], array_keys($d['connections']))));

        $show->section(TableSection::make('Open files (' . count($d['fds']['files']) . ')', LucideIcons::FileText, 'No regular files open.')
            ->columns([ShowColumn::make('path', 'File')])
            ->rows(array_map(fn ($f, $i) => ['id' => $i, 'path' => $f], $d['fds']['files'], array_keys($d['fds']['files']))));

        return $show;
    }

    // ---- strace ---------------------------------------------------------------------

    public function trace(int $pid, string $start): DynamicShow
    {
        $back = ShowAction::link('Back to the process', "/processes/{$pid}", LucideIcons::ArrowLeft);
        if (! ctype_digit($start)) {
            return DynamicShow::make('Trace', 'Open the trace from the process page.', LucideIcons::Microscope)->actions([$back]);
        }
        try {
            $r = $this->helper->call('proc-trace', [(string) $pid, $start], null, 60);
        } catch (HelperException $e) {
            return DynamicShow::make("Trace of PID {$pid}", $e->getMessage(), LucideIcons::Microscope)->actions([$back]);
        }
        if (! $r['installed']) {
            return DynamicShow::make("Trace of PID {$pid}", 'Tracing uses strace, which is not installed on this server.', LucideIcons::Microscope)
                ->actions([$back, ShowAction::link('Install strace', route('admin.processes.install-strace'), LucideIcons::Download, FormMethods::Post, TailwindClasses::TextSuccess)])
                ->section(KeyValueSection::make('About strace', LucideIcons::Info)->add(ShowField::text('What it does',
                    'strace shows the system calls a process makes: the files it opens, the network it talks to, what it waits for. '
                    . 'Install adds the Ubuntu package "strace" (about 1 MB).')->colSpan(2)));
        }

        $show = DynamicShow::make("Trace of PID {$pid}", "What it did during {$r['seconds']} seconds: {$r['calls']} system calls"
            . (count($r['pids']) > 1 ? ' (with ' . (count($r['pids']) - 1) . ' child processes)' : '') . '. Reload the page to trace again.', LucideIcons::Microscope)
            ->actions([$back, ShowAction::link('Trace again', "/processes/{$pid}/trace?start={$start}&again=" . time(), LucideIcons::RefreshCw)]);

        $summary = $r['summary'];
        $total = array_sum(array_column($summary, 'seconds')) ?: 1;
        $show->section(TableSection::make('Where the time went', LucideIcons::Clock, 'It made no system calls: it is either computing (a loop in its own code) or fully idle. Check its CPU on the process page.')
            ->columns([ShowColumn::make('name', 'System call'), ShowColumn::make('calls', 'Calls', ShowFieldType::Number),
                ShowColumn::make('errors', 'Failed', ShowFieldType::Number), ShowColumn::make('seconds', 'Seconds', ShowFieldType::Number),
                ShowColumn::make('share', '% of time', ShowFieldType::Number), ShowColumn::make('means', 'Means')])
            ->rows(array_map(fn ($c) => ['id' => $c['name'], 'name' => $c['name'], 'calls' => $c['calls'], 'errors' => $c['errors'], 'seconds' => $c['seconds'],
                'share' => round(100 * $c['seconds'] / $total, 1), 'means' => self::syscall($c['name'])], $summary)));

        $show->section(TableSection::make('Files it touched', LucideIcons::FileText, 'No file paths in the trace.')
            ->columns([ShowColumn::make('path', 'File'), ShowColumn::make('count', 'Times', ShowFieldType::Number)])
            ->rows(array_map(fn ($f, $i) => ['id' => $i] + $f, $r['files'], array_keys($r['files']))));

        $show->section(TableSection::make('First lines of the trace' . ($r['truncated'] ? ' (stopped early: very busy)' : ''), LucideIcons::ScrollText, 'Nothing traced.')
            ->columns([ShowColumn::make('line', 'Line')])
            ->rows(array_map(fn ($l, $i) => ['id' => $i, 'line' => $l], $r['lines'], array_keys($r['lines'])))
            ->sortableColumns([]));

        return $show;
    }

    /** A plain meaning for the system calls that show up most. */
    public static function syscall(string $name): string
    {
        return match (true) {
            in_array($name, ['read', 'pread64', 'readv', 'recvfrom', 'recvmsg'], true) => 'reading (a file, a socket or a pipe)',
            in_array($name, ['write', 'pwrite64', 'writev', 'sendto', 'sendmsg'], true) => 'writing (a file, a socket or a pipe)',
            in_array($name, ['poll', 'ppoll', 'select', 'pselect6', 'epoll_wait', 'epoll_pwait', 'epoll_pwait2'], true) => 'waiting for network or input (idle)',
            in_array($name, ['futex'], true) => 'waiting for another thread (lock)',
            in_array($name, ['nanosleep', 'clock_nanosleep'], true) => 'sleeping on purpose',
            in_array($name, ['wait4', 'waitid'], true) => 'waiting for a child process',
            in_array($name, ['accept', 'accept4'], true) => 'waiting for a new connection',
            in_array($name, ['open', 'openat', 'close', 'stat', 'newfstatat', 'fstat', 'lstat', 'access', 'faccessat2', 'statx', 'getdents64'], true) => 'opening or checking files',
            in_array($name, ['connect', 'socket', 'bind', 'listen', 'shutdown'], true) => 'opening network connections',
            in_array($name, ['mmap', 'munmap', 'brk', 'mprotect', 'madvise', 'mremap'], true) => 'managing memory',
            in_array($name, ['fsync', 'fdatasync', 'sync_file_range'], true) => 'flushing to disk',
            in_array($name, ['flock', 'fcntl'], true) => 'locking a file',
            in_array($name, ['execve', 'clone', 'clone3', 'fork', 'vfork'], true) => 'starting programs or threads',
            default => '',
        };
    }

    // ---- forms ------------------------------------------------------------------------

    public function signalForm(int $pid, string $start, ?array $proc): DynamicForm
    {
        $what = $proc ? "{$proc['comm']} (PID {$pid}) — " . mb_strimwidth($proc['cmd'], 0, 90, '…') : "PID {$pid}";

        return DynamicForm::make(route('admin.processes.signal', [$pid, $start]), '/processes')
            ->method(FormMethods::Post)
            ->title('Stop, kill or pause a process')
            ->actionButton('Send')
            ->addMany([
                DynamicInput::select('signal', 'What to do with ' . $what)->staticOptions(array_map(fn ($k, $v) => new SelectInputValue($k, $v),
                    array_keys(self::SIGNALS), self::SIGNALS))->value('TERM')->required()->colSpan(2)
                    ->helper('A process run by a service (nginx, PHP-FPM, MariaDB) may be started again by it, or the service stays down: '
                        . 'restart services from Services & pm2 instead. Try Stop before Kill.'),
            ]);
    }

    public function niceForm(int $pid, string $start, ?array $proc): DynamicForm
    {
        return DynamicForm::make(route('admin.processes.nice', [$pid, $start]), '/processes')
            ->method(FormMethods::Post)
            ->title('CPU priority of ' . ($proc ? "{$proc['comm']} (PID {$pid})" : "PID {$pid}"))
            ->actionButton('Set priority')
            ->addMany([
                DynamicInput::select('nice', 'Priority')->staticOptions([
                    new SelectInputValue('0', 'Normal (0)'),
                    new SelectInputValue('5', 'A little lower (5)'),
                    new SelectInputValue('10', 'Lower (10): gives way to the sites'),
                    new SelectInputValue('19', 'Lowest (19): only spare CPU'),
                ])->value((string) max(0, (int) ($proc['nice'] ?? 0)))->required()->colSpan(2)
                    ->helper('A lower priority makes a heavy job (a backup, an import, a build) give the CPU to the sites first. '
                        . 'It lasts until the process ends.'),
            ]);
    }
}
