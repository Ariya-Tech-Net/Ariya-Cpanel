<?php

namespace App\Repositories;

use App\Services\HelperException;
use App\Services\ServerHelper;
use App\Services\Settings;
use App\Services\SshKeys;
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

/** Security: fail2ban and open ports, SSH keys and logins, MySQL databases. */
class ServerSecurityRepository
{
    public function __construct(private readonly ServerHelper $helper, private readonly Settings $settings)
    {
    }

    private function problem(DynamicShow $show, \Throwable $e): DynamicShow
    {
        return $show->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Error', $e->getMessage())]));
    }

    private static function duration(int $s): string
    {
        if ($s < 0) {
            return 'forever';
        }
        [$n, $unit] = $s >= 86400 ? [round($s / 86400, 1), 'day'] : ($s >= 3600 ? [round($s / 3600, 1), 'hour'] : [round($s / 60), 'minute']);

        return ($n == 1 ? 'a' : $n) . ' ' . $unit . ($n == 1 ? '' : 's');
    }

    // ---- firewall -----------------------------------------------------------------------

    public function firewallPage(): DynamicShow
    {
        $show = DynamicShow::make('Firewall', 'fail2ban bans IPs that keep failing to sign in. Below: every port open to the internet.', LucideIcons::ShieldCheck);
        try {
            $f = $this->helper->call('f2b', ['status'], null, 90);
            $ports = $this->helper->call('ports')['ports'];
        } catch (HelperException $e) {
            return $this->problem($show, $e);
        }
        if (! $f['installed']) {
            $show->section(KeyValueSection::make('fail2ban', LucideIcons::ShieldAlert)->addMany([
                ShowField::badge('Status', 'Not installed', BadgeColor::Red),
                ShowField::text('Install it', 'On the server: sudo apt install fail2ban — it protects SSH out of the box. Then reload this page.'),
            ]));
        } else {
            $ssh = collect($f['jails'])->firstWhere('name', 'sshd');
            $show->actions(array_values(array_filter([
                ShowAction::link('Ban an IP', '/firewall/ban', LucideIcons::Ban, null, TailwindClasses::TextDanger),
                $ssh && ! $f['hardened'] ? ShowAction::link('Harden SSH jail', route('admin.firewall.harden'), LucideIcons::ShieldCheck, FormMethods::Post, TailwindClasses::TextSuccess) : null,
                $f['hardened'] ? ShowAction::link('Undo SSH hardening', route('admin.firewall.harden') . '?off=1', LucideIcons::Undo2, FormMethods::Post, TailwindClasses::TextWarning) : null,
            ])));
            $show->section(KeyValueSection::make('fail2ban', LucideIcons::ShieldCheck)->addMany(array_values(array_filter([
                ShowField::badge('SSH protection', ! $ssh ? 'No sshd jail' : ($f['hardened'] ? 'Hardened' : 'Default'), ! $ssh ? BadgeColor::Red : ($f['hardened'] ? BadgeColor::Green : BadgeColor::Amber)),
                $ssh ? ShowField::text('SSH rule', "{$ssh['maxretry']} failures in a row → banned for " . self::duration($ssh['bantime'] ?? 600)
                    . ($f['hardened'] ? ', longer each time it comes back (up to 4 weeks).' : '. "Harden SSH jail" makes it a day, growing for repeat offenders.')) : null,
                $ssh ? ShowField::text('Failed SSH logins since fail2ban started', number_format($ssh['failed_total']) . ' attempts · ' . number_format($ssh['banned_total']) . ' bans') : null,
            ]))));
            $show->section(TableSection::make('Jails', LucideIcons::ShieldCheck)->columns([
                ShowColumn::make('name', 'Jail'), ShowColumn::make('rule', 'Rule'), ShowColumn::make('failed', 'Failing now'), ShowColumn::make('banned', 'Banned now'), ShowColumn::make('total', 'Bans so far'),
            ])->rows(array_map(fn ($j) => ['id' => $j['name'], 'name' => $j['name'], 'rule' => isset($j['maxretry']) ? "{$j['maxretry']} tries → " . self::duration($j['bantime']) : '—',
                'failed' => $j['failed_now'], 'banned' => $j['banned_now'], 'total' => number_format($j['banned_total'])], $f['jails']))->sortableColumns([]));
            $banned = collect($f['jails'])->flatMap(fn ($j) => array_map(fn ($ip) => ['jail' => $j['name'], 'ip' => $ip], $j['banned']))->values();
            $show->section(TableSection::make('Banned IPs', LucideIcons::Ban, 'Nobody is banned right now.')->columns([
                ShowColumn::make('ip', 'IP'), ShowColumn::make('jail', 'Jail'), ShowColumn::actions(),
            ])->rows($banned->take(300)->map(fn ($b) => ['id' => $b['jail'] . $b['ip'], 'ip' => $b['ip'], 'jail' => $b['jail'], 'actions' => [
                ColumnAction::linkAction(route('admin.firewall.unban') . '?jail=' . urlencode($b['jail']) . '&ip=' . urlencode($b['ip']), LucideIcons::LockOpen, null, TailwindClasses::TextSuccess, null, FormMethods::Post),
            ]])->all())->sortableColumns([]));
        }

        return $show->section(TableSection::make('Open ports', LucideIcons::Network, 'Nothing listens.')->columns([
            ShowColumn::make('port', 'Port'), ShowColumn::make('proto', 'Protocol'), ShowColumn::make('process', 'Program'),
            ShowColumn::badge('reach', 'Reachable from', ['Internet' => BadgeColor::Amber, 'This server only' => BadgeColor::Gray]),
        ])->rows(array_map(fn ($p) => ['id' => $p['proto'] . $p['port'], 'port' => $p['port'], 'proto' => strtoupper($p['proto']),
            'process' => implode(', ', $p['process']) ?: '—', 'reach' => $p['public'] ? 'Internet' : 'This server only'], $ports))->sortableColumns([]));
    }

    public function banForm(): DynamicForm
    {
        $jails = [];
        try {
            $jails = array_column($this->helper->call('f2b', ['status'], null, 90)['jails'], 'name');
        } catch (HelperException) {
        }

        return DynamicForm::make(route('admin.firewall.ban'), '/firewall')->title('Ban an IP')->actionButton('Ban')->addMany([
            DynamicInput::text('ip', 'IP address or network')->required()->helper('e.g. 203.0.113.7 or 203.0.113.0/24'),
            DynamicInput::select('jail', 'Jail')->staticOptions(array_map(fn ($j) => new SelectInputValue($j, $j), $jails))->value(in_array('sshd', $jails, true) ? 'sshd' : ($jails[0] ?? null))->required()
                ->helper('The ban lasts as long as the jail\'s ban time.'),
        ]);
    }

    // ---- SSH ----------------------------------------------------------------------------

    public function sshPage(): DynamicShow
    {
        $keys = app(SshKeys::class);
        $alert = $this->settings->get('ssh_alert', 'new');
        $show = DynamicShow::make('SSH access', 'Keys that may sign in as ' . $keys->user() . ' (' . $keys->path() . '), and who signed in.', LucideIcons::KeyRound)
            ->actions([
                ShowAction::link('Add key', '/ssh/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess),
                ShowAction::link('Login alerts: ' . ['new' => 'new IPs', 'all' => 'every login', 'off' => 'off'][$alert], route('admin.ssh.alerts') . '?mode=' . ['new' => 'all', 'all' => 'off', 'off' => 'new'][$alert], LucideIcons::BellRing, FormMethods::Post),
            ]);
        try {
            $list = $keys->keys();
        } catch (\Throwable $e) {
            return $this->problem($show, $e);
        }
        $show->section(TableSection::make('Allowed keys', LucideIcons::KeyRound, 'No keys: only passwords can sign in as this user.')->columns([
            ShowColumn::make('comment', 'Name'), ShowColumn::make('type', 'Type'), ShowColumn::make('fingerprint', 'Fingerprint'), ShowColumn::make('options', 'Limits'), ShowColumn::actions(),
        ])->rows(array_map(fn ($k) => ['id' => $k['fingerprint'], 'comment' => $k['comment'] ?: '(no name)', 'type' => $k['type'], 'fingerprint' => $k['fingerprint'],
            'options' => $k['options'] ? mb_strimwidth($k['options'], 0, 60, '…') : '—',
            'actions' => count($list) > 1 ? [(new ColumnAction(route('admin.ssh.destroy') . '?fingerprint=' . urlencode($k['fingerprint']), ColumnAction::deleteButtonClickedEventName, LucideIcons::Trash2, null, TailwindClasses::TextDanger))->tooltip('Remove key')->toArray()] : []],
            $list))->sortableColumns([]));
        try {
            $logins = array_reverse($this->helper->call('ssh-logins', [(string) now()->subDays(7)->timestamp], null, 90)['logins']);
        } catch (HelperException $e) {
            return $show->section(KeyValueSection::make('Recent sign-ins', LucideIcons::LogIn)->addMany([ShowField::text('Could not read them', $e->getMessage())]));
        }

        return $show->section(TableSection::make('Sign-ins, last 7 days', LucideIcons::LogIn, 'No SSH sign-ins in the last 7 days.')->columns([
            ShowColumn::make('when', 'When'), ShowColumn::make('user', 'User'), ShowColumn::make('ip', 'From'), ShowColumn::make('method', 'With'),
        ])->rows(array_map(fn ($l, $i) => ['id' => $i, 'when' => Carbon::createFromTimestamp($l['at'])->format('D j M H:i') . ' (' . Carbon::createFromTimestamp($l['at'])->diffForHumans() . ')',
            'user' => $l['user'], 'ip' => $l['ip'], 'method' => $l['method'] === 'publickey' ? 'key' : $l['method']], array_slice($logins, 0, 100), array_keys(array_slice($logins, 0, 100))))->sortableColumns([]));
    }

    public function sshForm(): DynamicForm
    {
        return DynamicForm::make(route('admin.ssh.store'), '/ssh')->title('Add SSH key')->actionButton('Allow this key')->addMany([
            DynamicInput::textarea('key', 'Public key')->required()->colSpan(2)
                ->helper('One line from a .pub file, e.g. the output of: cat ~/.ssh/id_ed25519.pub — never the private key.'),
        ]);
    }

    // ---- databases ----------------------------------------------------------------------

    public function databasesPage(): DynamicShow
    {
        $show = DynamicShow::make('Databases', 'MySQL databases on this server, their size and users, and which project uses each.', LucideIcons::Database);
        try {
            $r = $this->helper->call('db-list', [], null, 180);
            $targets = app(\App\Services\Backups::class)->targets();
        } catch (HelperException $e) {
            return $this->problem($show, $e);
        }
        $limited = $r['limited'] ?? null;
        $show->actions(array_values(array_filter([
            ! $limited ? ShowAction::link('Create database', '/databases/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess) : null,
            ShowAction::link('phpMyAdmin', '/phpmyadmin', LucideIcons::ExternalLink),
        ])));
        $owner = [];
        foreach ($targets as $t) {
            foreach ($t['databases'] as $db) {
                $owner[$db][] = $t['name'];
            }
        }
        if ($limited) {
            $show->section(KeyValueSection::make('Limited view', LucideIcons::Info)->addMany([
                ShowField::text('Why', 'The panel cannot sign in to MySQL as an administrator, so sizes come from the data folder and users are not shown. Creating databases needs that login.'),
                ShowField::text('MySQL said', mb_strimwidth($limited, 0, 300, '…')),
                ShowField::text('Fix', 'Give the server a working admin login in /root/.my.cnf ([client] user=root password=…), then reload this page.'),
            ]));
        }
        $dbs = collect($r['databases'])->sortBy([['system', 'asc'], ['bytes', 'desc']])->values();

        return $show->section(TableSection::make($dbs->where('system', false)->count() . ' databases', LucideIcons::Database, 'No databases.')->columns([
            ShowColumn::make('name', 'Database'), ShowColumn::make('project', 'Project'), ShowColumn::make('size', 'Size'), ShowColumn::make('tables', 'Tables'), ShowColumn::make('users', 'Users'),
            ShowColumn::badge('kind', 'Kind', ['App' => BadgeColor::Blue, 'System' => BadgeColor::Gray, 'Unused?' => BadgeColor::Amber]),
            ShowColumn::actions(),
        ])->rows($dbs->map(fn ($d) => ['id' => $d['name'], 'name' => $d['name'], 'project' => implode(', ', $owner[$d['name']] ?? []) ?: '—',
            'size' => Number::fileSize($d['bytes'], 1), 'tables' => $d['tables'], 'users' => implode(', ', $d['users']) ?: '—',
            'kind' => $d['system'] ? 'System' : (isset($owner[$d['name']]) ? 'App' : 'Unused?'),
            'actions' => $limited || in_array($d['name'], ['information_schema', 'performance_schema'], true) ? [] : [
                (new ColumnAction(\App\Http\Controllers\Admin\ServerSecurityController::downloadUrl($d['name']), iconName: LucideIcons::Download))
                    ->tooltip('Download (.sql.gz)')->toArray(),
            ]])->all())->sortableColumns([]));
    }

    public function databaseForm(): DynamicForm
    {
        return DynamicForm::make(route('admin.databases.store'), '/databases')->title('Create database')->actionButton('Create')->addMany([
            DynamicInput::text('database', 'Database name')->required()->helper('Letters, digits and _ (e.g. shop_prod).'),
            DynamicInput::text('user', 'User name')->required()->helper('It gets every right on this database only.'),
            DynamicInput::text('password', 'Password')->value(\Illuminate\Support\Str::password(24, symbols: false))->required()
                ->helper('At least 12 characters. Copy it into the project\'s .env (DB_PASSWORD) — it is not shown again.')->colSpan(2),
        ]);
    }
}
