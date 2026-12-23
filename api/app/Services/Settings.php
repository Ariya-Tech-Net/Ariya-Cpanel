<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Panel settings saved from the Settings screen, falling back to config/panel.php.
 *
 * Secrets (the Cloudflare token) are stored with Laravel's encrypter (APP_KEY), so
 * a database dump alone does not hand anyone the DNS of every domain.
 */
class Settings
{
    public const SECRET = ['cloudflare_token', 'telegram_token', 's3_key', 's3_secret'];

    public const DEFAULTS = [
        'server_ip' => 'panel.server_ip',
        'mail_host' => 'panel.mail_host',
        'certbot_email' => 'panel.certbot_email',
        'dmarc_policy' => 'panel.dmarc_policy',
    ];

    public function get(string $key, mixed $default = null): mixed
    {
        $all = Cache::rememberForever('panel.settings', fn () => Setting::query()->pluck('value', 'key')->all());
        $value = $all[$key] ?? null;

        if ($value !== null && $value !== '' && in_array($key, self::SECRET, true)) {
            try {
                return Crypt::decryptString($value);
            } catch (\Throwable) {
                return null; // APP_KEY changed: the secret is unreadable, ask for it again
            }
        }

        if ($value === null || $value === '') {
            return isset(self::DEFAULTS[$key]) ? config(self::DEFAULTS[$key]) : $default;
        }

        return $value;
    }

    public function set(string $key, ?string $value): void
    {
        if ($value !== null && $value !== '' && in_array($key, self::SECRET, true)) {
            $value = Crypt::encryptString($value);
        }

        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget('panel.settings');
    }

    public function has(string $key): bool
    {
        return filled($this->get($key));
    }
}
