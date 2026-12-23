<?php

namespace App\Services;

use App\Models\Admin;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Two-factor sign-in: authenticator-app codes (TOTP, RFC 6238: SHA-1, 6 digits,
 * 30 s) with one-time recovery codes, or a tap on "Approve" in the admin's linked
 * Telegram chat.
 */
class TwoFactor
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function enabled(Admin $admin): bool
    {
        return self::totpOn($admin) || self::telegramOn($admin);
    }

    public static function totpOn(Admin $admin): bool
    {
        return $admin->two_factor_confirmed_at !== null && $admin->two_factor_secret;
    }

    public static function telegramOn(Admin $admin): bool
    {
        return $admin->telegram_approve && $admin->telegram_chat_id && app(Telegram\Telegram::class)->configured();
    }

    // ---- authenticator app -----------------------------------------------------------

    public function newSecret(): string
    {
        $bytes = random_bytes(20);
        $bits = '';
        foreach (str_split($bytes) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn ($c) => self::ALPHABET[bindec($c)], str_split($bits, 5)));
    }

    public function uri(Admin $admin, string $secret): string
    {
        $issuer = config('app.name', 'Ariya Panel') . ' (' . parse_url((string) config('panel.ui_url'), PHP_URL_HOST) . ')';

        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $admin->email) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&digits=6&period=30';
    }

    public function qrSvg(string $text): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd));

        return preg_replace('/^<\?xml[^>]*>\s*/', '', $writer->writeString($text));
    }

    /** The code for a moment (for tests and the setup screen check). */
    public function code(string $secret, ?int $time = null): string
    {
        $counter = intdiv($time ?? time(), 30);
        $key = $this->decode($secret);
        $hash = hash_hmac('sha1', pack('N2', 0, $counter), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Accepts the current code and its neighbours (clock drift), each only once. */
    public function verify(Admin $admin, string $code, ?string $secret = null): bool
    {
        $code = preg_replace('/\D/', '', $code);
        $secret ??= $admin->two_factor_secret ? Crypt::decryptString($admin->two_factor_secret) : null;
        if (! $secret || strlen($code) !== 6) {
            return false;
        }
        foreach ([0, -30, 30] as $drift) {
            $t = time() + $drift;
            if (hash_equals($this->code($secret, $t), $code)) {
                // A code someone watched you type cannot be replayed.
                return Cache::add("2fa.used.{$admin->id}." . intdiv($t, 30), true, 120);
            }
        }

        return false;
    }

    /** @return array<int, string> the plain codes, shown once */
    public function newRecoveryCodes(Admin $admin): array
    {
        $codes = array_map(fn () => strtolower(Str::random(5) . '-' . Str::random(5)), range(1, 8));
        $admin->forceFill(['two_factor_recovery' => Crypt::encryptString(json_encode(array_map(fn ($c) => Hash::make($c), $codes)))])->save();

        return $codes;
    }

    public function useRecoveryCode(Admin $admin, string $code): bool
    {
        $code = strtolower(trim($code));
        $hashes = $admin->two_factor_recovery ? json_decode(Crypt::decryptString($admin->two_factor_recovery), true) : [];
        foreach ($hashes as $i => $hash) {
            if (Hash::check($code, $hash)) {
                unset($hashes[$i]);
                $admin->forceFill(['two_factor_recovery' => Crypt::encryptString(json_encode(array_values($hashes)))])->save();

                return true;
            }
        }

        return false;
    }

    public function recoveryLeft(Admin $admin): int
    {
        return $admin->two_factor_recovery ? count(json_decode(Crypt::decryptString($admin->two_factor_recovery), true)) : 0;
    }

    // ---- sign-in challenges ----------------------------------------------------------

    public function challenge(Admin $admin, string $ip, string $agent): string
    {
        $token = Str::random(40);
        Cache::put("2fa.challenge.{$token}", ['admin' => $admin->id, 'ip' => $ip, 'agent' => $agent, 'status' => 'pending', 'attempts' => 0], now()->addMinutes(5));
        if (self::telegramOn($admin)) {
            try {
                app(Telegram\Telegram::class)->send($admin->telegram_chat_id,
                    '🔐 <b>Sign-in request</b> for ' . e($admin->email) . "\nfrom <code>" . e($ip) . "</code>\n" . e(mb_substr($agent, 0, 120))
                    . "\n\nWas this you? If not, deny it and change your password.",
                    [[['text' => '✅ Approve', 'callback_data' => '2fa:y:' . $token], ['text' => '⛔ Deny', 'callback_data' => '2fa:n:' . $token]]]);
            } catch (\Throwable) {
                // the authenticator code still works
            }
        }

        return $token;
    }

    public function get(string $token): ?array
    {
        return Cache::get("2fa.challenge.{$token}");
    }

    public function put(string $token, array $challenge): void
    {
        Cache::put("2fa.challenge.{$token}", $challenge, now()->addMinutes(5));
    }

    public function forget(string $token): void
    {
        Cache::forget("2fa.challenge.{$token}");
    }

    private function decode(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $c) {
            $i = strpos(self::ALPHABET, $c);
            if ($i !== false) {
                $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
            }
        }

        return implode('', array_map(fn ($b) => chr(bindec($b)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
    }
}
