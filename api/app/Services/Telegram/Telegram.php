<?php

namespace App\Services\Telegram;

use App\Models\Admin;
use App\Services\Settings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The Telegram Bot API, for the panel's admin bot.
 *
 * The bot token is a panel secret (encrypted in Settings). Telegram calls the API
 * at /api/telegram/webhook with a random secret header, so only Telegram can
 * drive the bot, and only chats linked to an admin are obeyed.
 *
 * In local development (helper mode "fake") nothing leaves the machine: every call
 * is written to storage/logs/telegram.log and answered with a believable result.
 */
class Telegram
{
    public const COMMANDS = [
        'menu' => 'Main menu',
        'status' => 'Server status: CPU, memory, disk, services',
        'sites' => 'Sites and their HTTPS',
        'site' => 'One site: /site example.com',
        'certs' => 'SSL certificates and expiry',
        'cert' => 'Issue a certificate: /cert example.com www.example.com',
        'renew' => 'Renew a certificate: /renew example.com',
        'dns' => 'Check where a name points: /dns example.com',
        'apps' => 'Node apps (pm2)',
        'services' => 'System services',
        'deploy' => 'Run a project\'s all.sh',
        'update' => 'Panel updates',
        'uptime' => 'Which sites are up or down',
        'backups' => 'Backups: last runs, run one now',
        'purge' => 'Purge Cloudflare cache: /purge example.com',
        'disk' => 'Disk usage per project',
        'activity' => 'Recent activity',
        'notify' => 'Turn alerts on or off',
        'whoami' => 'Which admin this chat is',
        'unlink' => 'Disconnect this chat',
    ];

    /** Calls answered by the simulation (local development and tests). */
    public static array $fakeCalls = [];

    public function __construct(private readonly Settings $settings)
    {
    }

    public function configured(): bool
    {
        return filled($this->settings->get('telegram_token'));
    }

    public function botName(): ?string
    {
        return $this->settings->get('telegram_bot') ?: null;
    }

    public function webhookUrl(): string
    {
        return rtrim(config('app.url'), '/') . '/api/telegram/webhook';
    }

    /** Check the token, point Telegram at our webhook, publish the command menu. */
    public function connect(): string
    {
        $me = $this->call('getMe');
        $secret = $this->settings->get('telegram_secret') ?: Str::random(48);
        $this->settings->set('telegram_secret', $secret);
        $this->call('setWebhook', ['url' => $this->webhookUrl(), 'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => true]);
        $this->call('setMyCommands', ['commands' => collect(self::COMMANDS)->map(fn ($d, $c) => ['command' => $c, 'description' => $d])->values()->all()]);
        $this->call('setMyDescription', ['description' => 'Admin bot of the Ariya Panel at ' . config('panel.ui_url', config('app.url'))
            . '. Only admins who link their chat from the panel can use it.']);
        $this->settings->set('telegram_bot', $me['username'] ?? null);

        return $me['username'] ?? 'bot';
    }

    public function disconnect(): void
    {
        try {
            if ($this->configured()) {
                $this->call('deleteWebhook');
            }
        } catch (TelegramException) {
            // a revoked token cannot unhook itself; forgetting it is enough
        }
        foreach (['telegram_token', 'telegram_bot', 'telegram_secret'] as $key) {
            $this->settings->set($key, null);
        }
    }

    public function webhookInfo(): array
    {
        return $this->call('getWebhookInfo');
    }

    /** @param array<int, array<int, array{text: string, callback_data?: string, url?: string}>>|null $keyboard */
    public function send(string|int $chatId, string $html, ?array $keyboard = null): array
    {
        return $this->call('sendMessage', array_filter([
            'chat_id' => $chatId,
            'text' => self::clip($html),
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => $keyboard !== null ? ['inline_keyboard' => $keyboard] : null,
        ], fn ($v) => $v !== null));
    }

    public function edit(string|int $chatId, int $messageId, string $html, ?array $keyboard = null): void
    {
        try {
            $this->call('editMessageText', array_filter([
                'chat_id' => $chatId, 'message_id' => $messageId, 'text' => self::clip($html), 'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => $keyboard !== null ? ['inline_keyboard' => $keyboard] : null,
            ], fn ($v) => $v !== null));
        } catch (TelegramException $e) {
            if (! str_contains($e->getMessage(), 'not modified')) {
                $this->send($chatId, $html, $keyboard); // too old to edit: answer below instead
            }
        }
    }

    public function answer(string $callbackId, ?string $text = null): void
    {
        try {
            $this->call('answerCallbackQuery', array_filter(['callback_query_id' => $callbackId, 'text' => $text]));
        } catch (TelegramException) {
        }
    }

    public function typing(string|int $chatId): void
    {
        try {
            $this->call('sendChatAction', ['chat_id' => $chatId, 'action' => 'typing']);
        } catch (TelegramException) {
        }
    }

    /** Alert every linked admin who has alerts on. Never throws: alerts must not break the work that sends them. */
    public function notifyAdmins(string $html, ?array $keyboard = null): int
    {
        if (! $this->configured()) {
            return 0;
        }
        $sent = 0;
        foreach (Admin::query()->whereNotNull('telegram_chat_id')->where('telegram_notify', true)->get() as $admin) {
            try {
                $this->send($admin->telegram_chat_id, $html, $keyboard);
                $sent++;
            } catch (\Throwable) {
            }
        }

        return $sent;
    }

    public function call(string $method, array $params = []): mixed
    {
        $token = $this->settings->get('telegram_token');
        if (! $token) {
            throw new TelegramException('No Telegram bot token is saved (Panel settings).');
        }
        if (config('panel.helper.mode') === 'fake') {
            return $this->fake($method, $params);
        }

        $response = Http::timeout(20)->acceptJson()->post("https://api.telegram.org/bot{$token}/{$method}", $params);
        $body = $response->json() ?? [];
        if (! ($body['ok'] ?? false)) {
            throw new TelegramException('Telegram: ' . ($body['description'] ?? "HTTP {$response->status()}"));
        }

        return $body['result'];
    }

    public static function e(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Telegram's 4096-character limit, without cutting a tag in half. */
    private static function clip(string $html): string
    {
        if (mb_strlen($html) <= 4000) {
            return $html;
        }

        return strip_tags(mb_substr($html, 0, 3900), '<b><i><code>') . "\n…";
    }

    private function fake(string $method, array $params): mixed
    {
        self::$fakeCalls[] = [$method, $params];
        @file_put_contents(storage_path('logs/telegram.log'), now()->toDateTimeString() . " {$method} "
            . json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);

        return match ($method) {
            'getMe' => ['id' => 1, 'is_bot' => true, 'username' => 'ariya_panel_demo_bot', 'first_name' => 'Ariya Panel'],
            'getWebhookInfo' => ['url' => $this->webhookUrl(), 'pending_update_count' => 0, 'last_error_message' => null],
            'sendMessage' => ['message_id' => random_int(100, 9999)],
            default => true,
        };
    }
}
