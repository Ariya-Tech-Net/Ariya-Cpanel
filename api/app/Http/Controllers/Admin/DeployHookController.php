<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeployHook;
use App\Services\Activity;
use App\Services\DeployHooks;
use App\Services\DeployScripts;
use App\Services\HelperException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DeployHookController extends Controller
{
    /** Public: POST /api/hooks/deploy/{uuid} (GitHub, or another panel promoting). */
    public function receive(Request $request, string $uuid, DeployHooks $hooks): JsonResponse
    {
        $hook = DeployHook::query()->where('uuid', $uuid)->first();
        if (! $hook) {
            return response()->json(['ok' => false, 'message' => 'not found'], 404);
        }
        [$status, $body] = $hooks->receive($hook, $request);

        return response()->json($body, $status);
    }

    public function store(Request $request, DeployScripts $scripts): JsonResponse
    {
        $script = $scripts->find((string) $request->query('script')) ?? abort(404, 'No such deploy script.');
        $hook = DeployHook::query()->firstOrCreate(['script_id' => $script['id']], ['project' => $script['project'],
            'branch' => trim((string) config('panel.deploy_branches')) ?: $this->branch($script['dir'])]);
        Activity::log('hook.create', $hook->project);

        return response()->json(['message' => 'Hook ready. Add it to the GitHub repository as shown below.', 'redirect_to' => "/deploy-hooks/{$hook->id}"]);
    }

    public function update(Request $request, DeployHook $hook): JsonResponse
    {
        $data = $request->validate(['branch' => ['required', 'string', 'max:200', 'regex:/^\s*[A-Za-z0-9._\/-]+(\s*,\s*[A-Za-z0-9._\/-]+)*\s*$/'], 'enabled' => 'boolean',
            'promote_url' => ['nullable', 'url:https', 'max:500'], 'promote_secret' => 'nullable|string|max:200']);
        if (($data['promote_url'] ?? null) === $hook->url()) {
            return response()->json(['message' => 'That is this hook\'s own URL — use the other panel\'s.'], 422);
        }
        $hook->fill(['branch' => implode(',', array_map('trim', explode(',', $data['branch']))), 'enabled' => $request->boolean('enabled'), 'promote_url' => $data['promote_url'] ?? null]);
        if (! empty($data['promote_secret'])) {
            $hook->promote_secret = $data['promote_secret'];
        }
        if (! $hook->promote_url) {
            $hook->promote_secret = null;
        }
        $hook->save();
        Activity::log('hook.update', $hook->project, true, "branch {$hook->branch}" . ($hook->promote_url ? ', promotes to ' . parse_url($hook->promote_url, PHP_URL_HOST) : ''));

        return response()->json(['message' => 'Saved.', 'redirect_to' => "/deploy-hooks/{$hook->id}"]);
    }

    public function secret(DeployHook $hook): JsonResponse
    {
        $hook->forceFill(['secret' => Str::random(40)])->save();
        Activity::log('hook.secret', $hook->project);

        return response()->json(['message' => 'New secret made. Paste it into the GitHub webhook (and any panel that promotes to this one) — the old one no longer works.', 'redirect_to' => "/deploy-hooks/{$hook->id}"]);
    }

    public function run(DeployHook $hook, DeployHooks $hooks): JsonResponse
    {
        $r = $hooks->run($hook, 'manual', 'Deploy now from the panel');

        return response()->json(['message' => ucfirst($r['message']) . '.', 'redirect_to' => "/deploy-hooks/{$hook->id}"], $r['ok'] ? 200 : 422);
    }

    public function promote(DeployHook $hook, DeployHooks $hooks): JsonResponse
    {
        try {
            $msg = $hooks->promote($hook);
        } catch (HelperException|\Illuminate\Http\Client\ConnectionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => parse_url($hook->promote_url, PHP_URL_HOST) . ": {$msg}.", 'redirect_to' => "/deploy-hooks/{$hook->id}"]);
    }

    public function destroy(DeployHook $hook): JsonResponse
    {
        $hook->delete();
        Activity::log('hook.delete', $hook->project);

        return response()->json(['message' => 'Hook removed. Delete the webhook in GitHub too; its pushes are now refused.', 'redirect_to' => '/deploy-hooks']);
    }

    private function branch(string $dir): string
    {
        $p = new \Symfony\Component\Process\Process(['git', '-C', $dir, 'rev-parse', '--abbrev-ref', 'HEAD']);
        $p->run();
        $b = trim($p->getOutput());

        return $p->isSuccessful() && $b !== '' && $b !== 'HEAD' ? $b : 'main';
    }
}
