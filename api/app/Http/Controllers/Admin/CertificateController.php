<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Repositories\CertificateRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    public function __construct(private readonly CertificateRepository $certificates)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['certificates' => $this->certificates->index($request)]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['domains' => array_values(array_filter(array_map(
            fn ($d) => strtolower(trim((string) $d, " ./")), (array) $request->input('domains', []))))]);
        $data = $request->validate([
            'domains' => 'required|array|min:1|max:50',
            'domains.*' => ['string', 'regex:/^(\*\.)?(?:(?!-)[a-z0-9-]{1,63}(?<!-)\.)+[a-z]{2,63}$/'],
            'cert_name' => ['nullable', 'string', 'regex:/^[a-z0-9][a-z0-9.-]{0,200}$/'],
            'staging' => 'nullable|boolean',
        ]);
        if (collect($data['domains'])->contains(fn ($d) => str_starts_with($d, '*.'))) {
            return response()->json(['message' => 'Wildcard certificates need DNS validation, which this panel does not do. List each name instead.'], 422);
        }

        $result = $this->certificates->issue($data['domains'], $data['cert_name'] ?? null, (bool) ($data['staging'] ?? false));

        return response()->json(['message' => "Certificate {$result['cert_name']} issued for " . implode(', ', $result['domains']) . '.']);
    }

    public function renew(Request $request, string $name): JsonResponse
    {
        return response()->json(['message' => $this->certificates->renew($name, $request->boolean('force'))]);
    }

    public function destroy(string $name): JsonResponse
    {
        $this->certificates->delete($name);

        return response()->json(['message' => "Certificate {$name} deleted."]);
    }
}
