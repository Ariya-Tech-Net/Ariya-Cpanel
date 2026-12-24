<?php

namespace App\Repositories;

use App\Models\Site;
use App\Services\DeployScripts;
use App\Services\Htpasswd;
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

/** Password files for nginx basic auth, which sites use them, and FTP accounts. */
class AccessRepository
{
    public function __construct(private readonly ServerHelper $helper, private readonly Htpasswd $htpasswd)
    {
    }

    private function problem(DynamicShow $show, \Throwable $e): DynamicShow
    {
        return $show->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Error', $e->getMessage())]));
    }

    private static function delete(string $url, string $tip): array
    {
        return (new ColumnAction($url, ColumnAction::deleteButtonClickedEventName, LucideIcons::Trash2, null, TailwindClasses::TextDanger))->tooltip($tip)->toArray();
    }

    /** Domains of the panel's sites that use each file, by path. */
    private function sitesByFile(): array
    {
        return Site::query()->whereNotNull('auth_file')->orderBy('domain')->get(['id', 'domain', 'auth_file'])->groupBy('auth_file')->all();
    }

    // ---- password files -------------------------------------------------------------------

    public function passwordsPage(): DynamicShow
    {
        $show = DynamicShow::make('Password protection', 'Files of user names and passwords. A site that uses one asks for a login before it shows anything.', LucideIcons::LockKeyhole)
            ->actions([ShowAction::link('New password file', '/passwords/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess)]);
        try {
            $files = $this->htpasswd->files();
        } catch (\Throwable $e) {
            return $this->problem($show, $e);
        }
        $sites = $this->sitesByFile();

        return $show->section(TableSection::make('Password files', LucideIcons::LockKeyhole, 'No password files yet. Click New password file.')->columns([
            ShowColumn::make('name', 'Name'), ShowColumn::make('users', 'Users'), ShowColumn::make('sites', 'Used by'), ShowColumn::make('path', 'File'), ShowColumn::actions(),
        ])->rows(array_map(function ($f) use ($sites) {
            $used = collect($sites[$f['path']] ?? [])->pluck('domain')->all();
            $other = array_values(array_filter($f['used_by'], fn ($c) => ! collect($used)->contains(fn ($d) => str_contains($c, $d))));

            return ['id' => $f['name'], 'name' => $f['name'], 'path' => $f['path'],
                'users' => $f['users'] ? implode(', ', array_slice($f['users'], 0, 4)) . (count($f['users']) > 4 ? ' +' . (count($f['users']) - 4) : '') : 'nobody yet',
                'sites' => implode(', ', [...$used, ...$other]) ?: '—',
                'actions' => [
                    ColumnAction::linkAction("/passwords/{$f['name']}", LucideIcons::Eye, 'Open'),
                    ...($f['used_by'] ? [] : [self::delete(route('admin.passwords.destroy', $f['name']), 'Delete file')]),
                ]];
        }, $files))->sortableColumns([]));
    }

    public function passwordFileForm(): DynamicForm
    {
        return DynamicForm::make(route('admin.passwords.store'), '/passwords')->title('New password file')->actionButton('Create')->addMany([
            DynamicInput::text('name', 'Name')->required()->helper('e.g. team or clients — the file becomes /etc/nginx/.htpasswd-<name>. Lowercase letters, digits, - and _.'),
            DynamicInput::text('user', 'First user')->required(),
            DynamicInput::password('password', 'Password')->required()->helper('At least 8 characters.'),
        ]);
    }

    public function passwordFilePage(string $name): ?DynamicShow
    {
        $file = $this->htpasswd->find($name);
        if (! $file) {
            return null;
        }
        $sites = collect($this->sitesByFile()[$file['path']] ?? []);
        $panelFiles = $sites->map(fn ($s) => $s->domain)->all();
        $other = array_values(array_filter($file['used_by'], fn ($c) => ! collect($panelFiles)->contains(fn ($d) => str_contains($c, $d))));
        $show = DynamicShow::make($name, $file['path'], LucideIcons::LockKeyhole)->actions(array_values(array_filter([
            ShowAction::link('Add user', "/passwords/{$name}/users/create", LucideIcons::UserPlus, null, TailwindClasses::TextSuccess),
            $file['used_by'] ? null : ShowAction::link('Delete file', route('admin.passwords.destroy', $name), LucideIcons::Trash2, FormMethods::Delete, TailwindClasses::TextDanger),
            ShowAction::link('All files', '/passwords', LucideIcons::ArrowLeft),
        ])));
        $show->section(TableSection::make('Users', LucideIcons::Users, 'Nobody can sign in yet: add a user.')->columns([
            ShowColumn::make('user', 'User name'), ShowColumn::actions(),
        ])->rows(array_map(fn ($u) => ['id' => $u, 'user' => $u, 'actions' => [
            ColumnAction::linkAction("/passwords/{$name}/users/create?user=" . urlencode($u), LucideIcons::KeyRound, 'Change password'),
            self::delete(route('admin.passwords.users.destroy', $name) . '?user=' . urlencode($u), 'Remove user'),
        ]], $file['users']))->sortableColumns([]));

        return $show->section(TableSection::make('Sites that use it', LucideIcons::Globe, 'No site uses this file. Open a site → Password protection to turn it on.')->columns([
            ShowColumn::make('site', 'Site'), ShowColumn::actions(),
        ])->rows([
            ...$sites->map(fn ($s) => ['id' => 's' . $s->id, 'site' => $s->domain, 'actions' => [
                ColumnAction::linkAction("/sites/{$s->id}/show", LucideIcons::Eye, 'Open site'),
                self::delete(route('admin.sites.auth', $s), 'Take the password off this site'),
            ]])->all(),
            ...array_map(fn ($c) => ['id' => 'c' . $c, 'site' => "{$c} (nginx file not managed by the panel)", 'actions' => []], $other),
        ])->sortableColumns([]));
    }

    public function passwordUserForm(string $name, ?string $user): ?DynamicForm
    {
        if (! $this->htpasswd->find($name)) {
            return null;
        }

        return DynamicForm::make(route('admin.passwords.users.store', $name), "/passwords/{$name}")
            ->title($user ? "New password for {$user}" : "Add user to {$name}")->actionButton('Save')->addMany([
                DynamicInput::text('user', 'User name')->value($user)->required()->helper($user ? 'Saving gives this user the new password below.' : 'Letters, digits, . _ @ -'),
                DynamicInput::password('password', 'Password')->required()->helper('At least 8 characters.'),
            ]);
    }

    // ---- a site's protection ----------------------------------------------------------------

    public function siteAuthForm(Site $site): DynamicForm
    {
        try {
            $files = $this->htpasswd->files();
        } catch (\Throwable) {
            $files = [];
        }
        $options = [new SelectInputValue('', 'None — the site is open to everyone'),
            ...array_map(fn ($f) => new SelectInputValue($f['name'], "{$f['name']} (" . count($f['users']) . ' ' . (count($f['users']) === 1 ? 'user' : 'users') . ')'), $files)];

        return DynamicForm::make(route('admin.sites.auth', $site), "/sites/{$site->id}/show")->title("Password protection · {$site->domain}")->actionButton('Save')->addMany([
            DynamicInput::select('file', 'Password file')->staticOptions($options)->value(Htpasswd::nameOf($site->auth_file) ?? '')->optional()->colSpan(2)
                ->helper('Visitors must sign in with a user from this file. Certificate renewals keep working. Manage files and users in Security → Password protection.'),
        ]);
    }

    // ---- FTP ------------------------------------------------------------------------------

    public function ftpStatus(): array
    {
        return $this->helper->call('ftp', ['status']);
    }

    public function ftpPage(): DynamicShow
    {
        $show = DynamicShow::make('FTP accounts', 'Each account signs in to one folder only and works on its files as the folder\'s owner.', LucideIcons::FolderUp);
        try {
            $s = $this->ftpStatus();
        } catch (\Throwable $e) {
            return $this->problem($show, $e);
        }
        $installing = cache('panel.ftp.installing');
        if (! $s['installed'] || ! $s['puredb']) {
            $show->actions($installing ? [] : [ShowAction::link($s['installed'] ? 'Turn on FTP accounts' : 'Install FTP server', route('admin.ftp.setup'), LucideIcons::Power, FormMethods::Post, TailwindClasses::TextSuccess)]);

            return $show->section(KeyValueSection::make('FTP server', LucideIcons::Server)->addMany([
                ShowField::badge('Status', $installing ? 'Installing… refresh in a minute' : ($s['installed'] ? 'Pure-FTPd installed, panel accounts off' : 'Not installed'), $installing ? BadgeColor::Blue : BadgeColor::Gray),
                ShowField::text('What the button does', $s['installed']
                    ? 'Adds the panel\'s own FTP accounts to Pure-FTPd' . ($s['mysql'] ? ' next to the accounts it already has (CyberPanel\'s keep working)' : '') . ', turns off FTP logins for system users, and restarts it (open FTP sessions drop).'
                    : 'Installs Pure-FTPd with: one folder per account, no anonymous or system-user logins, FTPS (TLS) available, passive ports 40110–40210, and a fail2ban jail for failed logins.')->colSpan(2),
            ]));
        }
        $show->actions([ShowAction::link('Add FTP account', '/ftp/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess)]);
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        $show->section(KeyValueSection::make('Connect', LucideIcons::Server)->addMany([
            ShowField::badge('Server', $s['active'] ? 'Running' : 'Stopped', $s['active'] ? BadgeColor::Green : BadgeColor::Red),
            ShowField::text('Host', (config('panel.helper.mode') === 'fake' ? 'ftp.demo-company.com' : (app(\App\Services\Settings::class)->get('server_ip') ?: $host)) . ', port 21'),
            ShowField::text('Encryption', in_array($s['tls'], ['1', '2', '3'], true) ? 'Use "FTP over TLS (explicit)" (FileZilla: Require explicit FTP over TLS). The certificate is self-signed: accept it once.' . ($s['tls'] === '1' ? ' Plain FTP also works, but sends the password unencrypted.' : '') : 'Off — plain FTP only'),
            ShowField::text('Passive ports', ($s['passive'] ?: 'default') . ' — open them, with 21, in any firewall in front of this server.'),
            ShowField::text('Failed logins', $s['jail'] ? 'Blocked by fail2ban (5 tries, 1 day)' : 'Not watched by fail2ban'),
        ]));

        return $show->section(TableSection::make('Accounts', LucideIcons::Users, 'No FTP accounts yet. Click Add FTP account.')->columns([
            ShowColumn::make('user', 'User'), ShowColumn::make('dir', 'Folder'), ShowColumn::make('owner', 'Acts as'), ShowColumn::actions(),
        ])->rows(array_map(fn ($u) => ['id' => $u['user'], 'user' => $u['user'], 'dir' => $u['dir'], 'owner' => self::owner($u['uid']),
            'actions' => [
                ColumnAction::linkAction('/ftp/' . urlencode($u['user']) . '/edit', LucideIcons::Pen, 'Change password or folder'),
                self::delete(route('admin.ftp.destroy') . '?user=' . urlencode($u['user']), 'Delete account'),
            ]], $s['users']))->sortableColumns([]));
    }

    private static function owner(int $uid): string
    {
        $pw = function_exists('posix_getpwuid') ? @posix_getpwuid($uid) : false;

        return config('panel.helper.mode') === 'fake' ? 'deploy' : ($pw['name'] ?? "uid {$uid}");
    }

    /** Folders worth offering: projects, their sub-folders, and the panel's site folders. */
    public function ftpFolders(): array
    {
        if (config('panel.helper.mode') === 'fake') {
            return ['/var/www/sites/demo-company.com/public_html', '/var/www/sites/demo-crm', '/var/www/sites/demo-crm/api', '/var/www/sites/demo-crm/nuxt', '/var/www/hosted/demo-shop'];
        }
        $dirs = [];
        foreach (app(DeployScripts::class)->projectRoots() as $root) {
            foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $d) {
                if (in_array(basename($d), ['html', 'letsencrypt', 'phpmyadmin', 'roundcube', 'cgi-bin', 'backups'], true) || in_array($d, app(DeployScripts::class)->projectRoots(), true)) {
                    continue;
                }
                $dirs[] = $d;
                foreach (glob($d . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
                    if (! in_array(basename($sub), ['vendor', 'node_modules', 'storage', 'bootstrap', 'logs', '.output', '.nuxt'], true)) {
                        $dirs[] = $sub;
                    }
                }
            }
        }
        $dirs = array_values(array_unique(array_filter($dirs, fn ($d) => @fileowner($d) >= 1000)));
        sort($dirs);

        return $dirs;
    }

    public function ftpForm(?array $user = null): DynamicForm
    {
        $folders = $this->ftpFolders();
        if ($user && ! in_array($user['dir'], $folders, true)) {
            array_unshift($folders, $user['dir']);
        }

        return DynamicForm::make($user ? route('admin.ftp.update') : route('admin.ftp.store'), '/ftp')->method($user ? FormMethods::Put : FormMethods::Post)
            ->title($user ? "FTP account {$user['user']}" : 'Add FTP account')->actionButton('Save')->addMany([
                $user ? DynamicInput::hidden('user')->value($user['user']) : DynamicInput::text('user', 'User name')->required()->helper('3–32 lowercase letters, digits, . _ - (e.g. shop-designer). This is the FTP login.'),
                DynamicInput::select('dir', 'Folder')->staticOptions(array_map(fn ($d) => new SelectInputValue($d, $d), $folders))->value($user['dir'] ?? null)->required()->colSpan(2)
                    ->helper('The account sees only this folder and what is inside it, and acts as its owner.'),
                DynamicInput::password('password', $user ? 'New password' : 'Password')->{$user ? 'optional' : 'required'}()->helper($user ? 'Leave empty to keep the current password.' : 'At least 10 characters.'),
            ]);
    }

    public function ftpUser(string $name): ?array
    {
        return collect($this->ftpStatus()['users'] ?? [])->firstWhere('user', $name);
    }
}
