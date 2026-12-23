<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Repositories\SiteRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SiteController extends Controller
{
    public const DOMAIN = 'regex:/^(?=.{1,253}$)(?:(?!-)[a-z0-9-]{1,63}(?<!-)\.)+[a-z]{2,63}$/';

    public function __construct(private readonly SiteRepository $sites)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['sites' => $this->sites->index($request)]);
    }

    private function rules(?Site $site = null): array
    {
        if ($site?->isCustom()) {
            return [
                'project_id' => 'nullable|integer|exists:projects,id',
                'nginx_config' => 'required|string|max:200000',
                'enabled' => 'nullable|boolean',
                'notes' => 'nullable|string|max:2000',
                'monitor' => 'nullable|boolean',
            ];
        }

        return [
            'project_id' => 'nullable|integer|exists:projects,id',
            'aliases' => 'nullable|array|max:20',
            'aliases.*' => ['string', self::DOMAIN],
            'type' => ['required', Rule::in(Site::CREATABLE_TYPES)],
            'proxy_port' => 'nullable|required_if:type,proxy|integer|between:1024,65535',
            'spa' => 'nullable|boolean',
            'force_https' => 'nullable|boolean',
            'max_body_mb' => 'required|integer|between:1,2048',
            'enabled' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
            'monitor' => 'nullable|boolean',
            'web_dir' => ['nullable', 'string', 'max:100', 'regex:#^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*){0,3}$#', 'not_regex:#(^|/)\.\.(/|$)#'],
            'git_url' => ['nullable', 'string', 'max:500', 'regex:#^(https://\S+|ssh://\S+|[A-Za-z0-9._-]+@[A-Za-z0-9.-]+:[A-Za-z0-9._~/-]+)$#'],
            'git_branch' => ['nullable', 'string', 'max:100', 'regex:#^[A-Za-z0-9._/][A-Za-z0-9._/-]*$#', 'not_regex:#\.\.#'],
        ];
    }

    private function normalize(Request $request): void
    {
        $request->merge([
            'project_id' => $request->input('project_id') ?: null,
            'web_dir' => trim((string) $request->input('web_dir'), " /") ?: null,
            'git_url' => trim((string) $request->input('git_url')) ?: null,
            'git_branch' => trim((string) $request->input('git_branch')) ?: null,
            'domain' => strtolower(trim((string) $request->input('domain'), " \t\n\r./")),
            'aliases' => array_values(array_filter(array_map(fn ($a) => strtolower(trim((string) $a, " ./")), (array) $request->input('aliases', [])))),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalize($request);
        $data = $request->validate($this->rules() + [
            'domain' => ['required', 'string', self::DOMAIN, 'unique:sites,domain'],
            'create_dns' => 'nullable|boolean',
            'issue_ssl' => 'nullable|boolean',
            'create_mail_domain' => 'nullable|boolean',
        ]);

        $result = $this->sites->store($data);

        return response()->json([
            'message' => implode(' ', $result['report']),
            'id' => $result['site']->id,
            'redirect_to' => "/sites/{$result['site']->id}/show",
        ]);
    }

    public function update(Request $request, Site $site): JsonResponse
    {
        $this->normalize($request);
        $hadSsl = $site->ssl;
        $site = $this->sites->update($site, $request->validate($this->rules($site)));
        $message = 'Site saved and nginx reloaded.';
        if ($hadSsl && ! $site->ssl) {
            $message .= ' HTTPS was switched off because the certificate does not cover the new aliases — use "Issue SSL" to expand it.';
        }

        return response()->json(['message' => $message, 'id' => $site->id, 'redirect_to' => "/sites/{$site->id}/show"]);
    }

    public function destroy(Request $request, Site $site): JsonResponse
    {
        $released = $this->sites->destroy($site, $request->boolean('purge'));

        return response()->json(['message' => $released
            ? "The panel no longer manages {$site->domain}. Its nginx config (with your edits) is back at {$released}."
            : "Site removed. Its files were kept in {$site->documentRoot()}."]);
    }

    public function ssl(Site $site): JsonResponse
    {
        $message = $this->sites->secure($site);

        return response()->json(['message' => $message], str_starts_with($message, 'SSL was not') ? 422 : 200);
    }

    public function dns(Site $site): JsonResponse
    {
        return response()->json(['message' => $this->sites->pointDns($site)]);
    }

    public function git(Site $site): JsonResponse
    {
        return response()->json(['message' => $this->sites->git($site)]);
    }

    public function toggle(Site $site): JsonResponse
    {
        $site = $this->sites->toggle($site);

        return response()->json(['message' => $site->enabled ? 'Site enabled.' : 'Site disabled — nginx no longer serves it.']);
    }
}
