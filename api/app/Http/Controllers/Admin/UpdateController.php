<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Activity;
use App\Services\Settings;
use App\Services\Updater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Updates: the banner on every page and the Updates screen. */
class UpdateController extends Controller
{
    public function __construct(private readonly Updater $updater, private readonly Settings $settings)
    {
    }

    public function status(): JsonResponse
    {
        $state = $this->updater->state();

        return response()->json([
            'installed' => $this->updater->installed(),
            'check' => $this->updater->check(),
            'state' => $state,
            'auto_update' => $this->settings->get('auto_update', '1') === '1',
            'log' => $state['status'] === 'running' ? $this->updater->logTail(12) : [],
        ]);
    }

    public function check(): JsonResponse
    {
        $c = $this->updater->check(true);

        return response()->json(['message' => $c['error']
            ?? ($c['available'] ? "Version {$c['version']} is available ({$c['behind']} change(s))." : 'The panel is up to date.')]);
    }

    public function start(Request $request): JsonResponse
    {
        $this->updater->start($request->user()?->id);
        Activity::log('panel.update.start', config('panel.version') . ' → ' . ($this->updater->check()['version'] ?? '?'));

        return response()->json(['message' => 'Updating in the background. The panel reloads itself for a few seconds at the end; the result appears in the Activity log.',
            'redirect_to' => '/updates']);
    }

    public function auto(): JsonResponse
    {
        $on = $this->settings->get('auto_update', '1') !== '1';
        $this->settings->set('auto_update', $on ? '1' : '0');
        Activity::log('panel.auto-update.' . ($on ? 'on' : 'off'));

        return response()->json(['message' => $on
            ? 'Automatic updates are on: new versions install every night at 04:23 (server time).'
            : 'Automatic updates are off. You will still be told when a new version is out.']);
    }
}
