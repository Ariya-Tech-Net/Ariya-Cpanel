<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Activity;
use App\Services\Telegram\Alerts;
use App\Services\Telegram\Telegram;
use App\Services\Telegram\TelegramException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelegramController extends Controller
{
    public function __construct(private readonly Telegram $tg)
    {
    }

    public function test(Request $request): JsonResponse
    {
        $admin = $request->user();
        if (! $admin?->telegram_chat_id) {
            return response()->json(['message' => 'Link your Telegram first (the blue button on this page).'], 422);
        }
        try {
            $this->tg->send($admin->telegram_chat_id, '👋 Test from the panel at ' . Telegram::e(config('panel.ui_url')) . '. Send /menu to start.');
        } catch (TelegramException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Sent — check Telegram.']);
    }

    public function reconnect(): JsonResponse
    {
        try {
            $bot = $this->tg->connect();
        } catch (TelegramException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        Activity::log('telegram.connect', '@' . $bot);

        return response()->json(['message' => "@{$bot} is connected to this panel.", 'redirect_to' => '/telegram']);
    }

    public function alerts(Alerts $alerts): JsonResponse
    {
        $sent = $alerts->run();

        return response()->json(['message' => $sent ? count($sent) . ' alert(s) sent: ' . implode(' · ', array_map(fn ($s) => mb_substr($s, 0, 80), $sent))
            : 'All quiet — nothing to alert about right now.', 'redirect_to' => '/telegram']);
    }

    public function unlink(Admin $admin): JsonResponse
    {
        $chat = $admin->telegram_chat_id;
        $admin->forceFill(['telegram_chat_id' => null, 'telegram_name' => null, 'telegram_linked_at' => null])->save();
        Activity::log('telegram.unlink', $admin->email, true, "chat {$chat}");
        if ($chat) {
            try {
                $this->tg->send($chat, '👋 This chat was unlinked from the panel and can no longer control it.');
            } catch (TelegramException) {
            }
        }

        return response()->json(['message' => "{$admin->name}'s Telegram is unlinked.", 'redirect_to' => '/telegram']);
    }
}
