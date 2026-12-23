<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Site;
use App\Services\Settings;
use App\Services\Uptime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UptimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_down_after_two_failures_one_alert_then_back_up(): void
    {
        config(['panel.helper.mode' => 'sudo']); // real HTTP path (faked below)
        Cache::flush();
        app(Settings::class)->set('telegram_token', '123456:' . str_repeat('A', 35));
        Admin::query()->create(['name' => 'R', 'email' => 'r@example.com', 'password' => 'x'])->forceFill(['telegram_chat_id' => '777'])->save();
        $site = Site::query()->create(['domain' => 'shop.example.com', 'type' => 'static', 'ssl' => true, 'enabled' => true, 'max_body_mb' => 64]);
        Site::query()->create(['domain' => 'quiet.example.com', 'type' => 'static', 'enabled' => true, 'max_body_mb' => 64, 'monitor' => false]);

        $status = 502;
        Http::fake(function (Request $r) use (&$status) {
            return str_contains($r->url(), 'api.telegram.org') ? Http::response(['ok' => true, 'result' => ['message_id' => 1]]) : Http::response('x', $status);
        });
        $alerts = fn () => collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'sendMessage'))->map(fn ($p) => $p[0]['text'])->values();

        $uptime = app(Uptime::class);
        $this->assertCount(1, $uptime->check()); // the unmonitored site is skipped
        $this->assertCount(0, $alerts());      // one failure is not an outage
        $uptime->check();
        $uptime->check();
        $this->assertCount(1, $alerts());
        $this->assertStringContainsString('shop.example.com</b> is DOWN', $alerts()[0]);
        $this->assertSame('down', $site->fresh()->uptime_state);

        $status = 200;
        $uptime->check();
        $this->assertCount(2, $alerts());
        $this->assertStringContainsString('is back up', $alerts()[1]);
        $this->assertSame('up', $site->fresh()->uptime_state);

        $stats = $uptime->stats($site->fresh());
        $this->assertSame(25.0, $stats['day_pct']);
        $this->assertCount(30, $stats['chart']);
        $this->assertSame(4, (int) DB::table('uptime_days')->where('site_id', $site->id)->value('checks'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://shop.example.com/');
    }
}
