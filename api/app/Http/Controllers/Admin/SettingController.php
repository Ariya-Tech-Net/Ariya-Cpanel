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
            'telegram_token' => ['nullable', 'string', 'max:100', 'regex:/^\d{5,15}:[A-Za-z0-9_-]{30,60}$/'],
            'telegram_remove' => 'nullable|boolean',
            'server_ip' => 'required|ipv4',
            'mail_host' => [config('panel.mail') ? 'required' : 'nullable', SiteController::DOMAIN],
            'certbot_email' => 'required|email',
            'dmarc_policy' => 'required|in:none,quarantine,reject',
            'mail_enabled' => 'nullable|boolean',
        ]);

        foreach (['server_ip', 'mail_host', 'certbot_email', 'dmarc_policy'] as $key) {
            if (isset($data[$key])) {
                $settings->set($key, $data[$key]);
            }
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
        // The Telegram bot: check the token and point its webhook at this panel.
        $tg = app(\App\Services\Telegram\Telegram::class);
        if (! empty($data['telegram_remove'])) {
            $tg->disconnect();
            $note .= ' Telegram bot disconnected.';
        } elseif (! empty($data['telegram_token'])) {
            $previous = $settings->get('telegram_token');
            $settings->set('telegram_token', trim($data['telegram_token']));
            try {
                $bot = $tg->connect();
                $note .= " Telegram bot @{$bot} connected — link your chat on Settings → Telegram bot.";
            } catch (\Throwable $e) {
                $settings->set('telegram_token', $previous);

                return response()->json(['message' => 'The Telegram token was rejected: ' . $e->getMessage(),
                    'errors' => ['telegram_token' => [$e->getMessage()]]], 422);
            }
        }

        // The mail service switch runs in the background (Roundcube is removed or
        // reinstalled); Email → Email domains shows its progress.
        $webmail = app(\App\Services\Webmail::class);
        $current = config('panel.mail') ? $webmail->mailOn() : null;
        if (config('panel.mail') && $request->has('mail_enabled') && $current !== null && $request->boolean('mail_enabled') !== $current) {
            try {
                $webmail->start(false, $request->user()?->id, $request->boolean('mail_enabled') ? 'on' : 'off');
                $settings->set('mail_enabled', $request->boolean('mail_enabled') ? '1' : '0');
                $note .= $request->boolean('mail_enabled')
                    ? ' Turning the mail service on in the background — follow it on Email → Email domains.'
                    : ' Turning the mail service off in the background (mail and databases are kept) — follow it on Email → Email domains.';
            } catch (\App\Services\HelperException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }
        Activity::log('settings.update', null, true, trim($note) ?: null);

        return response()->json(['message' => 'Settings saved.' . $note]);
    }
}
