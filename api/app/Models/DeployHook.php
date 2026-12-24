<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DeployHook extends Model
{
    protected $fillable = ['script_id', 'project', 'branch', 'enabled', 'promote_url', 'promote_secret'];

    protected $hidden = ['secret', 'promote_secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'promote_secret' => 'encrypted', 'enabled' => 'boolean', 'pending' => 'boolean', 'last_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (DeployHook $h) {
            $h->uuid ??= (string) Str::uuid();
            $h->secret ??= Str::random(40);
        });
    }

    public function url(): string
    {
        return rtrim((string) config('app.url'), '/') . '/api/hooks/deploy/' . $this->uuid;
    }

    public function note(string $event, string $status, ?string $message = null, ?string $commit = null): void
    {
        $this->forceFill(['last_at' => now(), 'last_event' => $event, 'last_status' => $status, 'last_message' => $message ? mb_substr($message, 0, 250) : null,
            'last_commit' => $commit ?? $this->last_commit])->save();
    }
}
