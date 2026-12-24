<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Site;
use App\Services\PhpMyAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ToolsTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake']);
        Cache::flush();
        @unlink(storage_path('app/pma.json'));
        $this->actingAs(Admin::query()->create(['name' => 'R', 'email' => 'r@example.com', 'password' => 'x']), 'sanctum');
    }

    public function test_tool_pages_render(): void
    {
        foreach (['/cron' => 'Every minute', '/cron/create' => 'Add cron job', '/disk' => 'Measure now', '/logs' => 'demo-shop.com.access.log',
            '/logs/demo-shop.com.access.log' => 'Top 404s', '/logs/demo-shop.com.access.log?q=status:5xx' => '502',
            '/env' => 'demo-shop', '/env/view?file=/var/www/sites/demo-shop/api/.env' => 'DB_DATABASE',
            '/env/edit?file=/var/www/sites/demo-shop/api/.env' => 'Leave empty to keep it', '/queue-workers' => 'demo-shop-queue',
            '/queue-workers/create' => 'Start worker'] as $path => $see) {
            [$pp, $qs] = array_pad(explode('?', $path, 2), 2, '');
            $this->getJson('/api/admin/dynamic-page?path=' . urlencode($pp) . ($qs ? '&' . str_replace('/', '%2F', $qs) : ''))->assertOk()->assertSee($see, false);
        }
        $this->getJson('/api/admin/dynamic-page?path=%2Fenv%2Fview&file=' . urlencode('/var/www/sites/demo-shop/api/.env'))->assertDontSee('demo-not-a-real-password');
    }

    public function test_env_save_keeps_secret_and_versions(): void
    {
        $f = '/var/www/sites/demo-shop/api/.env';
        $keys = collect(\App\Services\DotEnv::parse(app(\App\Services\ServerHelper::class)->call('env-read', [$f])['content']))->where('type', 'pair')->pluck('key')->values();
        $body = ['file' => $f, 'keys' => json_encode($keys), 'add' => 'NEW_FLAG=on'];
        foreach ($keys as $i => $k) {
            $body["v{$i}"] = $k === 'APP_DEBUG' ? 'true' : (\App\Services\DotEnv::secret($k) ? '' : null);
        }
        foreach ($keys as $i => $k) {
            if (! \App\Services\DotEnv::secret($k) && $k !== 'APP_DEBUG') {
                $body["v{$i}"] = \App\Services\DotEnv::parse(app(\App\Services\ServerHelper::class)->call('env-read', [$f])['content'])[array_search($k, array_column(\App\Services\DotEnv::parse(app(\App\Services\ServerHelper::class)->call('env-read', [$f])['content']), 'key'))]['value'] ?? '';
            }
        }
        $this->putJson('/api/admin/env', $body)->assertOk()->assertSee('APP_DEBUG');
        $r = app(\App\Services\ServerHelper::class)->call('env-read', [$f]);
        $this->assertStringContainsString('APP_DEBUG=true', $r['content']);
        $this->assertStringContainsString('NEW_FLAG=on', $r['content']);
        $this->assertStringContainsString('DB_PASSWORD=demo-not-a-real-password', $r['content']);
        $this->assertCount(1, $r['versions']);
    }

    public function test_cron_add_toggle_delete(): void
    {
        $this->postJson('/api/admin/cron', ['preset' => 'custom', 'schedule' => 'bad', 'command' => 'x'])->assertStatus(422);
        $this->postJson('/api/admin/cron', ['preset' => '*/5 * * * *', 'command' => 'php /var/www/sites/demo-blog/artisan inspire', 'track' => true])->assertOk();
        $job = collect(app(\App\Services\CronTab::class)->jobs())->firstWhere('command', 'php /var/www/sites/demo-blog/artisan inspire');
        $this->assertNotNull($job['tracked']);
        $this->postJson("/api/admin/cron/{$job['key']}/toggle")->assertOk();
        $job = collect(app(\App\Services\CronTab::class)->jobs())->firstWhere('command', 'php /var/www/sites/demo-blog/artisan inspire');
        $this->assertFalse($job['enabled']);
        $this->deleteJson("/api/admin/cron/{$job['key']}")->assertOk();
        $panel = collect(app(\App\Services\CronTab::class)->jobs())->firstWhere('panel', true);
        $this->deleteJson("/api/admin/cron/{$panel['key']}")->assertStatus(422);
        $this->assertSame('Every day at 03:30', \App\Services\CronTab::human('30 3 * * *'));
    }
}
