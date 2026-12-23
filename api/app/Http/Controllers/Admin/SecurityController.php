<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Activity;
use App\Services\Telegram\Telegram;
use App\Services\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** "Your security": two-factor sign-in for the signed-in admin. */
class SecurityController extends Controller
{
    public function __construct(private readonly TwoFactor $twoFactor)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $admin = $request->user();

        return response()->json([
            'totp' => TwoFactor::totpOn($admin),
            'recovery_left' => $this->twoFactor->recoveryLeft($admin),
            'telegram_configured' => app(Telegram::class)->configured(),
            'telegram_linked' => (bool) $admin->telegram_chat_id,
            'telegram_name' => $admin->telegram_name,
            'telegram_approve' => (bool) $admin->telegram_approve,
            'enabled' => TwoFactor::enabled($admin),
        ]);
    }

    public function setup(Request $request): JsonResponse
    {
        $admin = $request->user();
        $secret = $this->twoFactor->newSecret();
        Cache::put("2fa.setup.{$admin->id}", $secret, now()->addMinutes(15));
        $uri = $this->twoFactor->uri($admin, $secret);

        return response()->json(['secret' => trim(chunk_split($secret, 4, ' ')), 'uri' => $uri, 'qr' => $this->twoFactor->qrSvg($uri)]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:12']);
        $admin = $request->user();
        $secret = Cache::get("2fa.setup.{$admin->id}");
        if (! $secret) {
            throw ValidationException::withMessages(['code' => 'The setup expired. Start again.']);
        }
        if (! $this->twoFactor->verify($admin, $data['code'], $secret)) {
            throw ValidationException::withMessages(['code' => 'That code is not right. Check the time on your phone and try the newest code.']);
        }
        Cache::forget("2fa.setup.{$admin->id}");
        $admin->forceFill(['two_factor_secret' => Crypt::encryptString($secret), 'two_factor_confirmed_at' => now()])->save();
        $codes = $this->twoFactor->newRecoveryCodes($admin);
        Activity::log('auth.2fa-on', $admin->email, true, 'authenticator app');

        return response()->json(['message' => 'Two-factor sign-in is on.', 'recovery_codes' => $codes]);
    }

    public function recovery(Request $request): JsonResponse
    {
        $admin = $this->withPassword($request);
        abort_unless(TwoFactor::totpOn($admin), 422, 'Set up the authenticator app first.');
        $codes = $this->twoFactor->newRecoveryCodes($admin);
        Activity::log('auth.2fa-recovery', $admin->email, true, 'new recovery codes');

        return response()->json(['message' => 'New recovery codes — the old ones no longer work.', 'recovery_codes' => $codes]);
    }

    public function disable(Request $request): JsonResponse
    {
        $admin = $this->withPassword($request);
        $admin->forceFill(['two_factor_secret' => null, 'two_factor_recovery' => null, 'two_factor_confirmed_at' => null])->save();
        Activity::log('auth.2fa-off', $admin->email, true, 'authenticator app removed');

        return response()->json(['message' => 'The authenticator app is no longer needed to sign in.']);
    }

    public function telegram(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        $admin = $request->user();
        if ($data['enabled'] && ! $admin->telegram_chat_id) {
            throw ValidationException::withMessages(['enabled' => 'Link your Telegram first (Settings → Telegram bot).']);
        }
        if (! $data['enabled']) {
            $this->withPassword($request);
        }
        $admin->forceFill(['telegram_approve' => $data['enabled']])->save();
        Activity::log($data['enabled'] ? 'auth.2fa-on' : 'auth.2fa-off', $admin->email, true, 'Telegram approval');

        return response()->json(['message' => $data['enabled'] ? 'Each sign-in now waits for your Approve on Telegram.' : 'Telegram approval is off.']);
    }

    private function withPassword(Request $request)
    {
        $request->validate(['password' => 'required|string']);
        $admin = $request->user();
        if (! Hash::check($request->input('password'), $admin->password)) {
            throw ValidationException::withMessages(['password' => 'That is not your password.']);
        }

        return $admin;
    }
}
