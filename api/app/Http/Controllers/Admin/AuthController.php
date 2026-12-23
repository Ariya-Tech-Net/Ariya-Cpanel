<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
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
        $admin->forceFill(['last_login_at' => now()])->save();
        $token = $admin->createToken('panel', ['*'], now()->addMinutes(config('panel.token_ttl')))->plainTextToken;
        auth('sanctum')->setUser($admin);
        Activity::log('auth.login', $admin->email);
        // Every sign-in is announced on Telegram: a login nobody expected is worth knowing about at once.
        $ip = $request->ip();
        $agent = mb_substr((string) $request->userAgent(), 0, 120);
        dispatch(fn () => app(\App\Services\Telegram\Telegram::class)->notifyAdmins('🔑 <b>' . e($admin->name) . '</b> signed in to the panel from <code>'
            . e($ip) . '</code>' . "\n" . e($agent)))->afterResponse();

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
