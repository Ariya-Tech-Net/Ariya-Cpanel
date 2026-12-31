<?php

namespace App\Repositories;

use App\Models\Mail\MailDomain;
use App\Models\Site;
use App\Schemas\Sites\SiteForm;
use App\Schemas\Sites\SiteTable;
use App\Services\Activity;
use App\Services\Cloudflare;
use App\Services\HelperException;
use App\Services\ServerHelper;
use App\Services\Settings;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Show\DynamicShow;
use AriyaTech\DynamicUI\Models\Show\Sections\KeyValueSection;
use AriyaTech\DynamicUI\Models\Show\Sections\TableSection;
use AriyaTech\DynamicUI\Models\Show\ShowAction;
use AriyaTech\DynamicUI\Models\Show\ShowColumn;
use AriyaTech\DynamicUI\Models\Show\ShowField;
use AriyaTech\DynamicUI\Models\Table\TableFilter;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class SiteRepository
{
    public function __construct(
        private readonly ServerHelper $helper,
        private readonly Cloudflare $cloudflare,
        private readonly Settings $settings,
        private readonly CertificateRepository $certificates,
    ) {
    }

    public function index(Request $request): LengthAwarePaginator
    {
        $filters = $request->all();
        if (is_string($filters['filters'] ?? null)) {
            $filters['filters'] = json_decode($filters['filters'], true) ?: [];
        }

        $page = TableFilter::for((new SiteTable)->build())->apply(Site::query()->with('project:id,name'), $filters);
        $page->setCollection($page->getCollection()->map(fn (Site $s) => SiteTable::row($s)));

        return $page;
    }

    /**
     * Create the site and run the optional extras. Each extra may fail on its own
     * (DNS not propagated yet, Cloudflare token missing) without undoing the site:
     * the report says what happened, and the show page offers to retry.
     *
     * @return array{site: Site, report: array<int, string>}
     */
    public function store(array $data): array
    {
        $site = Site::query()->create([
            'project_id' => $data['project_id'] ?? null,
            'domain' => $data['domain'],
            'aliases' => $data['aliases'] ?? [],
            'type' => $data['type'],
            'proxy_port' => $data['type'] === 'proxy' ? $data['proxy_port'] : null,
            'spa' => (bool) ($data['spa'] ?? false),
            'force_https' => (bool) ($data['force_https'] ?? true),
            'max_body_mb' => $data['max_body_mb'] ?? 64,
            'enabled' => (bool) ($data['enabled'] ?? true),
            'notes' => $data['notes'] ?? null,
            'monitor' => (bool) ($data['monitor'] ?? $site->monitor ?? true),
            'web_dir' => $data['web_dir'] ?? null,
            'git_url' => $data['git_url'] ?? null,
            'git_branch' => $data['git_branch'] ?? null,
        ]);

        try {
            $this->helper->call('site-apply', [], $site->helperPayload());
        } catch (HelperException $e) {
            $site->delete();
            Activity::log('site.create', $data['domain'], false, $e->getMessage());
            throw $e;
        }
        Activity::log('site.create', $site->domain);
        $report = ['Site created and nginx reloaded.'];

        if ($site->git_url) {
            // A failed clone keeps the site (with its placeholder page): fix the URL and use Clone on the site page.
            try {
                $report[] = $this->git($site);
            } catch (HelperException $e) {
                $report[] = 'Git clone failed — the site is created with its placeholder page; fix the URL in Edit, then Clone repository. '
                    . preg_replace('/^git clone failed:\s*/', '', $e->getMessage());
            }
        }

        if (! empty($data['create_dns'])) {
            $report[] = $this->pointDns($site);
        }

        if (! empty($data['create_mail_domain']) && config('panel.mail')) {
            MailDomain::query()->firstOrCreate(['name' => $site->domain]);
            $report[] = 'Email enabled for ' . $site->domain . '.';
        }

        if (! empty($data['issue_ssl'])) {
            if (! empty($data['create_dns'])) {
                sleep(3); // a new Cloudflare record is served within seconds; give it a moment
            }
            $report[] = $this->secure($site);
        }

        return ['site' => $site->fresh(), 'report' => $report];
    }

    /**
     * Take one hand-written vhost from sites-enabled under the panel. The helper
     * moves the file unchanged (nginx -t before and a rollback on failure); the
     * panel stores the config so it can be edited, disabled or handed back later.
     */
    public function adopt(string $file): Site
    {
        try {
            $r = $this->helper->call('site-adopt', [], ['file' => $file]);
        } catch (HelperException $e) {
            Activity::log('site.import', $file, false, $e->getMessage());
            throw $e;
        }

        $site = Site::query()->updateOrCreate(['domain' => $r['domain']], [
            'aliases' => $r['aliases'] ?? [],
            'type' => 'custom',
            'nginx_config' => $r['config'],
            'imported_from' => $r['file'],
            'ssl' => (bool) ($r['ssl'] ?? false),
            'cert_name' => $r['cert_name'] ?? null,
            'enabled' => true,
            'notes' => "Imported from sites-enabled/{$r['file']}.",
        ]);
        Activity::log('site.import', $site->domain, true, "from sites-enabled/{$r['file']}");

        return $site;
    }

    /**
     * Clone the site's repository into public_html (first time) or pull the latest
     * commit (afterwards). git runs on the server as the site owner, never as root.
     */
    public function git(Site $site): string
    {
        abort_if(! $site->git_url || $site->isCustom(), 422, 'This site has no Git repository. Add one in Edit → Clone from Git.');
        $cloned = (bool) $site->git_commit;
        $action = $cloned ? 'pull' : 'clone';
        try {
            $r = $this->helper->call('site-git', [], ['domain' => $site->domain, 'action' => $action,
                'url' => $site->git_url, 'branch' => $site->git_branch], 900);
        } catch (HelperException $e) {
            // Already a checkout (cloned by hand, or the commit was not recorded): pull instead.
            if (! $cloned && str_contains($e->getMessage(), 'already a git checkout')) {
                $r = $this->helper->call('site-git', [], ['domain' => $site->domain, 'action' => 'pull', 'url' => $site->git_url], 900);
                $action = 'pull';
            } else {
                Activity::log("site.git-{$action}", $site->domain, false, $e->getMessage());
                throw $e;
            }
        }
        $site->forceFill([
            'git_commit' => trim(($r['commit'] ?? '') . ' ' . ($r['subject'] ?? '')) ?: null,
            'git_branch' => $site->git_branch ?: ($r['branch'] ?? null),
            'git_pulled_at' => now(),
        ])->save();
        Activity::log("site.git-{$action}", $site->domain, true, $site->git_commit);

        return ($action === 'clone' ? 'Cloned ' : 'Pulled ') . $site->gitUrlMasked() . ' — now at ' . ($r['commit'] ?? '?') . ' ' . ($r['subject'] ?? '') . '.';
    }

    public function update(Site $site, array $data): Site
    {
        $before = $site->replicate();
        if ($site->isCustom()) {
            $site->fill([
                'project_id' => $data['project_id'] ?? null,
                'nginx_config' => str_replace("\r\n", "\n", $data['nginx_config']),
                'enabled' => (bool) ($data['enabled'] ?? true),
                'notes' => $data['notes'] ?? null,
                'monitor' => (bool) ($data['monitor'] ?? $site->monitor ?? true),
            ]);
            $site->fill(Site::parseConfig($site->nginx_config, $site->domain));

            return $this->apply($site, $before);
        }
        $site->fill([
            'project_id' => $data['project_id'] ?? null,
            'aliases' => $data['aliases'] ?? [],
            'type' => $data['type'],
            'proxy_port' => $data['type'] === 'proxy' ? $data['proxy_port'] : null,
            'spa' => (bool) ($data['spa'] ?? false),
            'force_https' => (bool) ($data['force_https'] ?? true),
            'max_body_mb' => $data['max_body_mb'] ?? 64,
            'enabled' => (bool) ($data['enabled'] ?? true),
            'notes' => $data['notes'] ?? null,
            'monitor' => (bool) ($data['monitor'] ?? $site->monitor ?? true),
            'web_dir' => $data['web_dir'] ?? null,
            'git_branch' => $data['git_branch'] ?? null,
        ]);
        if (! empty($data['git_url'])) {
            $site->git_url = $data['git_url'];
        }

        // A new alias is not on the certificate yet: serve plain HTTP for the site
        // rather than let nginx present a cert that does not cover the name.
        if ($site->ssl && ! CertificateRepository::covers($this->certificates->domainsOf($site->cert_name ?: $site->domain), $site->hostnames())) {
            $site->ssl = false;
        }

        return $this->apply($site, $before);
    }

    private function apply(Site $site, Site $before): Site
    {
        try {
            $this->helper->call('site-apply', [], $site->helperPayload());
        } catch (HelperException $e) {
            Activity::log('site.update', $site->domain, false, $e->getMessage());
            $site->setRawAttributes($before->getAttributes());
            throw $e;
        }
        $site->last_error = null;
        $site->save();
        Activity::log('site.update', $site->domain);

        return $site;
    }

    /** @return string|null where an imported config was handed back to */
    public function destroy(Site $site, bool $purge = false): ?string
    {
        $purge = $purge && ! $site->isCustom();
        $result = $this->helper->call('site-remove', array_filter([$site->domain, $purge ? '--purge' : null]));
        Activity::log($site->isCustom() ? 'site.release' : 'site.delete', $site->domain, true,
            $result['released_to'] ?? ($purge ? 'files removed' : 'files kept'));
        $site->delete();

        return $result['released_to'] ?? null;
    }

    /** Run the site on PHP $version (null: the server default) and apply the vhost. */
    public function setPhp(Site $site, ?string $version): void
    {
        $before = [$site->php_version, $site->nginx_config];
        $site->php_version = $version;
        if ($site->isCustom() && $version) {
            $site->nginx_config = Site::withPhp((string) $site->nginx_config, $version);
        }
        try {
            $this->helper->call('site-apply', [], $site->helperPayload());
        } catch (\Throwable $e) {
            [$site->php_version, $site->nginx_config] = $before;
            throw $e;
        }
        $site->save();
        Activity::log('site.php', $site->domain, true, 'PHP ' . ($version ?: 'default'));
    }

    /** Put a password file on the site (or take it off, with null) and apply the vhost. */
    public function protect(Site $site, ?string $file): void
    {
        $before = [$site->auth_file, $site->nginx_config];
        $site->auth_file = $file;
        if ($site->isCustom()) {
            $site->nginx_config = Site::withAuth((string) $site->nginx_config, $file, Site::authRealm((string) $site->nginx_config) ?? 'Restricted');
        }
        try {
            $this->helper->call('site-apply', [], $site->helperPayload());
        } catch (\Throwable $e) {
            [$site->auth_file, $site->nginx_config] = $before;
            throw $e;
        }
        $site->save();
        Activity::log($file ? 'site.protect' : 'site.unprotect', $site->domain, true, $file);
    }

    public function toggle(Site $site): Site
    {
        $site->enabled = ! $site->enabled;
        $this->helper->call('site-apply', [], $site->helperPayload());
        $site->save();
        Activity::log($site->enabled ? 'site.enable' : 'site.disable', $site->domain);

        return $site;
    }

    /** Issue (or expand) the site's certificate, then switch the vhost to HTTPS. */
    public function secure(Site $site): string
    {
        if ($site->isCustom()) {
            // An imported config names its certificate itself: issue it here, the
            // config's ssl_certificate lines stay as the admin wrote them.
            try {
                $name = $site->cert_name ?: $site->domain;
                $this->certificates->issue($site->hostnames(), $name);
                Activity::log('site.ssl', $site->domain, true, "certificate {$name}");

                return "Certificate {$name} now covers " . implode(', ', $site->hostnames()) . '. The site\'s own config decides where it is used.';
            } catch (HelperException $e) {
                Activity::log('site.ssl', $site->domain, false, $e->getMessage());

                return 'SSL was not issued: ' . mb_substr($e->getMessage(), 0, 600);
            }
        }

        try {
            $this->certificates->issue($site->hostnames(), $site->domain);
            $site->ssl = true;
            $site->cert_name = $site->domain;
            $this->helper->call('site-apply', [], $site->helperPayload());
            $site->last_error = null;
            $site->save();
            Activity::log('site.ssl', $site->domain);

            return 'SSL certificate issued — the site now answers on HTTPS.';
        } catch (HelperException $e) {
            $site->refresh();
            $site->update(['last_error' => $e->getMessage()]);
            Activity::log('site.ssl', $site->domain, false, $e->getMessage());

            return 'SSL was not issued: ' . mb_substr($e->getMessage(), 0, 600);
        }
    }

    /** Create/update A records for every hostname of the site in Cloudflare. */
    public function pointDns(Site $site): string
    {
        try {
            $ip = $this->settings->get('server_ip');
            $done = [];
            foreach ($site->hostnames() as $host) {
                $zone = $this->cloudflare->zoneFor($host);
                if (! $zone) {
                    $done[] = "{$host}: no Cloudflare zone";
                    continue;
                }
                $result = $this->cloudflare->upsert($zone['id'], [
                    'type' => 'A', 'name' => $host, 'content' => $ip, 'ttl' => 1, 'proxied' => false,
                ]);
                $done[] = "{$host} → {$ip} ({$result})";
            }
            Activity::log('dns.point', $site->domain, true, implode("\n", $done));

            return 'DNS: ' . implode('; ', $done);
        } catch (HelperException $e) {
            return 'DNS was not changed: ' . $e->getMessage();
        }
    }

    public function form(?Site $site = null)
    {
        return (new SiteForm)->build($site);
    }

    /** The project's all.sh for this site: by its folder, or for a proxy by the pm2 app on that port. */
    private ?array $pm2Apps = null;

    public function deployScript(Site $site): ?array
    {
        $scripts = app(\App\Services\DeployScripts::class);
        $target = $site->isCustom() ? $site->target() : ($site->type === 'proxy' ? '' : $site->documentRoot());
        if ($found = $scripts->forPath($target)) {
            return $found;
        }
        $port = $site->type === 'proxy' ? $site->proxy_port
            : (preg_match('/proxy → https?:\/\/(?:127\.0\.0\.1|localhost):(\d+)/', $target, $m) ? (int) $m[1] : null);
        if ($port) {
            try {
                $this->pm2Apps ??= app(\App\Services\Pm2::class)->list();
            } catch (HelperException) {
                $this->pm2Apps = [];
            }
            $app = collect($this->pm2Apps)->firstWhere('port', $port);

            return $app ? $scripts->forPath($app['cwd'] ?? null) : null;
        }

        return null;
    }

    private function uptimeSection(Site $site): KeyValueSection
    {
        $uptime = app(\App\Services\Uptime::class);
        $u = $uptime->stats($site);
        $section = KeyValueSection::make('Uptime', LucideIcons::Activity);
        if (! $site->monitor) {
            return $section->addMany([ShowField::text('Monitoring', 'Off for this site — turn on "Monitor uptime" in Edit.')]);
        }
        $last = $u['last'];

        return $section->addMany(array_filter([
            ShowField::badge('Now', match ($u['state']) { 'up' => 'Up', 'down' => 'Down', default => 'Not checked yet' },
                match ($u['state']) { 'up' => BadgeColor::Green, 'down' => BadgeColor::Red, default => BadgeColor::Gray }),
            ShowField::text($u['state'] === 'down' ? 'Down since' : 'Up since', $u['since']?->diffForHumans() ?? '—'),
            ShowField::text('Last 24 hours', $u['day_pct'] === null ? '—' : $u['day_pct'] . '% up' . ($u['avg_ms'] ? " · {$u['avg_ms']} ms average" : '')),
            ShowField::text('Last 30 days', $u['month_pct'] === null ? '—' : $u['month_pct'] . '% up'),
            $last ? ShowField::text('Last check', \Illuminate\Support\Carbon::parse($last->checked_at)->diffForHumans() . ' · '
                . ($last->ok ? "HTTP {$last->status}, {$last->ms} ms" : ($last->error ?: 'failed')) . ' · ' . $uptime->url($site)) : null,
            ShowField::html('Daily uptime', $uptime->chartHtml($u['chart']))->colSpan(2),
        ]));
    }

    public function show(Site $site): DynamicShow
    {
        $cert = $site->ssl ? $this->certificates->find($site->cert_name ?: $site->domain) : null;
        $resolved = \App\Services\MailDns::lookup($site->domain, DNS_A)[0]['ip'] ?? $site->domain;
        $ip = $this->settings->get('server_ip');

        $details = KeyValueSection::make('Site', LucideIcons::Globe)->addMany([
            ShowField::link('Domain', $site->domain, ($site->ssl ? 'https://' : 'http://') . $site->domain),
            $site->project
                ? ShowField::link('Project', $site->project->name, "/projects/{$site->project_id}/show")
                : ShowField::text('Project', 'None — choose one in Edit'),
            ShowField::tags('Aliases', $site->aliases ?: ['—']),
            ShowField::badge('Type', ucfirst($site->type), BadgeColor::Blue),
            ShowField::text($site->isCustom() ? 'Serves' : ($site->type === 'proxy' ? 'Proxies to' : 'Document root'), $site->target()),
            ShowField::badge('Status', $site->enabled ? 'Live' : 'Disabled', $site->enabled ? BadgeColor::Green : BadgeColor::Red),
            $site->isCustom()
                ? ShowField::text('Imported from', 'sites-enabled/' . ($site->imported_from ?: '—'))
                : ShowField::text('Max upload', $site->max_body_mb . ' MB'),
            ShowField::badge('DNS', $resolved === $ip ? "Points here ({$ip})" : ($resolved === $site->domain ? 'Not resolving' : "Points elsewhere ({$resolved})"),
                $resolved === $ip ? BadgeColor::Green : BadgeColor::Amber),
            ShowField::badge('Password', $site->auth_file ? 'Login required: ' . (\App\Services\Htpasswd::nameOf($site->auth_file) ?? $site->auth_file) : 'Open to everyone',
                $site->auth_file ? BadgeColor::Amber : BadgeColor::Gray),
            ShowField::dateTime('Created', $site->created_at?->toDateTimeString()),
        ]);

        $ssl = KeyValueSection::make('SSL certificate', LucideIcons::Lock)->addMany(array_filter([
            ShowField::badge('HTTPS', $site->ssl ? 'Enabled' : 'Not enabled', $site->ssl ? BadgeColor::Green : BadgeColor::Gray),
            $cert ? ShowField::text('Certificate', $cert['name']) : null,
            $cert ? ShowField::tags('Covers', $cert['domains']) : null,
            $cert ? ShowField::badge('Expires', ($cert['expires_at'] ?? '?') . ' (' . ($cert['days_left'] ?? '?') . ' days)',
                ($cert['days_left'] ?? 0) > 14 ? BadgeColor::Green : BadgeColor::Red) : null,
            $site->last_error ? ShowField::text('Last error', $site->last_error)->colSpan(2) : null,
        ]));

        try {
            $lines = $this->helper->call('site-log', [$site->domain, 'error', '30'])['lines'] ?? [];
        } catch (HelperException $e) {
            $lines = [$e->getMessage()];
        }

        $log = TableSection::make('Recent nginx errors', LucideIcons::TriangleAlert, 'No errors logged.')
            ->columns([ShowColumn::make('line', 'Log line')])
            ->rows(array_map(fn ($l, $i) => ['id' => $i, 'line' => $l], array_reverse($lines), array_keys($lines)))
            ->sortableColumns([]);

        $config = $site->isCustom()
            ? KeyValueSection::make('nginx config', LucideIcons::FileCode)->addMany([
                ShowField::html('Config', '<pre style="white-space:pre;overflow:auto;max-height:28rem;font-size:12px;line-height:1.5">'
                    . e($site->nginx_config) . '</pre>')->colSpan(2),
            ])
            : null;

        $show = DynamicShow::make($site->domain, $site->isCustom() ? 'Imported site (custom nginx config)' : ucfirst($site->type) . ' site', LucideIcons::Globe)
            ->actions(array_values(array_filter([
                ShowAction::link('Edit', "/sites/{$site->id}/edit", LucideIcons::Pen),
                $site->git_url && ! $site->isCustom()
                    ? ShowAction::link($site->git_commit ? 'Pull latest' : 'Clone repository', route('admin.sites.git', $site), LucideIcons::GitBranch, FormMethods::Post, TailwindClasses::TextSuccess) : null,
                ($script = $this->deployScript($site))
                    ? ShowAction::link('Run all.sh', route('admin.scripts.run', $script['id']), LucideIcons::Rocket, FormMethods::Post) : null,
                ShowAction::link($site->isCustom() ? 'Issue / expand certificate' : ($site->ssl ? 'Renew / expand SSL' : 'Issue SSL'), route('admin.sites.ssl', $site), LucideIcons::Lock, FormMethods::Post, TailwindClasses::TextSuccess),
                $this->cloudflare->configured()
                    ? ShowAction::link('Point DNS here', route('admin.sites.dns', $site), LucideIcons::Cloud, FormMethods::Post)
                    : null,
                $this->cloudflare->configured()
                    ? ShowAction::link('Purge Cloudflare cache', route('admin.sites.purge', $site), LucideIcons::Eraser, FormMethods::Post)
                    : null,
                $site->usesPhp() ? ShowAction::link('PHP ' . ($site->php_version ?: 'default'), "/sites/{$site->id}/php", LucideIcons::Code) : null,
                ShowAction::link($site->auth_file ? 'Password: ' . (\App\Services\Htpasswd::nameOf($site->auth_file) ?? 'on') : 'Password protection', "/sites/{$site->id}/password", LucideIcons::LockKeyhole),
                ShowAction::link($site->enabled ? 'Disable' : 'Enable', route('admin.sites.toggle', $site),
                    $site->enabled ? LucideIcons::PowerOff : LucideIcons::Power, FormMethods::Post,
                    $site->enabled ? TailwindClasses::TextWarning : TailwindClasses::TextSuccess),
            ])))
            ->section($details);
        if ($site->git_url && ! $site->isCustom()) {
            $show->section(KeyValueSection::make('Git', LucideIcons::GitBranch)->addMany([
                ShowField::text('Repository', $site->gitUrlMasked()),
                ShowField::text('Branch', $site->git_branch ?: 'default'),
                ShowField::text('Current commit', $site->git_commit ?: 'Not cloned yet — click Clone repository'),
                ShowField::text('Last pulled', $site->git_pulled_at?->diffForHumans() ?? '—'),
            ]));
        }
        $show->section($ssl);
        $show->section($this->uptimeSection($site));

        return ($config ? $show->section($config) : $show)->section($log);
    }
}
