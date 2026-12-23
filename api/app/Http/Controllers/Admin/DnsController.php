<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Repositories\DnsRepository;
use App\Services\Cloudflare;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DnsController extends Controller
{
    public function __construct(private readonly DnsRepository $dns, private readonly Cloudflare $cloudflare)
    {
    }

    private function zone(string $zoneId): array
    {
        return $this->cloudflare->zone($zoneId) ?? abort(404, 'Zone not found.');
    }

    private function rules(): array
    {
        return [
            'type' => ['required', Rule::in(Cloudflare::TYPES)],
            'name' => 'required|string|max:253',
            'content' => 'required|string|max:4096',
            'priority' => 'nullable|integer|between:0,65535',
            'ttl' => 'nullable|integer|between:1,86400',
            'proxied' => 'nullable|boolean',
            'comment' => 'nullable|string|max:100',
        ];
    }

    public function zones(Request $request): JsonResponse
    {
        return response()->json(['zones' => $this->dns->zones($request)]);
    }

    public function records(Request $request, string $zone): JsonResponse
    {
        $this->zone($zone);

        return response()->json(['records' => $this->dns->records($zone, $request)]);
    }

    public function store(Request $request, string $zone): JsonResponse
    {
        $record = $this->dns->store($this->zone($zone), $request->validate($this->rules()));

        return response()->json(['message' => "{$record['type']} record {$record['name']} created.", 'id' => $record['id']]);
    }

    public function update(Request $request, string $zone, string $record): JsonResponse
    {
        $saved = $this->dns->update($this->zone($zone), $record, $request->validate($this->rules()));

        return response()->json(['message' => "{$saved['type']} record {$saved['name']} saved.", 'id' => $saved['id']]);
    }

    public function destroy(string $zone, string $record): JsonResponse
    {
        $this->dns->delete($this->zone($zone), $record);

        return response()->json(['message' => 'Record deleted.']);
    }
}
