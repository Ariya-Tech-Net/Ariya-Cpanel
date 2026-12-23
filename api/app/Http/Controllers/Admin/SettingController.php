<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Activity;
use App\Services\Cloudflare;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SettingController extends Controller
{
    public function update(Request $request, Settings $settings, Cloudflare $cloudflare): JsonResponse
    {
        $data = $request->validate([
            'cloudflare_token' => 'nullable|string|max:200',
            'cloudflare_remove' => 'nullable|boolean',
            'server_ip' => 'required|ipv4',
            'mail_host' => ['required', SiteController::DOMAIN],
            'certbot_email' => 'required|email',
            'dmarc_policy' => 'required|in:none,quarantine,reject',
        ]);

        foreach (['server_ip', 'mail_host', 'certbot_email', 'dmarc_policy'] as $key) {
            $settings->set($key, $data[$key]);
        }

        $note = '';
        if (! empty($data['cloudflare_remove'])) {
            $settings->set('cloudflare_token', null);
            $note = ' Cloudflare token removed.';
        } elseif (! empty($data['cloudflare_token'])) {
            $previous = $settings->get('cloudflare_token');
            $settings->set('cloudflare_token', trim($data['cloudflare_token']));
            Cache::forget('cf.zones');
            try {
                $status = $cloudflare->verifyToken();
                $zones = count($cloudflare->zones(true));
                $note = " Cloudflare token is {$status} and can see {$zones} zone(s).";
            } catch (\Throwable $e) {
                $settings->set('cloudflare_token', $previous);
                return response()->json(['message' => 'The Cloudflare token was rejected: ' . $e->getMessage(),
                    'errors' => ['cloudflare_token' => [$e->getMessage()]]], 422);
            }
        }
        Activity::log('settings.update', null, true, trim($note) ?: null);

        return response()->json(['message' => 'Settings saved.' . $note]);
    }
}
