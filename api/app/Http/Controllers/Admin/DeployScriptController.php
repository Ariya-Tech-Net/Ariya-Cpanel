<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Activity;
use App\Services\DeployScripts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Run the projects' all.sh deploy scripts (one at a time, in the background). */
class DeployScriptController extends Controller
{
    public function __construct(private readonly DeployScripts $scripts)
    {
    }

    public function run(Request $request, string $id): JsonResponse
    {
        $script = $this->scripts->find($id) ?? abort(404, 'No such deploy script.');
        $this->scripts->start([$id], $request->user()?->id);
        Activity::log('script.start', $script['project']);

        return response()->json(['message' => "Running {$script['project']}/all.sh in the background. Open its log to follow it.",
            'redirect_to' => "/deploy-scripts/{$id}"]);
    }

    public function runAll(Request $request): JsonResponse
    {
        $all = \App\Repositories\ProjectRepository::withoutCovered($this->scripts->list());
        abort_if(! $all, 422, 'No all.sh scripts were found.');
        $this->scripts->start(array_column($all, 'id'), $request->user()?->id);
        Activity::log('script.start-all', count($all) . ' scripts');

        return response()->json(['message' => 'Running ' . count($all) . ' deploy scripts one after another. Each result appears here and in the Activity log.',
            'redirect_to' => '/deploy-scripts']);
    }
}
