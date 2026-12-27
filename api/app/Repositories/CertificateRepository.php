<?php

namespace App\Repositories;

use App\Models\Site;
use App\Schemas\Certificates\CertificateTable;
use App\Services\Activity;
use App\Services\Cloudflare;
use App\Services\HelperException;
use App\Services\ServerHelper;
use App\Services\Settings;
use App\Support\ArrayTable;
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
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

/**
 * SSL certificates, read live from the server (cached briefly — `certbot
 * certificates` takes a few seconds and every page that shows SSL state asks):
 * Let's Encrypt ones from certbot, and the panel's own store
 * (/etc/ssl/ariya-panel/<name>/) for Cloudflare Origin CA and pasted certificates.
 */
class CertificateRepository
{
    public function __construct(private readonly ServerHelper $helper, private readonly Settings $settings)
    {
    }

    /** @return array<int, array<string, mixed>> */
    public function all(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('panel.certificates');
        }

        return Cache::remember('panel.certificates', 120, fn () => $this->helper->call('cert-list')['certificates'] ?? []);
    }

    public function find(string $name): ?array
    {
        try {
            return collect($this->all())->firstWhere('name', $name);
        } catch (HelperException) {
            return null;
        }
    }

    /** @return array<int, string> */
    public function domainsOf(string $name): array
    {
        return $this->find($name)['domains'] ?? [];
    }

    /** Does a certificate for $domains cover every one of $hostnames? A "*.x" name covers one label under x. */
    public static function covers(array $domains, array $hostnames): bool
    {
        foreach ($hostnames as $h) {
            $h = strtolower($h);
            $ok = collect($domains)->contains(fn ($d) => ($d = strtolower($d)) === $h
                || (str_starts_with($d, '*.') && str_ends_with($h, substr($d, 1)) && ! str_contains(substr($h, 0, -strlen($d) + 1), '.')));
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    public static function sourceLabel(?string $source): string
    {
        return ['letsencrypt' => "Let's Encrypt", 'cloudflare' => 'Cloudflare origin', 'uploaded' => 'Uploaded'][$source ?? 'letsencrypt'] ?? 'Uploaded';
    }

    /** The Certificates screen: add buttons, then every certificate with its folder. */
    public function page(bool $fresh = false): DynamicShow
    {
        $show = DynamicShow::make('SSL certificates', "Let's Encrypt, Cloudflare origin and uploaded certificates on this server", LucideIcons::Lock)
            ->actions([
                ShowAction::link("Issue Let's Encrypt", '/certificates/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess),
                ShowAction::link('Cloudflare origin certificate', '/certificates/cloudflare', LucideIcons::Cloud),
                ShowAction::link('Paste a certificate', '/certificates/upload', LucideIcons::Upload),
            ]);
        try {
            $certs = collect($this->all($fresh))->sortBy('days_left')->values();
        } catch (HelperException $e) {
            return $show->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Error', $e->getMessage())]));
        }

        return $show->section(TableSection::make($certs->count() . ' certificates', LucideIcons::Lock, 'No certificates yet.')->columns([
            ShowColumn::make('name', 'Certificate'),
            ShowColumn::make('domains', 'Covers'),
            ShowColumn::badge('source', 'Source', ["Let's Encrypt" => BadgeColor::Blue, 'Cloudflare origin' => BadgeColor::Amber, 'Uploaded' => BadgeColor::Gray]),
            ShowColumn::make('path', 'Path'),
            ShowColumn::make('expires_at', 'Expires'),
            ShowColumn::make('days_left', 'Days left'),
            ShowColumn::badge('state', 'Status', ['Valid' => BadgeColor::Green, 'Expiring soon' => BadgeColor::Amber, 'Expired' => BadgeColor::Red]),
            ShowColumn::actions(),
        ])->rows($certs->map(fn ($c) => CertificateTable::row($c))->all())->sortableColumns([]));
    }

    /** One certificate: details, its files on disk, who uses it, and the public PEM. */
    public function show(string $name): ?DynamicShow
    {
        if (! preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/', $name)) {
            return null;
        }
        try {
            $c = $this->helper->call('cert-show', [$name]);
        } catch (HelperException $e) {
            return str_contains($e->getMessage(), 'does not exist') ? null
                : DynamicShow::make($name, 'Certificate', LucideIcons::Lock)->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Error', $e->getMessage())]));
        }
        $le = $c['source'] === 'letsencrypt';
        $days = $c['days_left'];
        $i = $c['info'];
        $sites = Site::query()->where('ssl', true)->where(fn ($q) => $q->where('cert_name', $name)->orWhere(fn ($q) => $q->whereNull('cert_name')->where('domain', $name)))->pluck('domain')->all();
        $candidates = Site::query()->where('type', '!=', 'custom')->orderBy('domain')->get()
            ->filter(fn (Site $s) => ! ($s->ssl && ($s->cert_name ?: $s->domain) === $name) && self::covers($i['domains'], $s->hostnames()));

        $show = DynamicShow::make($name, self::sourceLabel($c['source']) . ' certificate · ' . implode(', ', $i['domains']), LucideIcons::Lock)
            ->actions(array_values(array_filter([
                $le ? ShowAction::link('Renew if due', route('admin.certificates.renew', ['name' => $name]), LucideIcons::RefreshCw, FormMethods::Post) : null,
                $le ? ShowAction::link('Force renew now', route('admin.certificates.renew', ['name' => $name, 'force' => 1]), LucideIcons::RotateCw, FormMethods::Post, TailwindClasses::TextWarning) : null,
                ! $le ? ShowAction::link('Replace', $c['source'] === 'cloudflare' ? '/certificates/cloudflare?name=' . urlencode($name) : '/certificates/upload?name=' . urlencode($name), LucideIcons::Replace) : null,
                ...$candidates->map(fn (Site $s) => ShowAction::link("Use for {$s->domain}", route('admin.certificates.use', ['name' => $name, 'site' => $s->id]), LucideIcons::Globe, FormMethods::Post, TailwindClasses::TextSuccess))->all(),
                new ShowAction(label: 'Delete', icon: LucideIcons::Trash2, emitName: 'deleteButtonClicked', link: route('admin.certificates.destroy', ['name' => $name]), tailwindClasses: TailwindClasses::TextDanger),
                ShowAction::link('All certificates', '/certificates', LucideIcons::ArrowLeft),
            ])))
            ->section(KeyValueSection::make('Certificate', LucideIcons::ShieldCheck)->addMany(array_values(array_filter([
                ShowField::tags('Covers', $i['domains']),
                ShowField::badge('Expires', ($i['not_after'] ?? '?') . ($days !== null ? " ({$days} days)" : ''),
                    $days === null || $days <= 0 ? BadgeColor::Red : ($days <= 20 ? BadgeColor::Amber : BadgeColor::Green)),
                ShowField::text('Valid from', $i['not_before'] ?? '—'),
                ShowField::text('Source', self::sourceLabel($c['source']) . ($le ? ($c['renewal'] ? ' — renewed automatically by certbot' : '') : ' — not renewed automatically; replace it before it expires')),
                ShowField::text('Issuer', $i['issuer'] ?? '—'),
                ShowField::text('Subject', $i['subject'] ?? '—'),
                ShowField::text('Key', $i['key'] ?? '—'),
                ShowField::text('Serial', $i['serial'] ?? '—'),
                ShowField::text('SHA-256 fingerprint', $i['fingerprint'] ?? '—')->colSpan(2),
                isset($c['meta']['cloudflare_id']) ? ShowField::text('Cloudflare certificate ID', $c['meta']['cloudflare_id']) : null,
                $c['source'] === 'cloudflare' ? ShowField::text('Works', 'Only behind the Cloudflare proxy (orange cloud) with the zone\'s SSL/TLS mode on Full or Full (strict). Browsers reaching this server directly do not trust it.')->colSpan(2) : null,
            ]))))
            ->section(KeyValueSection::make('Files', LucideIcons::FolderOpen)->addMany(array_values(array_filter([
                ShowField::text('Folder', $c['dir'])->colSpan(2),
                ...array_map(fn ($key, $label) => isset($c['files'][$key])
                    ? ShowField::text($label, $c['files'][$key]['path'] . ($c['files'][$key]['real'] ? ' → ' . $c['files'][$key]['real'] : ''))->colSpan(2) : null,
                    ['fullchain', 'cert', 'chain', 'privkey'],
                    ['Full chain (ssl_certificate)', 'Certificate only', 'Chain (intermediates)', 'Private key (ssl_certificate_key)']),
                $c['renewal'] ? ShowField::text('Renewal config', $c['renewal'])->colSpan(2) : null,
                ShowField::html('nginx', '<pre class="m-0 overflow-auto whitespace-pre text-xs">' . e("ssl_certificate     {$c['dir']}/fullchain.pem;
ssl_certificate_key {$c['dir']}/privkey.pem;") . '</pre>')->colSpan(2),
            ]))))
            ->section(KeyValueSection::make('Used by', LucideIcons::Globe)->addMany([
                ShowField::text('Panel sites', implode(', ', $sites) ?: 'None'),
                ShowField::text('Server configs', implode(', ', $c['used_by']) ?: 'None (nginx sites-enabled, Postfix, Dovecot)'),
            ]));
        if ($c['pem'] !== '') {
            $show->section(KeyValueSection::make('Certificate (PEM, public)', LucideIcons::FileText)->addMany([
                ShowField::html('fullchain.pem', '<pre class="m-0 max-h-96 overflow-auto whitespace-pre text-xs leading-relaxed">' . e($c['pem']) . '</pre>')->colSpan(2),
            ]));
        }

        return $show;
    }

    public function cloudflareForm(?string $name = null): DynamicForm
    {
        $existing = $name ? $this->find($name) : null;
        $validity = ['7' => '7 days', '30' => '30 days', '90' => '90 days', '365' => '1 year', '730' => '2 years', '1095' => '3 years', '5475' => '15 years'];

        return DynamicForm::make(route('admin.certificates.cloudflare'), '/certificates')
            ->title($existing ? "Replace {$name} with a new Cloudflare origin certificate" : 'Cloudflare origin certificate')
            ->actionButton('Create certificate')
            ->addMany([
                DynamicInput::tags('hostnames', 'Hostnames')->value($existing['domains'] ?? [])->required()
                    ->helper('Names on your Cloudflare zones, wildcards allowed — e.g. example.com and *.example.com. The key is made on this server; Cloudflare only signs it.')->colSpan(2),
                DynamicInput::text('name', 'Certificate name')->value($name)->optional()
                    ->helper('Folder name under /etc/ssl/ariya-panel/. Defaults to the first hostname. An existing name is replaced.'),
                DynamicInput::select('validity', 'Valid for')->staticOptions(array_map(fn ($k, $v) => new SelectInputValue((string) $k, $v), array_keys($validity), $validity))
                    ->value('5475')->required()
                    ->helper('Trusted only behind the Cloudflare proxy (orange cloud), with the zone\'s SSL/TLS mode on Full or Full (strict). Uses the API token on Settings, which needs "Zone → SSL and Certificates → Edit".'),
            ]);
    }

    public function uploadForm(?string $name = null): DynamicForm
    {
        return DynamicForm::make(route('admin.certificates.upload'), '/certificates')
            ->title($name ? "Replace {$name}" : 'Paste a certificate')
            ->actionButton('Save certificate')
            ->addMany([
                DynamicInput::text('name', 'Certificate name')->value($name)->required()
                    ->helper('Folder name under /etc/ssl/ariya-panel/ — e.g. example.com. An existing name is replaced.')->colSpan(2),
                DynamicInput::textarea('certificate', 'Certificate (PEM)')->required()->placeholder("-----BEGIN CERTIFICATE-----\n…\n-----END CERTIFICATE-----")
                    ->helper('Cloudflare: SSL/TLS → Origin Server → Create Certificate, then copy "Origin Certificate". Another CA: the certificate followed by its intermediates.')->colSpan(2),
                DynamicInput::textarea('private_key', 'Private key (PEM)')->required()->placeholder("-----BEGIN PRIVATE KEY-----\n…\n-----END PRIVATE KEY-----")
                    ->helper('Cloudflare shows it only once, right after creating the certificate. Stored on the server, readable by root only; never shown again.')->colSpan(2),
            ]);
    }

    /**
     * A Cloudflare Origin CA certificate: the server makes the key and a CSR, Cloudflare
     * signs it, the server stores both under the panel's own certificate folder.
     */
    public function createOrigin(array $hostnames, ?string $name, int $validityDays): array
    {
        $name = $name ?: ltrim($hostnames[0], '*.');
        $cloudflare = app(Cloudflare::class);
        try {
            $csr = $this->helper->call('cert-csr', [], ['name' => $name, 'hostnames' => $hostnames]);
            $cert = $cloudflare->createOriginCertificate($csr['csr'], $csr['hostnames'], $validityDays);
            $result = $this->helper->call('cert-install', [], ['name' => $name, 'certificate' => $cert['certificate'], 'source' => 'cloudflare',
                'cloudflare_id' => $cert['id'], 'requested_validity' => $validityDays]);
        } catch (HelperException $e) {
            Activity::log('certificate.cloudflare', implode(', ', $hostnames), false, $e->getMessage());
            throw $e;
        } finally {
            Cache::forget('panel.certificates');
        }
        Activity::log('certificate.cloudflare', implode(', ', $hostnames), true, "certificate {$name}, Cloudflare id {$cert['id']}, expires {$cert['expires_on']}");

        return $result;
    }

    /** A certificate + key pasted in (from the Cloudflare dashboard, or any CA). */
    public function install(string $name, string $certificate, string $key): array
    {
        try {
            $result = $this->helper->call('cert-install', [], ['name' => $name, 'certificate' => $certificate, 'private_key' => $key, 'source' => 'uploaded']);
        } catch (HelperException $e) {
            Activity::log('certificate.upload', $name, false, $e->getMessage());
            throw $e;
        } finally {
            Cache::forget('panel.certificates');
        }
        Activity::log('certificate.upload', $name, true, implode(', ', $result['domains'] ?? []));

        return $result;
    }

    /** Serve a panel site over HTTPS with this certificate. */
    public function useForSite(string $name, Site $site): string
    {
        if ($site->isCustom()) {
            throw new HelperException("{$site->domain} has its own nginx config: point its ssl_certificate lines at this certificate's folder instead.");
        }
        $cert = $this->find($name);
        if (! $cert) {
            throw new HelperException("Certificate {$name} does not exist.");
        }
        if (! self::covers($cert['domains'], $site->hostnames())) {
            throw new HelperException("Certificate {$name} does not cover every name of {$site->domain} (" . implode(', ', $site->hostnames()) . ').');
        }
        $site->ssl = true;
        $site->cert_name = $name;
        try {
            $this->helper->call('site-apply', [], $site->helperPayload());
        } catch (HelperException $e) {
            Activity::log('site.ssl', $site->domain, false, $e->getMessage());
            throw $e;
        }
        $site->last_error = null;
        $site->save();
        Activity::log('site.ssl', $site->domain, true, "certificate {$name}");

        return "{$site->domain} now serves HTTPS with certificate {$name}.";
    }

    public function index(Request $request): LengthAwarePaginator
    {
        $rows = array_map(fn ($c) => CertificateTable::row($c), $this->all($request->boolean('fresh')));

        return ArrayTable::paginate($rows, (new CertificateTable)->build(), $request);
    }

    public function issue(array $domains, ?string $name = null, bool $staging = false): array
    {
        try {
            $result = $this->helper->call('cert-issue', [], [
                'domains' => array_values($domains),
                'cert_name' => $name,
                'email' => $this->settings->get('certbot_email'),
                'staging' => $staging,
            ], 240);
        } catch (HelperException $e) {
            Activity::log('certificate.issue', implode(', ', $domains), false, $e->getMessage());
            throw $e;
        } finally {
            Cache::forget('panel.certificates');
        }
        Activity::log('certificate.issue', implode(', ', $domains), true, $result['output'] ?? null);

        return $result;
    }

    public function renew(string $name, bool $force): string
    {
        try {
            $result = $this->helper->call('cert-renew', array_filter([$name, $force ? '--force' : null]), null, 240);
        } finally {
            Cache::forget('panel.certificates');
        }
        Activity::log('certificate.renew', $name, true, $result['output'] ?? null);

        return str_contains($result['output'] ?? '', 'not yet due') ? 'Not due for renewal yet.' : 'Certificate renewed.';
    }

    public function delete(string $name): void
    {
        if (Site::query()->where('ssl', true)->where(fn ($q) => $q->where('cert_name', $name)->orWhere(fn ($q) => $q->whereNull('cert_name')->where('domain', $name)))->exists()) {
            throw new HelperException('A site still uses this certificate. Turn SSL off on that site (or delete it) first.');
        }
        try {
            $this->helper->call('cert-delete', [$name]);
        } finally {
            Cache::forget('panel.certificates');
        }
        Activity::log('certificate.delete', $name);
    }
}
