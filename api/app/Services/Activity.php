<?php

namespace App\Services;

use App\Models\ActivityLog;

class Activity
{
    public static function log(string $action, ?string $subject = null, bool $success = true, ?string $details = null): void
    {
        ActivityLog::query()->create([
            'admin_id' => auth('sanctum')->id(),
            'action' => $action,
            'subject' => $subject,
            'success' => $success,
            'details' => $details ? mb_substr($details, 0, 8000) : null,
            'ip' => request()->ip(),
        ]);
    }
}
