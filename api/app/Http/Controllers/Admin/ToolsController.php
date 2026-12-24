<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Repositories\ToolsRepository;
use App\Services\Activity;
use App\Services\Artisan;
use App\Services\Cloudflare;
use App\Services\CronTab;
use App\Services\DotEnv;
use App\Services\HelperException;
use App\Services\Pm2;
use App\Services\ServerHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ToolsController extends Controller
{
    private function fail(\Throwable $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage()], 422);
    }

    private function ok(string $message, string $to): JsonResponse
    {
        return response()->json(['message' => $message, 'redirect_to' => $to]);
    }

    // ---- cron ----
    public function cronStore(Request $request, CronTab $cron): JsonResponse
    {
        $data = $request->validate(['preset' => 'required|string', 'schedule' => 'nullable|string|max:100', 'command' => 'required|string|max:1000', 'track' => 'boolean']);
        $schedule = $data['preset'] === 'custom' ? trim((string) ($data['schedule'] ?? '')) : $data['preset'];
        if (! CronTab::validSchedule($schedule)) {
            return response()->json(['message' => 'That schedule is not valid.', 'errors' => ['schedule' => ['Use five fields (minute hour day month weekday), e.g. 15 2 * * 1-5, or @daily.']]], 422);
        }
        if (preg_match('/[\r\n]/', $data['command'])) {
            return response()->json(['message' => 'The command must be one line.'], 422);
        }
        try {
            $cron->add($schedule, trim($data['command']), $request->boolean('track', true));
        } catch (HelperException $e) {
            return $this->fail($e);
        }

        return $this->ok('Cron job added: ' . CronTab::human($schedule) . '.', '/cron');
    }

    public function cronToggle(string $key, CronTab $cron): JsonResponse
    {
        try {
            $job = $cron->toggle($key);
        } catch (HelperException $e) {
            return $this->fail($e);
        }

        return $this->ok($job['enabled'] ? 'Paused — the line stays in the crontab, commented out.' : 'Resumed.', '/cron');
    }

    public function cronTrack(string $key, CronTab $cron): JsonResponse
    {
        try {
            $cron->track($key);
        } catch (HelperException $e) {
            return $this->fail($e);
        }

        return $this->ok('Tracking it: after its next run the page shows the result and output, and cron no longer mails it.', '/cron');
    }

    public function cronDestroy(string $key, CronTab $cron): JsonResponse
    {
        try {
            $cron->remove($key);
        } catch (HelperException $e) {
            return $this->fail($e);
        }

        return $this->ok('Cron job deleted.', '/cron');
    }

    public function cronMail(Request $request, CronTab $cron): JsonResponse
    {
        try {
            $cron->setMail($request->boolean('off'));
        } catch (HelperException $e) {
            return $this->fail($e);
        }

        return $this->ok($request->boolean('off') ? 'Cron mail is off (MAILTO="").' : 'Cron mails job output again.', '/cron');
    }

    // ---- disk ----
    public function diskRefresh(): JsonResponse
    {
        if (cache('panel.disk.running')) {
            return $this->ok('Already measuring.', '/disk');
        }
        cache()->put('panel.disk.running', true, 900);
        try {
            Artisan::queueLike(['panel:disk']);
        } catch (\Throwable $e) {
            cache()->forget('panel.disk.running');

            return $this->fail($e);
        }

        return $this->ok('Measuring in the background — a minute or two. Refresh to see it.', '/disk');
    }

    // ---- logs ----
    public function logSearch(Request $request): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.log(\.1)?$/'], 'q' => 'required|string|max:200']);

        return response()->json(['redirect_to' => '/logs/' . $data['file'] . '?q=' . urlencode(trim($data['q']))]);
    }

    // ---- .env ----
    public function envUpdate(Request $request, ServerHelper $helper): JsonResponse
    {
        $file = (string) $request->input('file');
        try {
            $current = $helper->call('env-read', [$file]);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        $lines = DotEnv::parse($current['content']);
        $pairs = collect($lines)->where('type', 'pair')->unique('key')->values();
        $keys = json_decode((string) $request->input('keys'), true);
        if ($keys !== $pairs->pluck('key')->all()) {
            return response()->json(['message' => 'The file changed since you opened it — open it again.'], 409);
        }
        $set = [];
        foreach ($pairs as $i => $p) {
            $new = $request->input("v{$i}");
            if (DotEnv::secret($p['key'])) {
                if ($new !== null && $new !== '') {
                    $set[$p['key']] = (string) $new;
                }
            } elseif ((string) $new !== $p['value']) {
                $set[$p['key']] = (string) ($new ?? '');
            }
        }
        foreach (preg_split('/\r?\n/', (string) $request->input('add')) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (! preg_match('/^\s*([A-Za-z_][A-Za-z0-9_.]*)\s*=(.*)$/', $line, $m)) {
                return response()->json(['message' => "Not KEY=value: {$line}"], 422);
            }
            $set[$m[1]] = trim($m[2]);
        }
        foreach (preg_split('/[\s,]+/', (string) $request->input('remove'), -1, PREG_SPLIT_NO_EMPTY) as $key) {
            $set[$key] = null;
        }
        if (! $set) {
            return $this->ok('Nothing changed.', '/env/view?file=' . urlencode($current['path']));
        }
        try {
            $r = $helper->call('env-write', [], ['path' => $current['path'], 'content' => DotEnv::build($lines, $set)]);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('env.save', $current['path'], true, 'changed: ' . implode(', ', array_keys($set)) . " (copy {$r['backup']})");

        return $this->ok('Saved ' . count($set) . ' change(s): ' . implode(', ', array_keys($set)) . '. The old file is kept as a version.'
            . ' A Laravel app with cached config needs "php artisan config:cache" (or a redeploy) to see it.', '/env/view?file=' . urlencode($current['path']));
    }

    public function envRestore(Request $request, ServerHelper $helper): JsonResponse
    {
        try {
            $r = $helper->call('env-restore', [], ['path' => (string) $request->query('file'), 'version' => (string) $request->query('version')]);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('env.restore', $r['path'], true, "restored {$r['restored']} (copy {$r['backup']})");

        return $this->ok("Restored the version from {$r['restored']}. The file it replaced is kept too.", '/env/view?file=' . urlencode($r['path']));
    }

    // ---- queue workers ----
    public function workerStore(Request $request, Pm2 $pm2, ToolsRepository $tools): JsonResponse
    {
        $data = $request->validate(['dir' => 'required|string', 'queue' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9_\-,:.]*$/'], 'tries' => 'required|integer|min:1|max:50']);
        if (! in_array($data['dir'], $tools->laravelApps(), true)) {
            return response()->json(['message' => 'Pick one of the Laravel apps in the list.'], 422);
        }
        $base = Str::slug(basename(dirname($data['dir'])) . '-' . basename($data['dir']));
        $name = $base . '-queue' . ($data['queue'] ? '-' . Str::slug(strtok($data['queue'], ',')) : '');
        $taken = collect($pm2->list())->pluck('name');
        for ($n = 2; $taken->contains($name); $n++) {
            $name = preg_replace('/-\d+$/', '', $name) . "-{$n}";
        }
        try {
            $pm2->startWorker($data['dir'], $name, $data['queue'] ?: null, (int) $data['tries']);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('worker.start', $name, true, $data['dir']);

        return $this->ok("Worker {$name} started. pm2 restarts it if it stops, and after a reboot. Restart it after each deploy so it runs the new code.", '/queue-workers');
    }

    public function workerDestroy(int $id, Pm2 $pm2): JsonResponse
    {
        try {
            $app = $pm2->deleteWorker($id);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('worker.delete', $app['name'], true, '');

        return $this->ok("Worker {$app['name']} stopped and removed.", '/queue-workers');
    }

    // ---- Cloudflare purge ----
    public function purgeSite(Site $site, Cloudflare $cf): JsonResponse
    {
        try {
            $hosts = array_values(array_unique([$site->domain, ...($site->aliases ?? [])]));
            $zone = $cf->zoneFor($site->domain) ?? throw new HelperException("{$site->domain} is not in a zone of the connected Cloudflare account.");
            $cf->purge($zone['id'], $hosts);
        } catch (HelperException|\Illuminate\Http\Client\ConnectionException $e) {
            return $this->fail($e);
        }

        return $this->ok('Cloudflare cache purged for ' . implode(', ', $hosts) . '. Visitors get fresh files on their next request.', "/sites/{$site->id}/show");
    }

    public function purgeZone(string $zone, Cloudflare $cf): JsonResponse
    {
        try {
            $z = $cf->zone($zone) ?? throw new HelperException('No such zone.');
            $cf->purge($z['id']);
        } catch (HelperException|\Illuminate\Http\Client\ConnectionException $e) {
            return $this->fail($e);
        }

        return $this->ok("Everything cached for {$z['name']} was purged.", "/dns/{$zone}");
    }
}
