<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Cloudflare DNS (v4 API). The domains on this server are on Cloudflare — the
 * local PowerDNS serves no zones — so DNS records are managed there.
 *
 * Needs an API token with Zone:Read + DNS:Edit, saved on the Settings screen.
 */
class Cloudflare
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS'];

    public function __construct(private readonly Settings $settings)
    {
    }

    public function configured(): bool
    {
        return $this->settings->has('cloudflare_token');
    }

    private function http(): PendingRequest
    {
        $token = $this->settings->get('cloudflare_token');
        if (! $token) {
            throw new HelperException('Cloudflare is not connected. Add an API token on the Settings screen.');
        }

        return Http::baseUrl('https://api.cloudflare.com/client/v4/')
            ->withToken($token)
            ->acceptJson()
            ->timeout(20);
    }

    /** Purge the edge cache: some hostnames, or the whole zone. Needs the Zone → Cache Purge permission. */
    public function purge(string $zoneId, ?array $hosts = null): void
    {
        try {
            $this->send('POST', "zones/{$zoneId}/purge_cache", $hosts ? ['hosts' => array_values($hosts)] : ['purge_everything' => true]);
        } catch (HelperException $e) {
            if (str_contains($e->getMessage(), 'Authentication') || str_contains($e->getMessage(), '10000')) {
                throw new HelperException($e->getMessage() . ' — the API token needs the "Zone → Cache Purge" permission (edit it at dash.cloudflare.com → My Profile → API Tokens).');
            }
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function send(string $method, string $uri, array $data = []): array
    {
        $started = hrtime(true);
        $response = $this->http()->send($method, $uri, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        $body = $response->json() ?? [];
        if ($method !== 'GET') {
            Activity::trace("cloudflare {$method} {$uri}", $response->successful() && ($body['success'] ?? false),
                json_encode(['sent' => $data, 'status' => $response->status(), 'errors' => $body['errors'] ?? [], 'result' => $body['result'] ?? null],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), (int) ((hrtime(true) - $started) / 1e6));
        }

        if (! $response->successful() || ! ($body['success'] ?? false)) {
            $errors = collect($body['errors'] ?? [])->pluck('message')->filter()->implode('; ');
            throw new HelperException('Cloudflare: ' . ($errors ?: 'HTTP ' . $response->status()));
        }

        return $body;
    }

    /** Validity choices Cloudflare's Origin CA accepts, in days. */
    public const ORIGIN_VALIDITY = [7, 30, 90, 365, 730, 1095, 5475];

    /**
     * A Cloudflare Origin CA certificate for a CSR (the key stays on the server).
     * Trusted by Cloudflare's edge only: for proxied (orange-cloud) names, with the
     * zone's SSL mode on Full or Full (strict). Needs Zone → SSL and Certificates → Edit.
     *
     * @return array{id: string, certificate: string, hostnames: array<int, string>, expires_on: string}
     */
    public function createOriginCertificate(string $csr, array $hostnames, int $validityDays): array
    {
        try {
            $result = $this->send('POST', 'certificates', [
                'csr' => $csr,
                'hostnames' => array_values($hostnames),
                'request_type' => 'origin-rsa',
                'requested_validity' => $validityDays,
            ])['result'];
        } catch (HelperException $e) {
            if (preg_match('/Authentication|10000|1016|permission|Unauthorized/i', $e->getMessage())) {
                throw new HelperException($e->getMessage() . ' — the API token needs the "Zone → SSL and Certificates → Edit" permission for these zones (edit it at dash.cloudflare.com → My Profile → API Tokens).');
            }
            throw $e;
        }

        return [
            'id' => (string) ($result['id'] ?? ''),
            'certificate' => (string) ($result['certificate'] ?? ''),
            'hostnames' => $result['hostnames'] ?? $hostnames,
            'expires_on' => (string) ($result['expires_on'] ?? ''),
        ];
    }

    public function verifyToken(): string
    {
        $body = $this->send('GET', 'user/tokens/verify');

        return (string) ($body['result']['status'] ?? 'unknown');
    }

    /** @return array<int, array{id: string, name: string, status: string, plan: ?string}> */
    public function zones(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('cf.zones');
        }

        return Cache::remember('cf.zones', 300, function () {
            $zones = [];
            $page = 1;
            do {
                $body = $this->send('GET', 'zones', ['per_page' => 50, 'page' => $page]);
                foreach ($body['result'] as $z) {
                    $zones[] = [
                        'id' => $z['id'],
                        'name' => $z['name'],
                        'status' => $z['status'],
                        'plan' => $z['plan']['name'] ?? null,
                        'name_servers' => $z['name_servers'] ?? [],
                    ];
                }
                $pages = $body['result_info']['total_pages'] ?? 1;
            } while ($page++ < $pages);

            return $zones;
        });
    }

    public function zone(string $id): ?array
    {
        return collect($this->zones())->firstWhere('id', $id);
    }

    /** The zone a hostname belongs to: the longest zone name it ends with. */
    public function zoneFor(string $hostname): ?array
    {
        $hostname = strtolower(rtrim($hostname, '.'));

        return collect($this->zones())
            ->filter(fn ($z) => $hostname === $z['name'] || str_ends_with($hostname, '.' . $z['name']))
            ->sortByDesc(fn ($z) => strlen($z['name']))
            ->first();
    }

    /** @return array<int, array<string, mixed>> */
    public function records(string $zoneId): array
    {
        $records = [];
        $page = 1;
        do {
            $body = $this->send('GET', "zones/{$zoneId}/dns_records", ['per_page' => 500, 'page' => $page]);
            array_push($records, ...$body['result']);
            $pages = $body['result_info']['total_pages'] ?? 1;
        } while ($page++ < $pages);

        return $records;
    }

    public function record(string $zoneId, string $recordId): array
    {
        return $this->send('GET', "zones/{$zoneId}/dns_records/{$recordId}")['result'];
    }

    public function createRecord(string $zoneId, array $record): array
    {
        return $this->send('POST', "zones/{$zoneId}/dns_records", $record)['result'];
    }

    public function updateRecord(string $zoneId, string $recordId, array $record): array
    {
        return $this->send('PUT', "zones/{$zoneId}/dns_records/{$recordId}", $record)['result'];
    }

    public function deleteRecord(string $zoneId, string $recordId): void
    {
        $this->send('DELETE', "zones/{$zoneId}/dns_records/{$recordId}");
    }

    /**
     * Create the record, or update the one already there for the same name+type.
     * For TXT records only one whose content starts with the same tag (`v=spf1`,
     * `v=DMARC1`) is replaced, so an unrelated verification TXT on the apex survives.
     */
    public function upsert(string $zoneId, array $record, ?string $matchPrefix = null): string
    {
        $existing = collect($this->records($zoneId))
            ->filter(fn ($r) => $r['type'] === $record['type'] && strtolower($r['name']) === strtolower($record['name']))
            ->filter(fn ($r) => $matchPrefix === null || str_starts_with(trim($r['content'], '"'), $matchPrefix))
            ->first();

        if ($existing) {
            $this->updateRecord($zoneId, $existing['id'], $record);

            return 'updated';
        }

        $this->createRecord($zoneId, $record);

        return 'created';
    }
}
