<?php

namespace Database\Seeders;

use App\Models\Admin;
use Illuminate\Database\Seeder;
use AriyaTech\DynamicUI\Support\PlatformSettings;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * The first admin: PANEL_ADMIN_EMAIL / PANEL_ADMIN_PASSWORD from .env, or a
     * random password printed once. Safe to re-run — an existing admin is kept.
     */
    public function run(): void
    {
        $email = env('PANEL_ADMIN_EMAIL', 'admin@example.com');
        if (! Admin::query()->where('email', $email)->exists()) {
            $password = env('PANEL_ADMIN_PASSWORD') ?: Str::password(16, symbols: false);
            Admin::query()->create(['name' => 'Administrator', 'email' => $email, 'password' => $password]);
            $this->command?->info("Admin created: {$email} / " . (env('PANEL_ADMIN_PASSWORD') ? '(from PANEL_ADMIN_PASSWORD)' : $password));
        }

        // Brand + the server-status card on the home screen (dynamic-ui platform settings).
        if (PlatformSettings::get('dashboard.server_status') === null) {
            PlatformSettings::put('dashboard.server_status', true);
        }
    }
}
