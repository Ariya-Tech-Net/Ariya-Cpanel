<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Repositories\ProcessRepository;
use App\Services\Activity;
use App\Services\HelperException;
use App\Services\ServerHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Processes: signals, priority, strace install, stopping a database query. */
class ProcessController extends Controller
{
    public function __construct(private readonly ServerHelper $helper, private readonly ProcessRepository $processes)
    {
    }

    private function find(int $pid): ?array
    {
        try {
            return $this->helper->call('proc-show', [(string) $pid], null, 30)['process'];
        } catch (HelperException) {
            return null;
        }
    }

    public function signalForm(int $pid, string $start): JsonResponse
    {
        return response()->json(['data' => $this->processes->signalForm($pid, $start, $this->find($pid))]);
    }

    public function niceForm(int $pid, string $start): JsonResponse
    {
        return response()->json(['data' => $this->processes->niceForm($pid, $start, $this->find($pid))]);
    }

    public function signal(Request $request, int $pid, string $start): JsonResponse
    {
        $data = $request->validate(['signal' => ['required', 'string', 'in:' . implode(',', array_keys(ProcessRepository::SIGNALS))]]);
        $r = $this->helper->call('proc-signal', [(string) $pid, $start, $data['signal']], null, 30);
        Activity::log('process.' . strtolower($data['signal']), "{$r['comm']} (PID {$pid})");
        $what = ['TERM' => 'Asked %s to stop', 'KILL' => 'Killed %s', 'HUP' => 'Sent HUP to %s', 'STOP' => 'Paused %s', 'CONT' => 'Resumed %s'][$data['signal']];
        $message = sprintf($what, "{$r['comm']} (PID {$pid})") . '.';
        if (in_array($data['signal'], ['TERM', 'KILL'], true)) {
            $message .= $r['running'] ? ' It is still running: give it a moment, or Kill it.' : ' It has ended.';
        }

        return response()->json(['message' => $message]);
    }

    public function nice(Request $request, int $pid, string $start): JsonResponse
    {
        $data = $request->validate(['nice' => ['required', 'integer', 'between:0,19']]);
        $r = $this->helper->call('proc-nice', [(string) $pid, $start, (string) $data['nice']], null, 30);
        Activity::log('process.nice', "{$r['comm']} (PID {$pid})", true, 'nice ' . $data['nice']);

        return response()->json(['message' => "{$r['comm']} (PID {$pid}) now runs at priority {$data['nice']}."]);
    }

    public function installStrace(): JsonResponse
    {
        abort_unless(Cache::add('panel.strace.installing', true, 600), 409, 'strace is already being installed.');
        try {
            $this->helper->call('proc-trace', ['install'], null, 650);
        } finally {
            Cache::forget('panel.strace.installing');
        }
        Activity::log('package.install', 'strace');

        return response()->json(['message' => 'strace is installed. Trace the process again.']);
    }

    public function killQuery(string $id): JsonResponse
    {
        abort_unless(ctype_digit($id) && strlen($id) <= 12, 404);
        $this->helper->call('proc-sql-kill', [$id], null, 30);
        Activity::log('database.kill-query', "query {$id}");

        return response()->json(['message' => "Query {$id} was stopped. Its connection stays open; the app gets an error for that query."]);
    }
}
