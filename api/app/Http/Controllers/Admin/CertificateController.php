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

    /** A Cloudflare Origin CA certificate for proxied names (wildcards allowed). */
    public function cloudflare(Request $request): JsonResponse
    {
        $request->merge(['hostnames' => array_values(array_filter(array_map(
            fn ($d) => strtolower(trim((string) $d, " ./")), (array) $request->input('hostnames', [])))),
            'name' => strtolower(trim((string) $request->input('name'))) ?: null]);
        $data = $request->validate([
            'hostnames' => 'required|array|min:1|max:50',
            'hostnames.*' => ['string', 'regex:/^(\*\.)?(?:(?!-)[a-z0-9-]{1,63}(?<!-)\.)+[a-z]{2,63}$/'],
            'name' => ['nullable', 'string', 'regex:/^[a-z0-9][a-z0-9.-]{0,200}$/', 'not_regex:/\.\./'],
            'validity' => ['required', 'integer', 'in:' . implode(',', \App\Services\Cloudflare::ORIGIN_VALIDITY)],
        ]);
        if (! app(\App\Services\Cloudflare::class)->configured()) {
            return response()->json(['message' => 'Cloudflare is not connected. Add an API token (with "Zone → SSL and Certificates → Edit") on the Settings screen.'], 422);
        }
        $result = $this->certificates->createOrigin($data['hostnames'], $data['name'] ?? null, (int) $data['validity']);

        return response()->json(['message' => "Cloudflare origin certificate {$result['name']} saved for " . implode(', ', $result['domains'] ?? $data['hostnames']) . '.',
            'redirect_to' => '/certificates/' . $result['name']]);
    }

    /** A certificate and key pasted in (Cloudflare dashboard, or any other CA). */
    public function upload(Request $request): JsonResponse
    {
        $request->merge(['name' => strtolower(trim((string) $request->input('name')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9.-]{0,200}$/', 'not_regex:/\.\./'],
            'certificate' => 'required|string|max:65536',
            'private_key' => 'required|string|max:16384',
        ]);
        $result = $this->certificates->install($data['name'], $data['certificate'], $data['private_key']);

        return response()->json(['message' => "Certificate {$result['name']} saved for " . implode(', ', $result['domains'] ?? []) . '.',
            'redirect_to' => '/certificates/' . $result['name']]);
    }

    /** Serve a panel site with this certificate. */
    public function use(Request $request, string $name): JsonResponse
    {
        $site = \App\Models\Site::query()->findOrFail($request->integer('site'));

        return response()->json(['message' => $this->certificates->useForSite($name, $site)]);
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
