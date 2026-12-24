<?php

namespace App\Services;

use App\Models\DeployHook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

/**
 * Push-to-deploy: GitHub (or any sender holding the secret) POSTs to /api/hooks/deploy/{uuid}
 * with an X-Hub-Signature-256 HMAC of the body. A push to the hook's branch runs the project's
 * all.sh; while another build runs, the push waits and panel:deploy-hooks starts it later.
 * Promotion is the same request sent by another panel (X-Ariya-Event: promote).
 */
class DeployHooks
{
    public function __construct(private readonly DeployScripts $scripts)
    {
    }

    public static function sign(string $secret, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    /** The hook's branches: "main,master" → ['main', 'master']. */
    public static function branches(DeployHook $hook): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $hook->branch))));
    }

    /** @return array{0: int, 1: array<string, mixed>} status and JSON body */
    public function receive(DeployHook $hook, Request $request): array
    {
        $body = $request->getContent();
        $gitlab = $request->hasHeader('X-Gitlab-Event');
        $ok = $gitlab
            // GitLab sends the secret itself in X-Gitlab-Token (over HTTPS).
            ? hash_equals($hook->secret, (string) $request->header('X-Gitlab-Token'))
            : ($sig = (string) $request->header('X-Hub-Signature-256')) !== '' && hash_equals(self::sign($hook->secret, $body), $sig);
        if (! $ok) {
            $hook->note('push', 'refused', $gitlab ? 'Wrong secret token — check it in the GitLab webhook.' : 'Bad or missing signature — check the secret in the GitHub webhook.');

            return [401, ['ok' => false, 'message' => 'bad signature']];
        }
        $event = $request->header('X-Ariya-Event') === 'promote' ? 'promote'
            : ($gitlab ? ($request->header('X-Gitlab-Event') === 'Push Hook' ? 'push' : 'other') : (string) $request->header('X-GitHub-Event', 'push'));
        $data = json_decode($body, true) ?: [];
        if ($event === 'ping') {
            $hook->note('ping', 'ok', 'GitHub connected the webhook.');

            return [200, ['ok' => true, 'message' => 'pong']];
        }
        if (! $hook->enabled) {
            $hook->note($event, 'ignored', 'The hook is paused in the panel.');

            return [200, ['ok' => true, 'message' => 'paused']];
        }
        $commit = null;
        $message = null;
        if ($event === 'push') {
            $ref = (string) ($data['ref'] ?? '');
            $repo = $data['project']['path_with_namespace'] ?? $data['repository']['full_name'] ?? null;
            if (! in_array(preg_replace('#^refs/heads/#', '', $ref), self::branches($hook), true) || ! str_starts_with($ref, 'refs/heads/')) {
                $hook->note('push', 'ignored', "Push to {$ref}" . ($repo ? " of {$repo}" : '') . ', not ' . implode(' or ', self::branches($hook)) . '.');

                return [200, ['ok' => true, 'message' => 'ignored: not ' . implode('/', self::branches($hook))]];
            }
            $commit = substr((string) ($data['checkout_sha'] ?? $data['after'] ?? ''), 0, 40) ?: null;
            if ($commit === '0000000000000000000000000000000000000000') {
                $hook->note('push', 'ignored', "Branch {$ref} was deleted.");

                return [200, ['ok' => true, 'message' => 'ignored: branch deleted']];
            }
            $last = $data['head_commit']['message'] ?? (is_array($data['commits'] ?? null) && $data['commits'] ? end($data['commits'])['message'] ?? '' : '');
            $message = trim(strtok((string) $last, "\n")) ?: null;
            $by = $data['pusher']['name'] ?? $data['user_name'] ?? null;
            $message = trim(($repo ? basename($repo) . ': ' : '') . ($message ?? 'push') . ($by ? " — {$by}" : ''));
        } elseif ($event === 'promote') {
            $commit = substr((string) ($data['commit'] ?? ''), 0, 40) ?: null;
            $message = 'Promoted from ' . mb_substr((string) ($data['from'] ?? 'another panel'), 0, 100);
        } else {
            return [200, ['ok' => true, 'message' => "ignored event {$event}"]];
        }

        return [202, $this->run($hook, $event, $message, $commit)];
    }

    /** @return array<string, mixed> */
    public function run(DeployHook $hook, string $event, ?string $message = null, ?string $commit = null): array
    {
        if (! $this->scripts->find($hook->script_id)) {
            $hook->note($event, 'refused', 'The all.sh script is gone.');

            return ['ok' => false, 'message' => 'script not found'];
        }
        try {
            $this->scripts->start([$hook->script_id], null);
            $hook->forceFill(['pending' => false])->save();
            $hook->note($event, 'started', $message, $commit);
            Activity::log('hook.' . $event, $hook->project, true, (string) $message);
            $this->tell($hook, '🚀 <b>' . e($hook->project) . '</b> deploying on <b>' . e(self::host()) . '</b> (' . (['promote' => 'promotion', 'push' => 'push', 'manual' => 'Deploy now'][$event] ?? $event) . ')'
                . ($message ? "\n" . e($message) : '') . ($commit ? "\n<code>" . substr($commit, 0, 8) . '</code>' : ''));

            return ['ok' => true, 'message' => 'deploy started', 'project' => $hook->project];
        } catch (HelperException $e) {
            $hook->forceFill(['pending' => true])->save();
            $hook->note($event, 'queued', 'Another build is running — it starts right after.', $commit);
            $this->tell($hook, '⏳ <b>' . e($hook->project) . '</b> on <b>' . e(self::host()) . '</b>: push received, waiting for the build that is running now.');

            return ['ok' => true, 'message' => 'queued: another build is running'];
        }
    }

    /** Start pushes that arrived while another build ran (every minute). */
    public function runPending(): int
    {
        $n = 0;
        foreach (DeployHook::query()->where('pending', true)->where('enabled', true)->get() as $hook) {
            if ($this->scripts->state()['running']) {
                break;
            }
            $this->run($hook, $hook->last_event ?: 'push', $hook->last_message, $hook->last_commit);
            $n++;
        }

        return $n;
    }

    /** Ask the other panel (prod) to deploy this project. */
    public function promote(DeployHook $hook): string
    {
        if (! $hook->promote_url || ! $hook->promote_secret) {
            throw new HelperException('Set the target panel\'s hook URL and secret first (Edit).');
        }
        $commit = $this->head($hook);
        $body = json_encode(['commit' => $commit, 'from' => parse_url((string) config('app.url'), PHP_URL_HOST), 'project' => $hook->project]);
        if (config('panel.helper.mode') === 'fake') {
            $status = 202;
            $reply = ['message' => 'deploy started'];
        } else {
            $r = Http::timeout(20)->withHeaders(['X-Ariya-Event' => 'promote', 'X-Hub-Signature-256' => self::sign($hook->promote_secret, $body), 'Content-Type' => 'application/json'])
                ->withBody($body, 'application/json')->post($hook->promote_url);
            $status = $r->status();
            $reply = $r->json() ?? [];
        }
        Activity::log('hook.promote-send', $hook->project, $status < 300, "{$status} " . json_encode($reply));
        if ($status >= 300) {
            throw new HelperException("The other panel answered {$status}: " . ($reply['message'] ?? 'error') . ($status === 401 ? ' — the secret does not match.' : ''));
        }

        return (string) ($reply['message'] ?? 'accepted') . ($commit ? ' (this server is on ' . substr($commit, 0, 7) . ')' : '');
    }

    public function head(DeployHook $hook): ?string
    {
        return $this->repos($hook)[0]['commit'] ?? null;
    }

    /**
     * The git checkouts this hook's all.sh deploys: the project folder itself, or (as with
     * project/api + project/nuxt) its sub-folders. Remote URLs lose any user:token@ part.
     *
     * @return list<array{folder: string, repo: string, branch: string, commit: string}>
     */
    public function repos(DeployHook $hook): array
    {
        if (config('panel.helper.mode') === 'fake') {
            return [['folder' => 'api', 'repo' => 'demo-company/crm-api', 'branch' => 'main', 'commit' => 'a41c9e2f0b7d3c18e5f6a9b2c4d7e8f1a2b3c4d5'],
                ['folder' => 'nuxt', 'repo' => 'demo-company/crm-web', 'branch' => 'master', 'commit' => '7c2e91d04b5a6f38e1d2c3b4a5968778695a4b3c']];
        }
        $dir = $this->scripts->find($hook->script_id)['dir'] ?? null;
        if (! $dir) {
            return [];
        }
        $git = function (string $d, array $args): string {
            $p = new Process(array_merge(['git', '-C', $d], $args));
            $p->setTimeout(10);
            $p->run();

            return $p->isSuccessful() ? trim($p->getOutput()) : '';
        };
        $dirs = is_dir("{$dir}/.git") ? [$dir] : array_values(array_filter(glob("{$dir}/*", GLOB_ONLYDIR) ?: [], fn ($d) => is_dir("{$d}/.git")));
        $out = [];
        foreach ($dirs as $d) {
            $url = $git($d, ['remote', 'get-url', 'origin']);
            $repo = preg_replace(['#^[a-z+]+://[^/@]*@#i', '#^[^@/]+@([^:]+):#', '#^[a-z+]+://#i', '#\.git$#'], ['', '$1/', '', ''], $url);
            $out[] = ['folder' => $d === $dir ? '.' : basename($d), 'repo' => $repo ?: '(no remote)',
                'branch' => $git($d, ['rev-parse', '--abbrev-ref', 'HEAD']), 'commit' => $git($d, ['rev-parse', 'HEAD'])];
        }

        return $out;
    }

    public static function host(): string
    {
        return (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: gethostname());
    }

    private function tell(DeployHook $hook, string $html): void
    {
        try {
            app(Telegram\Telegram::class)->notifyAdmins($html);
        } catch (\Throwable) {
        }
    }
}
