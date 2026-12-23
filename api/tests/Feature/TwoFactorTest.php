<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\Settings;
use App\Services\Telegram\Bot;
use App\Services\Telegram\Telegram;
use App\Services\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake']);
        Cache::flush();
        Telegram::$fakeCalls = [];
        $this->admin = Admin::query()->create(['name' => 'Rana', 'email' => 'rana@example.com', 'password' => 'secret123']);
    }

    public function test_codes_match_rfc_6238(): void
    {
        // RFC 6238 appendix B, SHA-1, secret "12345678901234567890" (base32 below).
        $tf = app(TwoFactor::class);
        $this->assertSame('287082', $tf->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59));
        $this->assertSame('081804', $tf->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1111111109));
        $this->assertSame('005924', $tf->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1234567890));
    }

    public function test_setup_then_sign_in_needs_a_code_and_codes_work_once(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $this->postJson('/api/admin/account/security/totp')->assertOk()->assertJsonStructure(['secret', 'uri', 'qr']);
        $secret = Cache::get("2fa.setup.{$this->admin->id}");
        $this->postJson('/api/admin/account/security/totp/confirm', ['code' => '000000'])->assertStatus(422);
        $codes = $this->postJson('/api/admin/account/security/totp/confirm', ['code' => app(TwoFactor::class)->code($secret)])
            ->assertOk()->json('recovery_codes');
        $this->assertCount(8, $codes);
        Cache::flush(); // forget "code already used" from the confirm step

        auth()->forgetGuards();
        $res = $this->postJson('/api/admin/login', ['email' => 'rana@example.com', 'password' => 'secret123'])->assertOk()->json();
        $this->assertTrue($res['two_factor']);
        $this->assertArrayNotHasKey('token', $res);

        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge'], 'code' => '111111'])->assertStatus(422);
        $code = app(TwoFactor::class)->code(Crypt::decryptString($this->admin->fresh()->two_factor_secret));
        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge'], 'code' => $code])->assertOk()->assertJsonStructure(['token']);
        // The challenge is spent.
        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge'], 'code' => $code])->assertStatus(422);

        // A recovery code signs in once.
        $res = $this->postJson('/api/admin/login', ['email' => 'rana@example.com', 'password' => 'secret123'])->json();
        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge'], 'code' => $codes[0]])->assertOk();
        $res = $this->postJson('/api/admin/login', ['email' => 'rana@example.com', 'password' => 'secret123'])->json();
        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge'], 'code' => $codes[0]])->assertStatus(422);
    }

    public function test_five_wrong_codes_end_the_attempt(): void
    {
        $this->admin->forceFill(['two_factor_secret' => Crypt::encryptString('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'), 'two_factor_confirmed_at' => now()])->save();
        $res = $this->postJson('/api/admin/login', ['email' => 'rana@example.com', 'password' => 'secret123'])->json();
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge'], 'code' => '000000'])->assertStatus(422);
        }
        $good = app(TwoFactor::class)->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge'], 'code' => $good])->assertStatus(422)
            ->assertJsonFragment(['code' => ['This sign-in expired. Enter your password again.']]);
    }

    public function test_telegram_approval(): void
    {
        app(Settings::class)->set('telegram_token', '123456:' . str_repeat('A', 35));
        $this->admin->forceFill(['telegram_chat_id' => '777', 'telegram_approve' => true])->save();

        $res = $this->postJson('/api/admin/login', ['email' => 'rana@example.com', 'password' => 'secret123'])->json();
        $this->assertSame(['telegram'], $res['methods']);
        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge']])->assertStatus(202);

        $sent = collect(Telegram::$fakeCalls)->last(fn ($c) => $c[0] === 'sendMessage');
        $this->assertStringContainsString('Sign-in request', $sent[1]['text']);
        $approve = $sent[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'];

        // Someone else's chat cannot approve it.
        Admin::query()->create(['name' => 'Other', 'email' => 'o@example.com', 'password' => 'x'])->forceFill(['telegram_chat_id' => '999'])->save();
        app(Bot::class)->handle(['callback_query' => ['id' => 'q', 'data' => $approve, 'message' => ['message_id' => 1, 'chat' => ['id' => 999, 'type' => 'private']]]]);
        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge']])->assertStatus(202);

        app(Bot::class)->handle(['callback_query' => ['id' => 'q', 'data' => $approve, 'message' => ['message_id' => 1, 'chat' => ['id' => 777, 'type' => 'private']]]]);
        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge']])->assertOk()->assertJsonStructure(['token']);

        // Deny
        $res = $this->postJson('/api/admin/login', ['email' => 'rana@example.com', 'password' => 'secret123'])->json();
        $deny = collect(Telegram::$fakeCalls)->last(fn ($c) => $c[0] === 'sendMessage' && str_contains($c[1]['text'], 'Sign-in request'))[1]['reply_markup']['inline_keyboard'][0][1]['callback_data'];
        app(Bot::class)->handle(['callback_query' => ['id' => 'q', 'data' => $deny, 'message' => ['message_id' => 1, 'chat' => ['id' => 777, 'type' => 'private']]]]);
        $this->postJson('/api/admin/login/two-factor', ['challenge' => $res['challenge']])->assertStatus(422);
    }
}
