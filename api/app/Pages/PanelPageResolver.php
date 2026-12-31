<?php

namespace App\Pages;

use App\Models\Admin;
use App\Models\Mail\Forwarder;
use App\Models\Mail\MailDomain;
use App\Models\Mail\Mailbox;
use App\Models\Project;
use App\Models\Site;
use App\Repositories\DnsRepository;
use App\Repositories\MailRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\ServerRepository;
use App\Repositories\SiteRepository;
use App\Schemas\Admin\ActivityTable;
use App\Schemas\Admin\AdminTable;
use App\Schemas\Certificates\CertificateForm;
use App\Schemas\Dns\RecordTable;
use App\Schemas\Dns\ZoneTable;
use App\Schemas\Mail\ForwarderTable;
use App\Schemas\Mail\MailboxTable;
use App\Schemas\Mail\MailDomainForm;
use App\Schemas\Sites\SiteTable;
use App\Services\Cloudflare;
use App\Services\HelperException;
use AriyaTech\DynamicUI\Contracts\PageResolver;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\Models\Page\DynamicPage;
use AriyaTech\DynamicUI\Schemas\ResourceTable;
use AriyaTech\DynamicUI\Support\ConfigPageResolver;
use Illuminate\Http\Request;

/**
 * "What is this URL?" for every panel screen except the home tiles and login
 * (NUXT_INTEGRATION.md §10). Adding a screen is a line here — no frontend change.
 *
 * Patterns match in order, first hit wins; `{x}` is one path segment. Concrete
 * paths sit above placeholder ones so `sites/create` never reaches `sites/{id}`.
 */
class PanelPageResolver implements PageResolver
{
    public const LAYOUT = 'panel';

    private function patterns(): array
    {
        return [
            // ---- Domains ----------------------------------------------------
            'projects' => fn () => $this->page(DynamicPage::show(app(ProjectRepository::class)->indexPage())),
            'projects/create' => fn () => $this->page(DynamicPage::form(app(ProjectRepository::class)->form())),
            'projects/{id}/edit' => fn ($id) => ($p = Project::find($id)) ? $this->page(DynamicPage::form(app(ProjectRepository::class)->form($p))) : null,
            'projects/{id}/show' => fn ($id) => ($p = Project::find($id)) ? $this->page(DynamicPage::show(app(ProjectRepository::class)->show($p))) : null,
            'sites' => fn () => $this->table(new SiteTable, 'Sites', LucideIcons::Globe, 'Websites hosted by this panel'),
            'sites/create' => fn () => $this->page(DynamicPage::form(app(SiteRepository::class)->form())),
            'sites/{id}/edit' => fn ($id) => ($s = Site::find($id)) ? $this->page(DynamicPage::form(app(SiteRepository::class)->form($s))) : null,
            'sites/{id}/show' => fn ($id) => ($s = Site::find($id)) ? $this->page(DynamicPage::show(app(SiteRepository::class)->show($s))) : null,
            'server-sites' => fn () => $this->page(DynamicPage::show(app(ServerRepository::class)->serverSitesPage())),

            // ---- SSL --------------------------------------------------------
            'certificates' => fn (Request $r) => $this->page(DynamicPage::show(app(\App\Repositories\CertificateRepository::class)->page($r->boolean('fresh')))),
            'certificates/create' => fn () => $this->page(DynamicPage::form((new CertificateForm)->build())),
            'certificates/cloudflare' => fn (Request $r) => $this->page(DynamicPage::form(app(\App\Repositories\CertificateRepository::class)->cloudflareForm($r->query('name') ?: null))),
            'certificates/upload' => fn (Request $r) => $this->page(DynamicPage::form(app(\App\Repositories\CertificateRepository::class)->uploadForm($r->query('name') ?: null))),
            'certificates/{name}' => fn ($name) => ($p = app(\App\Repositories\CertificateRepository::class)->show($name)) ? $this->page(DynamicPage::show($p)) : null,

            // ---- DNS (Cloudflare) -------------------------------------------
            'dns' => fn () => $this->cloudflare(fn () => $this->table(new ZoneTable, 'DNS zones', LucideIcons::Network, 'Domains on your Cloudflare account')),
            'dns/{zone}/create' => fn ($zone) => $this->cloudflare(fn () => ($z = app(Cloudflare::class)->zone($zone))
                ? $this->page(DynamicPage::form(app(DnsRepository::class)->form($z))) : null),
            'dns/{zone}/{record}/edit' => fn ($zone, $record) => $this->cloudflare(function () use ($zone, $record) {
                $z = app(Cloudflare::class)->zone($zone);

                return $z ? $this->page(DynamicPage::form(app(DnsRepository::class)->form($z, app(Cloudflare::class)->record($zone, $record)))) : null;
            }),
            'dns/{zone}' => fn ($zone) => $this->cloudflare(fn () => ($z = app(Cloudflare::class)->zone($zone))
                ? $this->table(new RecordTable($zone), 'DNS — ' . $z['name'], LucideIcons::Network, 'Records served by Cloudflare') : null),

            // ---- Email -------------------------------------------------------
            'mail/domains' => fn () => $this->page(DynamicPage::show(app(MailRepository::class)->domainsPage())),
            'mail/domains/create' => fn () => $this->page(DynamicPage::form((new MailDomainForm)->build())),
            'mail/domains/{id}/show' => fn ($id) => ($d = MailDomain::find($id)) ? $this->page(DynamicPage::show(app(MailRepository::class)->showDomain($d))) : null,
            'mail/accounts' => fn () => $this->table(new MailboxTable, 'Email accounts', LucideIcons::Inbox),
            'mail/accounts/create' => fn (Request $r) => $this->page(DynamicPage::form(app(MailRepository::class)->mailboxForm(null, $r->integer('domain') ?: null))),
            'mail/accounts/{id}/edit' => fn ($id) => ($m = Mailbox::find($id)) ? $this->page(DynamicPage::form(app(MailRepository::class)->mailboxForm($m))) : null,
            'mail/forwarders' => fn () => $this->table(new ForwarderTable, 'Forwarders', LucideIcons::Forward),
            'mail/forwarders/create' => fn (Request $r) => $this->page(DynamicPage::form(app(MailRepository::class)->forwarderForm(null, $r->integer('domain') ?: null))),
            'mail/forwarders/{id}/edit' => fn ($id) => ($f = Forwarder::find($id)) ? $this->page(DynamicPage::form(app(MailRepository::class)->forwarderForm($f))) : null,
            'mail/queue' => fn () => $this->page(DynamicPage::show(app(ServerRepository::class)->queuePage())),

            // ---- Server ------------------------------------------------------
            'services' => fn () => $this->page(DynamicPage::show(app(ServerRepository::class)->servicesPage())),
            'deploy-scripts/{id}' => fn ($id) => preg_match('/^[a-f0-9]{12}$/', $id)
                ? $this->page(DynamicPage::show(app(ServerRepository::class)->deployScriptPage($id))) : null,
            'services/pm2/{id}/logs' => fn ($id) => ctype_digit($id) && ($p = app(ServerRepository::class)->pm2LogsPage((int) $id))
                ? $this->page(DynamicPage::show($p)) : null,
            'processes' => fn (Request $r) => $this->page(DynamicPage::show(app(\App\Repositories\ProcessRepository::class)->page($r))),
            'processes/{pid}/trace' => fn ($pid, Request $r) => ctype_digit($pid)
                ? $this->page(DynamicPage::show(app(\App\Repositories\ProcessRepository::class)->trace((int) $pid, (string) $r->query('start')))) : null,
            'processes/{pid}' => fn ($pid) => ctype_digit($pid) && ($p = app(\App\Repositories\ProcessRepository::class)->show((int) $pid))
                ? $this->page(DynamicPage::show($p)) : null,
            'activity' => fn () => $this->table(new ActivityTable, 'Activity log', LucideIcons::History, 'Every change made through the panel. Open an entry for its full log.'),
            'activity/{id}' => fn ($id) => ctype_digit($id) && ($l = \App\Models\ActivityLog::with('admin')->find($id))
                ? $this->page(DynamicPage::show(app(ServerRepository::class)->activityPage($l))) : null,
            'admins' => fn () => $this->table(new AdminTable, 'Admins', LucideIcons::Users),
            'admins/create' => fn () => $this->page(DynamicPage::form(app(ServerRepository::class)->adminForm())),
            'admins/{id}/edit' => fn ($id) => ($a = Admin::find($id)) ? $this->page(DynamicPage::form(app(ServerRepository::class)->adminForm($a))) : null,
            'deploy-scripts' => fn () => $this->page(DynamicPage::show(app(ServerRepository::class)->deployScriptsPage())),
            'updates' => fn () => $this->page(DynamicPage::show(app(ServerRepository::class)->updatesPage())),
            'phpmyadmin' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\PhpMyAdminRepository::class)->page())),
            'deploy-hooks' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\DeployHookRepository::class)->page())),
            'deploy-hooks/{id}/edit' => fn ($id) => ($h = \App\Models\DeployHook::find($id)) ? $this->page(DynamicPage::form(app(\App\Repositories\DeployHookRepository::class)->form($h))) : null,
            'deploy-hooks/{id}' => fn ($id) => ($h = \App\Models\DeployHook::find($id)) ? $this->page(DynamicPage::show(app(\App\Repositories\DeployHookRepository::class)->show($h))) : null,
            'firewall' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\ServerSecurityRepository::class)->firewallPage())),
            'firewall/ban' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\ServerSecurityRepository::class)->banForm())),
            'passwords' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\AccessRepository::class)->passwordsPage())),
            'passwords/create' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\AccessRepository::class)->passwordFileForm())),
            'passwords/{id}/users/create' => fn ($id) => ($f = app(\App\Repositories\AccessRepository::class)->passwordUserForm($id, request('user') ?: null)) ? $this->page(DynamicPage::form($f)) : null,
            'passwords/{id}' => fn ($id) => ($p = app(\App\Repositories\AccessRepository::class)->passwordFilePage($id)) ? $this->page(DynamicPage::show($p)) : null,
            'sites/{id}/password' => fn ($id) => ($s = Site::find($id)) ? $this->page(DynamicPage::form(app(\App\Repositories\AccessRepository::class)->siteAuthForm($s))) : null,
            'metrics' => fn () => $this->page(DynamicPage::dashboard(app(\App\Repositories\HealthRepository::class)->graphs())),
            'metrics/week' => fn () => $this->page(DynamicPage::dashboard(app(\App\Repositories\HealthRepository::class)->graphs(true))),
            'metrics/alerts' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\HealthRepository::class)->alertsForm())),
            'app-errors' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\HealthRepository::class)->errorsPage())),
            'packages' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\HealthRepository::class)->packagesPage())),
            'php' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\PhpRepository::class)->page())),
            'php/create' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\PhpRepository::class)->installForm())),
            'php/{id}/extension' => fn ($id) => ($f = app(\App\Repositories\PhpRepository::class)->extensionForm($id)) ? $this->page(DynamicPage::form($f)) : null,
            'sites/{id}/php' => fn ($id) => ($s = Site::find($id)) && $s->usesPhp() ? $this->page(DynamicPage::form(app(\App\Repositories\PhpRepository::class)->siteForm($s))) : null,
            'ftp' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\AccessRepository::class)->ftpPage())),
            'ftp/create' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\AccessRepository::class)->ftpForm())),
            'ftp/{id}/edit' => fn ($id) => ($u = app(\App\Repositories\AccessRepository::class)->ftpUser($id)) ? $this->page(DynamicPage::form(app(\App\Repositories\AccessRepository::class)->ftpForm($u))) : null,
            'ssh' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\ServerSecurityRepository::class)->sshPage())),
            'ssh/create' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\ServerSecurityRepository::class)->sshForm())),
            'databases' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\ServerSecurityRepository::class)->databasesPage())),
            'databases/create' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\ServerSecurityRepository::class)->databaseForm())),
            'cron' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\ToolsRepository::class)->cronPage())),
            'cron/create' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\ToolsRepository::class)->cronForm())),
            'cron/{key}' => fn ($key) => ($p = app(\App\Repositories\ToolsRepository::class)->cronJobPage($key)) ? $this->page(DynamicPage::show($p)) : null,
            'disk' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\ToolsRepository::class)->diskPage())),
            'logs' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\ToolsRepository::class)->logsPage())),
            'logs/{file}/search' => fn ($file) => ($p = app(\App\Repositories\ToolsRepository::class)->logSearchForm($file)) ? $this->page(DynamicPage::form($p)) : null,
            'logs/{file}' => fn ($file, Request $r) => ($p = app(\App\Repositories\ToolsRepository::class)->logPage($file, $r->query('q'))) ? $this->page(DynamicPage::show($p)) : null,
            'env' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\ToolsRepository::class)->envPage())),
            'env/view' => fn (Request $r) => ($p = app(\App\Repositories\ToolsRepository::class)->envView((string) $r->query('file'))) ? $this->page(DynamicPage::show($p)) : null,
            'env/edit' => fn (Request $r) => ($p = app(\App\Repositories\ToolsRepository::class)->envForm((string) $r->query('file'))) ? $this->page(DynamicPage::form($p)) : null,
            'queue-workers' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\ToolsRepository::class)->workersPage())),
            'queue-workers/create' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\ToolsRepository::class)->workerForm())),
            'backups' => fn () => $this->page(DynamicPage::show(app(\App\Repositories\BackupRepository::class)->page())),
            'backups/settings' => fn () => $this->page(DynamicPage::form(app(\App\Repositories\BackupRepository::class)->settingsForm())),
            'backups/restore' => fn (Request $r) => ($p = app(\App\Repositories\BackupRepository::class)->restorePage((string) $r->query('file'))) ? $this->page(DynamicPage::show($p)) : null,
            'telegram' => fn (Request $r) => $this->page(DynamicPage::show(app(\App\Repositories\TelegramRepository::class)->page($r->user()))),
            'settings' => fn () => $this->page(DynamicPage::form(app(ServerRepository::class)->settingsForm())),
        ];
    }

    public function resolve(string $path, Request $request): ?DynamicPage
    {
        $needle = trim($path, '/');

        foreach ($this->patterns() as $pattern => $handler) {
            if (! config('panel.mail') && str_starts_with($pattern, 'mail/')) {
                continue; // a panel without email
            }
            $regex = preg_replace('#\\\{([a-zA-Z_]+)\\\}#', '(?P<$1>[^/]+)', preg_quote($pattern, '#'));
            if (! preg_match('#^' . $regex . '$#', $needle, $m)) {
                continue;
            }
            $params = array_values(array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY));
            $page = $handler(...[...$params, $request]);
            if ($page instanceof DynamicPage) {
                return $page;
            }
        }

        // The package's own screens (ui-settings → platform settings & encryption).
        return app(ConfigPageResolver::class)->resolve($path, $request)?->layout(self::LAYOUT);
    }

    private function table(ResourceTable $table, string $title, LucideIcons $icon, ?string $description = null): DynamicPage
    {
        return $this->page($table->page())->title($title)->icon($icon)->description($description);
    }

    private function page(DynamicPage $page): DynamicPage
    {
        return $page->layout(self::LAYOUT);
    }

    /** Cloudflare screens explain how to connect instead of failing. */
    private function cloudflare(\Closure $build): ?DynamicPage
    {
        if (! app(Cloudflare::class)->configured()) {
            return $this->page(DynamicPage::html(
                '<h2>Cloudflare is not connected</h2>'
                . '<p>The domains on this server use Cloudflare for DNS. To manage their records here, '
                . 'create an API token with <b>Zone → Read</b> and <b>DNS → Edit</b> permissions at '
                . '<a href="https://dash.cloudflare.com/profile/api-tokens">dash.cloudflare.com/profile/api-tokens</a>, '
                . 'then paste it on the <a href="/settings">Settings</a> screen.</p>'
            )->title('DNS zones')->icon(LucideIcons::Network));
        }

        try {
            return $build();
        } catch (HelperException $e) {
            return $this->page(DynamicPage::html('<h2>Cloudflare error</h2><p>' . e($e->getMessage()) . '</p>')
                ->title('DNS')->icon(LucideIcons::Network));
        }
    }
}
