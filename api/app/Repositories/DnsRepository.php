<?php

namespace App\Repositories;

use App\Schemas\Dns\RecordForm;
use App\Schemas\Dns\RecordTable;
use App\Schemas\Dns\ZoneTable;
use App\Services\Activity;
use App\Services\Cloudflare;
use App\Support\ArrayTable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class DnsRepository
{
    public function __construct(private readonly Cloudflare $cloudflare)
    {
    }

    public function zones(Request $request): LengthAwarePaginator
    {
        $rows = array_map(fn ($z) => ZoneTable::row($z), $this->cloudflare->zones($request->boolean('fresh')));

        return ArrayTable::paginate($rows, (new ZoneTable)->build(), $request);
    }

    public function records(string $zoneId, Request $request): LengthAwarePaginator
    {
        $rows = array_map(fn ($r) => RecordTable::row($zoneId, $r), $this->cloudflare->records($zoneId));

        return ArrayTable::paginate($rows, (new RecordTable($zoneId))->build(), $request);
    }

    public function form(array $zone, ?array $record = null)
    {
        return (new RecordForm($zone))->build($record);
    }

    /** The Cloudflare payload from a validated form submission. */
    public function payload(array $zone, array $data): array
    {
        $name = trim($data['name']);
        if ($name === '@' || $name === '') {
            $name = $zone['name'];
        } elseif (! str_ends_with(strtolower($name), strtolower($zone['name']))) {
            $name .= '.' . $zone['name'];
        }

        $payload = [
            'type' => $data['type'],
            'name' => strtolower($name),
            'content' => trim($data['content']),
            'ttl' => (int) ($data['ttl'] ?? 1) ?: 1,
            'comment' => $data['comment'] ?? null,
        ];
        if (in_array($data['type'], ['A', 'AAAA', 'CNAME'], true)) {
            $payload['proxied'] = (bool) ($data['proxied'] ?? false);
        }
        if ($data['type'] === 'MX') {
            $payload['priority'] = (int) ($data['priority'] ?? 10);
        }

        return $payload;
    }

    public function store(array $zone, array $data): array
    {
        $record = $this->cloudflare->createRecord($zone['id'], $this->payload($zone, $data));
        Activity::log('dns.create', "{$record['type']} {$record['name']}", true, $record['content']);

        return $record;
    }

    public function update(array $zone, string $recordId, array $data): array
    {
        $record = $this->cloudflare->updateRecord($zone['id'], $recordId, $this->payload($zone, $data));
        Activity::log('dns.update', "{$record['type']} {$record['name']}", true, $record['content']);

        return $record;
    }

    public function delete(array $zone, string $recordId): void
    {
        $record = $this->cloudflare->record($zone['id'], $recordId);
        $this->cloudflare->deleteRecord($zone['id'], $recordId);
        Activity::log('dns.delete', "{$record['type']} {$record['name']}", true, $record['content']);
    }
}
