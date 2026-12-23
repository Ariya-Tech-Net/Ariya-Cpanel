<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Site;
use App\Services\Settings;
use App\Services\Telegram\Alerts;
use App\Services\Telegram\Bot;
use App\Services\Telegram\Telegram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class TelegramBotTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake', 'panel.mail' => false]);
        Cache::flush();
        Telegram::$fakeCalls = [];
        app(Settings::class)->set('telegram_token', '123456:' . str_repeat('A', 35));
        app(Settings::class)->set('telegram_secret', 'hook-secret');
        $this->admin = Admin::query()->create(['name' => 'Rana', 'email' => 'rana@example.com', 'password' => bcrypt('secret123')]);
    }

    private function say(string $text, int $chat = 777): void
    {
        app(Bot::class)->handle(['message' => ['chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['first_name' => 'Rana', 'username' => 'rana'], 'text' => $text]]);
    }

    private function press(string $data, int $chat = 777): void
    {
        app(Bot::class)->handle(['callback_query' => ['id' => 'q1', 'data' => $data, 'message' => ['message_id' => 5, 'chat' => ['id' => $chat, 'type' => 'private']]]]);
    }

    /** The text and buttons of the last message the bot sent or edited. */
    private function last(): array
    {
        $call = collect(Telegram::$fakeCalls)->last(fn ($c) => in_array($c[0], ['sendMessage', 'editMessageText'], true));

        return [$call[1]['text'] ?? '', collect($call[1]['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->all()];
    }

    public function test_the_webhook_needs_telegrams_secret(): void
    {
        $this->postJson('/api/telegram/webhook', ['update_id' => 1])->assertForbidden();
        $this->postJson('/api/telegram/webhook', ['update_id' => 1], ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();
        $this->postJson('/api/telegram/webhook', ['update_id' => 1], ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])->assertOk();
    }

    public function test_strangers_are_refused_and_a_link_code_links_once(): void
    {
        $this->say('/status');
        $this->assertStringContainsString('not linked', $this->last()[0]);

        Cache::put('tg.link.abc123', $this->admin->id, 60);
        $this->say('/start abc123');
        $this->assertSame('777', $this->admin->fresh()->telegram_chat_id);

        $this->say('/start abc123', 888); // used: another chat cannot reuse it
        $this->assertStringContainsString('expired', $this->last()[0]);
        $this->assertNull(Admin::query()->where('telegram_chat_id', '888')->first());

        // Groups are never obeyed, even from a linked admin's chat id.
        app(Bot::class)->handle(['message' => ['chat' => ['id' => 777, 'type' => 'group'], 'text' => '/status']]);
        $this->assertStringContainsString('private chat', $this->last()[0]);
    }

    public function test_status_sites_and_a_confirmed_https_for_a_site(): void
    {
        $this->admin->forceFill(['telegram_chat_id' => '777'])->save();
        $site = Site::query()->create(['domain' => 'shop.example.org', 'type' => 'static', 'enabled' => true, 'ssl' => false]);

        $this->say('/status');
        $this->assertStringContainsString('CPU', $this->last()[0]);

        $this->say('/site shop.example.org');
        [$text, $buttons] = $this->last();
        $this->assertStringContainsString('shop.example.org', $text);
        $enable = collect($buttons)->firstWhere('text', '🔒 Enable HTTPS');
        $this->assertNotNull($enable);

        $this->press($enable['callback_data']);           // asks first
        [$text, $buttons] = $this->last();
        $this->assertStringContainsString('are you sure', $text);
        $this->assertFalse($site->fresh()->ssl);

        $this->press(collect($buttons)->firstWhere('text', '✅ Yes, do it')['callback_data']);
        $this->assertTrue($site->fresh()->ssl);
        $this->assertStringContainsString('✅', $this->last()[0]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'site.ssl', 'subject' => 'shop.example.org', 'admin_id' => $this->admin->id]);

        // A used button does nothing the second time.
        $this->press(collect($buttons)->firstWhere('text', '✅ Yes, do it')['callback_data']);
        $this->assertStringContainsString('expired or was already used', $this->last()[0]);
    }

    public function test_cert_command_checks_the_names_and_asks(): void
    {
        $this->admin->forceFill(['telegram_chat_id' => '777'])->save();
        $this->say('/cert not_a_domain');
        $this->assertStringContainsString('Send the names like this', $this->last()[0]);

        $this->say('/cert api.example.org www.api.example.org');
        [$text, $buttons] = $this->last();
        $this->assertStringContainsString('Issue a certificate?', $text);
        $this->press(collect($buttons)->firstWhere('text', '✅ Yes, do it')['callback_data']);
        $this->assertStringContainsString('issued', $this->last()[0]);
    }

    public function test_alerts_fire_once(): void
    {
        $this->admin->forceFill(['telegram_chat_id' => '777'])->save();
        $first = app(Alerts::class)->run();
        $this->assertNotEmpty($first); // the demo updater always has a new version
        $this->assertSame([], app(Alerts::class)->run());
    }
}
