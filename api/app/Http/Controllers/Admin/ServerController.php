<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Repositories\ServerRepository;
use App\Repositories\SiteRepository;
use App\Services\HelperException;
use App\Services\NginxInventory;
use App\Services\Pm2;
use App\Services\Activity;
use App\Services\ServerHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ServerController extends Controller
{
    /** Mirrors SERVICE_ACTIONS in server/cpanel-helper. */
    public const ACTIONS = [
        'nginx' => 'reload', 'php8.2-fpm' => 'reload', 'postfix' => 'reload', 'dovecot' => 'reload',
        'opendkim' => 'restart', 'redis-server' => 'restart', 'fail2ban' => 'reload', 'mariadb' => 'restart',
    ];

    public function __construct(private readonly ServerRepository $server, private readonly ServerHelper $helper)
    {
    }

    public function status(): JsonResponse
    {
        return response()->json($this->server->liveStatus());
    }

    public function serverSites(Request $request): JsonResponse
    {
        return response()->json(['sites' => $this->server->serverSites($request)]);
    }

    public function activity(Request $request): JsonResponse
    {
        return response()->json(['activity' => $this->server->activity($request)]);
    }

    /** Move one hand-written vhost under the panel. */
    public function import(string $file, SiteRepository $sites): JsonResponse
    {
        $site = $sites->adopt($file);

        return response()->json([
            'message' => "Imported {$file} as {$site->domain}. Its config was moved unchanged; manage it under Sites.",
            'redirect_to' => "/sites/{$site->id}/show",
        ]);
    }

    /** "Import all": every plain site vhost, one by one. A refusal skips that file only. */
    public function importAll(SiteRepository $sites, NginxInventory $inventory): JsonResponse
    {
        $done = [];
        $failed = [];
        foreach ($inventory->unmanaged() as $row) {
            if (! $row['importable']) {
                continue;
            }
            try {
                $done[] = $sites->adopt($row['file'])->domain;
            } catch (HelperException $e) {
                $failed[] = $row['file'] . ': ' . mb_substr($e->getMessage(), 0, 200);
            }
        }

        $message = count($done) . ' site(s) imported' . ($done ? ': ' . implode(', ', $done) : '') . '.';
        if ($failed) {
            $message .= ' Not imported — ' . implode('; ', $failed);
        }

        return response()->json(['message' => $message, 'redirect_to' => '/sites'], $done || ! $failed ? 200 : 422);
    }

    public function pm2(int $id, string $action, Pm2 $pm2): JsonResponse
    {
        $app = $pm2->action($id, $action);
        Activity::log('pm2.' . $action, $app['name']);
        $past = ['restart' => 'Restarted', 'reload' => 'Reloaded', 'stop' => 'Stopped', 'start' => 'Started'][$action];

        return response()->json(['message' => "{$past} {$app['name']}."]);
    }

    public function restart(string $service): JsonResponse
    {
        abort_unless(isset(self::ACTIONS[$service]) && ! \App\Repositories\ServerRepository::hiddenService($service), 404);
        $result = $this->helper->call('service', [$service]);
        Cache::forget('panel.status');
        Activity::log('service.' . self::ACTIONS[$service], $service, true, $result['state'] ?? null);

        return response()->json(['message' => ucfirst(self::ACTIONS[$service]) . "ed {$service} — now {$result['state']}."]);
    }

    public function queueFlush(): JsonResponse
    {
        $this->helper->call('mail-queue-action', ['flush']);
        Activity::log('mail.queue.flush');

        return response()->json(['message' => 'Postfix is retrying every queued message.']);
    }

    public function queuePurge(): JsonResponse
    {
        $this->helper->call('mail-queue-action', ['delete-all']);
        Activity::log('mail.queue.purge');

        return response()->json(['message' => 'The mail queue was emptied.']);
    }

    public function queueDelete(string $id): JsonResponse
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{5,20}$/', $id), 404);
        $this->helper->call('mail-queue-action', ['delete', $id]);
        Activity::log('mail.queue.delete', $id);

        return response()->json(['message' => "Message {$id} deleted."]);
    }
}
