<?php

namespace App\Http\Controllers;

use App\Services\Settings;
use App\Services\Telegram\Bot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Telegram → panel. Only requests carrying the secret set with setWebhook are handled. */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, Settings $settings): JsonResponse
    {
        $secret = (string) $settings->get('telegram_secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            abort(403);
        }
        $update = $request->all();
        // Answer Telegram at once (it retries slow webhooks); the work runs after the response.
        dispatch(fn () => app(Bot::class)->handle($update))->afterResponse();

        return response()->json(['ok' => true]);
    }
}
