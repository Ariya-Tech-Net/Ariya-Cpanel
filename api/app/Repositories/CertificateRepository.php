<?php

namespace App\Repositories;

use App\Models\Site;
use App\Schemas\Certificates\CertificateTable;
use App\Services\Activity;
use App\Services\HelperException;
use App\Services\ServerHelper;
use App\Services\Settings;
use App\Support\ArrayTable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

/**
 * Let's Encrypt certificates, read live from certbot (cached briefly — `certbot
 * certificates` takes a few seconds and every page that shows SSL state asks).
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
