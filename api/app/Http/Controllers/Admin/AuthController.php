<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\TwoFactor;
use App\Pages\PanelSidebar;
use App\Services\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $key = 'login:' . strtolower($data['email']) . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'Too many attempts. Try again in ' . RateLimiter::availableIn($key) . ' seconds.']);
        }

        $admin = Admin::query()->where('email', $data['email'])->first();
        if (! $admin || ! Hash::check($data['password'], $admin->password)) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        RateLimiter::clear($key);

        // Two-factor: the password alone opens nothing; the sign-in waits for a code
        // or a tap on "Approve" in the admin's Telegram chat.
        if (TwoFactor::enabled($admin)) {
            $challenge = app(TwoFactor::class)->challenge($admin, (string) $request->ip(), (string) $request->userAgent());

            return response()->json(['two_factor' => true, 'challenge' => $challenge, 'methods' => array_values(array_filter([
                TwoFactor::totpOn($admin) ? 'totp' : null,
                TwoFactor::totpOn($admin) ? 'recovery' : null,
                TwoFactor::telegramOn($admin) ? 'telegram' : null,
            ]))]);
        }

        return $this->complete($admin, $request);
    }

    /** Second step: a code, a recovery code, or (no code) "has Telegram approved it yet?". */
    public function twoFactor(Request $request, TwoFactor $twoFactor): JsonResponse
    {
        $data = $request->validate(['challenge' => 'required|string|max:80', 'code' => 'nullable|string|max:40']);
        $challenge = $twoFactor->get($data['challenge']);
        $admin = $challenge ? Admin::query()->find($challenge['admin']) : null;
        if (! $admin) {
            throw ValidationException::withMessages(['code' => 'This sign-in expired. Enter your password again.']);
        }

        if (filled($data['code'] ?? null)) {
            $code = trim($data['code']);
            $ok = (TwoFactor::totpOn($admin) && $twoFactor->verify($admin, $code))
                || (TwoFactor::totpOn($admin) && str_contains($code, '-') && $twoFactor->useRecoveryCode($admin, $code));
            if (! $ok) {
                $challenge['attempts']++;
                $challenge['attempts'] >= 5 ? $twoFactor->forget($data['challenge']) : $twoFactor->put($data['challenge'], $challenge);
                Activity::log('auth.2fa-failed', $admin->email, false, "wrong code from {$request->ip()}");
                throw ValidationException::withMessages(['code' => $challenge['attempts'] >= 5 ? 'Too many wrong codes. Enter your password again.' : 'That code is not right. Try the newest one.']);
            }
            if (str_contains($code, '-')) {
                Activity::log('auth.recovery-code', $admin->email, true, $twoFactor->recoveryLeft($admin) . ' recovery codes left');
            }
        } elseif ($challenge['status'] === 'denied') {
            $twoFactor->forget($data['challenge']);
            throw ValidationException::withMessages(['code' => 'The sign-in was denied on Telegram.']);
        } elseif ($challenge['status'] !== 'approved') {
            return response()->json(['pending' => true], 202);
        }

        $twoFactor->forget($data['challenge']);

        return $this->complete($admin, $request);
    }

    private function complete(Admin $admin, Request $request): JsonResponse
    {
        $admin->forceFill(['last_login_at' => now()])->save();
        $token = $admin->createToken('panel', ['*'], now()->addMinutes(config('panel.token_ttl')))->plainTextToken;
        auth('sanctum')->setUser($admin);
        Activity::log('auth.login', $admin->email, true, TwoFactor::enabled($admin) ? 'with two-factor' : null);
        // Every sign-in is announced on Telegram: a login nobody expected is worth knowing about at once.
        $ip = $request->ip();
        $agent = mb_substr((string) $request->userAgent(), 0, 120);
        dispatch(fn () => app(\App\Services\Telegram\Telegram::class)->notifyAdmins('🔑 <b>' . e($admin->name) . '</b> signed in to the panel from <code>'
            . e($ip) . '</code>' . (TwoFactor::enabled($admin) ? ' (two-factor)' : ' — <b>without two-factor</b>') . "\n" . e($agent)))->afterResponse();

        return response()->json(['token' => $token, 'admin' => $this->profile($admin)]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    /** The session: who is signed in, and the nav they get (§9.6). */
    public function session(Request $request): JsonResponse
    {
        return response()->json([
            'admin' => $this->profile($request->user()),
            'sidebar' => PanelSidebar::make()->toArray(),
        ]);
    }

    private function profile(Admin $admin): array
    {
        return ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email];
    }
}
