<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Repositories\HealthRepository;
use App\Services\Activity;
use App\Services\AppErrors;
use App\Services\Artisan;
use App\Services\Backups;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Alert limits, app error alerts, system package updates, backup restore tests. */
class HealthController extends Controller
{
    private function ok(string $message, ?string $to = null): JsonResponse
    {
        return response()->json(array_filter(['message' => $message, 'redirect_to' => $to]));
    }

    public function alerts(Request $request, Settings $settings): JsonResponse
    {
        $data = $request->validate([
            'alert_cpu' => ['required', 'integer', 'between:20,100'], 'alert_mem' => ['required', 'integer', 'between:20,100'],
            'alert_disk' => ['required', 'integer', 'between:20,99'], 'alert_minutes' => ['required', 'integer', 'between:2,120'],
        ]);
        foreach ($data as $k => $v) {
            $settings->set($k, (string) $v);
        }
        Activity::log('settings.alerts', 'Alert limits');

        return $this->ok('Alert limits saved.', '/metrics');
    }

    public function errorsToggle(Settings $settings): JsonResponse
    {
        $off = $settings->get('error_alerts') !== '0';
        $settings->set('error_alerts', $off ? '0' : '1');

        return $this->ok($off ? 'App errors are still listed here, but no longer sent to Telegram.' : 'New app errors go to Telegram again.', '/app-errors');
    }

    public function errorsMute(Request $request, AppErrors $errors): JsonResponse
    {
        $app = (string) $request->query('app');
        if (! in_array($app, app(\App\Repositories\ToolsRepository::class)->laravelApps(), true)) {
            return response()->json(['message' => 'Unknown app.'], 422);
        }
        $mute = ! in_array($app, $errors->muted(), true);
        $errors->setMuted($app, $mute);

        return $this->ok(AppErrors::label($app) . ($mute ? ' is muted: its errors are listed, not sent.' : ' sends its errors to Telegram again.'), '/app-errors');
    }

    public function errorsDestroy(int $id): JsonResponse
    {
        DB::table('app_errors')->where('id', $id)->delete();

        return $this->ok('Removed. If it happens again it comes back as new.', '/app-errors');
    }

    public function errorsClear(): JsonResponse
    {
        DB::table('app_errors')->delete();

        return $this->ok('The list is empty.', '/app-errors');
    }

    public function apt(Request $request, string $action): JsonResponse
    {
        if ($job = cache('panel.apt.job')) {
            return response()->json(['message' => "Wait for the job that is running: {$job}."], 422);
        }
        $label = ['refresh' => 'Checking for updates', 'security' => 'Installing security updates', 'all' => 'Installing all updates'][$action];
        cache()->put('panel.apt.job', $label, 3600);
        try {
            Artisan::queueLike('panel:apt', ['--action' => $action] + array_filter(['--by' => $request->user()?->id]));
        } catch (\Throwable $e) {
            cache()->forget('panel.apt.job');

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->ok("{$label}… Refresh in a minute; Telegram tells you when it is done.", '/packages');
    }

    public function verify(Request $request, Backups $backups): JsonResponse
    {
        $file = (string) $request->query('file', '');
        if ($file !== '' && ! preg_match('#^\d{4}-\d{2}-\d{2}_\d{4}/[A-Za-z0-9][A-Za-z0-9._-]+$#', $file)) {
            return response()->json(['message' => 'Unknown backup file.'], 422);
        }
        if (cache('panel.verify.job')) {
            return response()->json(['message' => 'A restore test is running already.'], 422);
        }
        cache()->put('panel.verify.job', $file ?: 'latest', 7200);
        Artisan::queueLike('panel:backup-verify', array_filter(['--file' => $file, '--by' => $request->user()?->id]));

        return $this->ok(($file ? 'Testing ' . basename($file) : 'Testing the latest backup of every project')
            . ' in a throwaway database. Refresh in a minute; Telegram tells you the result.', '/backups');
    }
}
