<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Activity;
use App\Services\Backups;
use App\Services\HelperException;
use App\Services\S3;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class BackupController extends Controller
{
    public function __construct(private readonly Backups $backups)
    {
    }

    public function run(Request $request): JsonResponse
    {
        $target = $request->query('target', $request->input('target'));
        if ($target !== null && ! collect($this->backups->targets())->contains('name', $target)) {
            return response()->json(['message' => 'Unknown project.'], 422);
        }
        try {
            $this->backups->start('manual', $target, null, $request->user()->id);
        } catch (HelperException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Backup started' . ($target ? " for {$target}" : '') . '. Refresh to follow it; Telegram gets the result.', 'redirect_to' => '/backups']);
    }

    public function restore(Request $request): JsonResponse
    {
        $file = (string) $request->query('file', $request->input('file'));
        $item = $this->backups->describe($file, 0, true);
        if (! preg_match('#^\d{4}-\d{2}-\d{2}_\d{4}/[A-Za-z0-9][A-Za-z0-9._-]+$#', $file) || $item['kind'] === 'other') {
            return response()->json(['message' => 'Not a backup archive.'], 422);
        }
        try {
            $this->backups->start('restore', null, $file, $request->user()->id);
        } catch (HelperException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        Activity::log('backup.restore-start', $file, true);

        return response()->json(['message' => 'Restore started: a safety backup first, then the restore. Refresh to follow it.', 'redirect_to' => '/backups']);
    }

    public function settings(Request $request, Settings $settings): JsonResponse
    {
        $data = $request->validate([
            'backup_enabled' => 'nullable|boolean',
            'backup_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'backup_keep_days' => 'required|integer|between:1,90',
            's3_endpoint' => ['nullable', 'string', 'max:255', 'regex:#^(https?://)?[A-Za-z0-9.-]+(:\d+)?/?$#'],
            's3_bucket' => ['nullable', 'required_with:s3_endpoint', 'string', 'max:63', 'regex:/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/'],
            's3_region' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/'],
            's3_prefix' => ['nullable', 'string', 'max:100', 'regex:#^[A-Za-z0-9._/-]*$#', 'not_regex:#\.\.#'],
            's3_key' => 'nullable|string|max:200',
            's3_secret' => 'nullable|string|max:200',
            's3_keep_days' => 'required|integer|between:1,3650',
            's3_remove' => 'nullable|boolean',
        ], ['backup_time.regex' => 'Use 24-hour HH:MM, e.g. 02:40.']);

        $before = array_map(fn ($k) => $settings->get($k), $keys = ['s3_endpoint', 's3_bucket', 's3_region', 's3_prefix', 's3_key', 's3_secret']);
        $settings->set('backup_enabled', ($data['backup_enabled'] ?? false) ? '1' : '0');
        $settings->set('backup_time', $data['backup_time']);
        $settings->set('backup_keep_days', (string) $data['backup_keep_days']);
        $settings->set('s3_keep_days', (string) $data['s3_keep_days']);
        if ($data['s3_remove'] ?? false) {
            foreach ($keys as $k) {
                $settings->set($k, null);
            }
            Cache::forget('panel.backup.remote');
            Activity::log('backup.settings', 'off-site storage', true, 'removed');

            return response()->json(['message' => 'Saved. Backups stay on this server only.', 'redirect_to' => '/backups']);
        }
        foreach (['s3_endpoint', 's3_bucket', 's3_region', 's3_prefix'] as $k) {
            $settings->set($k, filled($data[$k] ?? null) ? trim($data[$k]) : null);
        }
        foreach (['s3_key', 's3_secret'] as $k) {
            if (filled($data[$k] ?? null)) {
                $settings->set($k, trim($data[$k]));
            }
        }
        // Prove the storage works before relying on it at night.
        if ($s3 = S3::fromSettings()) {
            try {
                $probe = $this->backups->prefix() . '.panel-check';
                $tmp = tempnam(sys_get_temp_dir(), 'bk');
                file_put_contents($tmp, 'ok ' . now()->toIso8601String());
                $s3->put($probe, $tmp);
                $s3->delete($probe);
                @unlink($tmp);
            } catch (\Throwable $e) {
                foreach ($keys as $i => $k) {
                    $settings->set($k, $before[$i]);
                }
                throw ValidationException::withMessages(['s3_endpoint' => 'The storage did not accept a test file: ' . mb_substr($e->getMessage(), 0, 300)]);
            }
        } elseif (filled($data['s3_endpoint'] ?? null)) {
            throw ValidationException::withMessages(['s3_key' => 'Enter the access key ID and secret too.']);
        }
        Cache::forget('panel.backup.remote');
        Activity::log('backup.settings', 'backups', true, 'nightly ' . (($data['backup_enabled'] ?? false) ? 'at ' . $data['backup_time'] : 'off') . ', keep ' . $data['backup_keep_days'] . ' days'
            . (S3::fromSettings() ? ', off-site ' . $settings->get('s3_bucket') : ''));

        return response()->json(['message' => S3::fromSettings() ? 'Saved. A test file reached the storage, so tonight\'s backup will be copied there.' : 'Saved.', 'redirect_to' => '/backups']);
    }
}
