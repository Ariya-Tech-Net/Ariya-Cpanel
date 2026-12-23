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

        $page = TableFilter::for((new SiteTable)->build())->apply(Site::query(), $filters);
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
            'domain' => $data['domain'],
            'aliases' => $data['aliases'] ?? [],
            'type' => $data['type'],
            'proxy_port' => $data['type'] === 'proxy' ? $data['proxy_port'] : null,
            'spa' => (bool) ($data['spa'] ?? false),
            'force_https' => (bool) ($data['force_https'] ?? true),
            'max_body_mb' => $data['max_body_mb'] ?? 64,
            'enabled' => (bool) ($data['enabled'] ?? true),
            'notes' => $data['notes'] ?? null,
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

        if (! empty($data['create_dns'])) {
            $report[] = $this->pointDns($site);
        }

        if (! empty($data['create_mail_domain'])) {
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

    public function update(Site $site, array $data): Site
    {
        $before = $site->replicate();
        if ($site->isCustom()) {
            $site->fill([
                'nginx_config' => str_replace("\r\n", "\n", $data['nginx_config']),
                'enabled' => (bool) ($data['enabled'] ?? true),
                'notes' => $data['notes'] ?? null,
            ]);
            $site->fill(Site::parseConfig($site->nginx_config, $site->domain));

            return $this->apply($site, $before);
        }
        $site->fill([
            'aliases' => $data['aliases'] ?? [],
            'type' => $data['type'],
            'proxy_port' => $data['type'] === 'proxy' ? $data['proxy_port'] : null,
            'spa' => (bool) ($data['spa'] ?? false),
            'force_https' => (bool) ($data['force_https'] ?? true),
            'max_body_mb' => $data['max_body_mb'] ?? 64,
            'enabled' => (bool) ($data['enabled'] ?? true),
            'notes' => $data['notes'] ?? null,
        ]);

        // A new alias is not on the certificate yet: serve plain HTTP for the site
        // rather than let nginx present a cert that does not cover the name.
        if ($site->ssl && array_diff($site->hostnames(), $this->certificates->domainsOf($site->cert_name ?: $site->domain))) {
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

    public function show(Site $site): DynamicShow
    {
        $cert = $site->ssl ? $this->certificates->find($site->cert_name ?: $site->domain) : null;
        $resolved = \App\Services\MailDns::lookup($site->domain, DNS_A)[0]['ip'] ?? $site->domain;
        $ip = $this->settings->get('server_ip');

        $details = KeyValueSection::make('Site', LucideIcons::Globe)->addMany([
            ShowField::link('Domain', $site->domain, ($site->ssl ? 'https://' : 'http://') . $site->domain),
            ShowField::tags('Aliases', $site->aliases ?: ['—']),
            ShowField::badge('Type', ucfirst($site->type), BadgeColor::Blue),
            ShowField::text($site->isCustom() ? 'Serves' : ($site->type === 'proxy' ? 'Proxies to' : 'Document root'), $site->target()),
            ShowField::badge('Status', $site->enabled ? 'Live' : 'Disabled', $site->enabled ? BadgeColor::Green : BadgeColor::Red),
            $site->isCustom()
                ? ShowField::text('Imported from', 'sites-enabled/' . ($site->imported_from ?: '—'))
                : ShowField::text('Max upload', $site->max_body_mb . ' MB'),
            ShowField::badge('DNS', $resolved === $ip ? "Points here ({$ip})" : ($resolved === $site->domain ? 'Not resolving' : "Points elsewhere ({$resolved})"),
                $resolved === $ip ? BadgeColor::Green : BadgeColor::Amber),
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
            ->actions(array_filter([
                ShowAction::link('Edit', "/sites/{$site->id}/edit", LucideIcons::Pen),
                ShowAction::link($site->isCustom() ? 'Issue / expand certificate' : ($site->ssl ? 'Renew / expand SSL' : 'Issue SSL'), route('admin.sites.ssl', $site), LucideIcons::Lock, FormMethods::Post, TailwindClasses::TextSuccess),
                $this->cloudflare->configured()
                    ? ShowAction::link('Point DNS here', route('admin.sites.dns', $site), LucideIcons::Cloud, FormMethods::Post)
                    : null,
                ShowAction::link($site->enabled ? 'Disable' : 'Enable', route('admin.sites.toggle', $site),
                    $site->enabled ? LucideIcons::PowerOff : LucideIcons::Power, FormMethods::Post,
                    $site->enabled ? TailwindClasses::TextWarning : TailwindClasses::TextSuccess),
            ]))
            ->section($details)
            ->section($ssl);

        return ($config ? $show->section($config) : $show)->section($log);
    }
}
