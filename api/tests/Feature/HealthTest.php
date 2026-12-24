<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\AppErrors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake']);
        Cache::flush();
        $this->actingAs(Admin::query()->create(['name' => 'R', 'email' => 'r@example.com', 'password' => 'x']), 'sanctum');
    }

    private function text(string $path): string
    {
        $r = $this->getJson('/api/admin/dynamic-page?' . http_build_query(['path' => $path]))->assertOk();

        return json_encode($r->json(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function test_graphs_and_alert_limits(): void
    {
        $this->assertStringContainsString('CPU and memory', $this->text('/metrics'));
        $this->assertStringContainsString('Last 24 hours', $this->text('/metrics/week'));
        $this->putJson('/api/admin/metrics/alerts', ['alert_cpu' => 85, 'alert_mem' => 80, 'alert_disk' => 88, 'alert_minutes' => 5])->assertOk();
        $this->assertStringContainsString('85/80/88%', $this->text('/metrics'));
        $this->putJson('/api/admin/metrics/alerts', ['alert_cpu' => 5, 'alert_mem' => 80, 'alert_disk' => 88, 'alert_minutes' => 5])->assertStatus(422);

        DB::table('metrics')->insert(array_map(fn ($m) => ['taken_at' => now()->subMinutes($m), 'cpu' => 95, 'mem' => 50, 'disk' => 40, 'load1' => 3, 'rx' => 1000 * (30 - $m), 'tx' => 500 * (30 - $m)], range(0, 20)));
        $this->assertSame(95.0, app(\App\Services\Metrics::class)->average('cpu', 5));
        $this->assertNull(app(\App\Services\Metrics::class)->average('nope', 5));
        $s = app(\App\Services\Metrics::class)->series(1, 10);
        $this->assertCount(6, $s['labels']);
        $this->assertSame(95.0, $s['cpu'][5]);
    }

    public function test_log_parsing_and_errors_page(): void
    {
        $log = "[2026-12-24 10:00:00] production.INFO: fine\n"
            . "[2026-12-24 10:00:01] production.ERROR: SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, SQL: select * from users where id = 42) {\"exception\":\"[object] (Illuminate\\\\Database\\\\QueryException(code: 2002): x at /var/www/sites/shop/api/vendor/laravel/framework/src/Illuminate/Database/Connection.php:825)\"}\n"
            . "#0 stack line\n"
            . "[2026-12-24 10:00:02] production.CRITICAL: Out of memory\n";
        $e = AppErrors::parse($log);
        $this->assertCount(2, $e);
        $this->assertSame('ERROR', $e[0]['level']);
        $this->assertStringStartsWith('SQLSTATE[HY000]', $e[0]['message']);
        $this->assertStringNotContainsString('exception', $e[0]['message']);
        $this->assertStringEndsWith('Connection.php:825', $e[0]['location']);
        $this->assertSame(AppErrors::signature('select id = 42', null), AppErrors::signature('select id = 77', null));

        $file = storage_path('framework/testing-laravel.log');
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, "[2026-12-24 09:00:00] production.ERROR: old one\n");
        $errors = app(AppErrors::class);
        $this->assertSame([], $errors->newEntries($file)); // first look starts at the end
        file_put_contents($file, $log, FILE_APPEND);
        $this->assertCount(2, $errors->newEntries($file));
        $this->assertSame([], $errors->newEntries($file));
        @unlink($file);

        DB::table('app_errors')->insert(['app' => '/var/www/sites/demo-shop/api', 'signature' => 'x', 'level' => 'ERROR', 'message' => 'Class "Redis" not found', 'count' => 7, 'first_at' => now(), 'last_at' => now()]);
        $page = $this->text('/app-errors');
        $this->assertStringContainsString('Class \"Redis\" not found', $page);
        $this->assertStringContainsString('demo-shop/api', $page);
        $this->postJson('/api/admin/app-errors/mute?app=' . urlencode('/var/www/sites/demo-shop/api'))->assertOk();
        $this->assertSame(['/var/www/sites/demo-shop/api'], $errors->muted());
        $this->postJson('/api/admin/app-errors/mute?app=/etc')->assertStatus(422);
        $this->postJson('/api/admin/app-errors/clear')->assertOk();
        $this->assertSame(0, DB::table('app_errors')->count());
    }

    public function test_packages_and_restore_tests(): void
    {
        $page = $this->text('/packages');
        $this->assertStringContainsString('Install 3 security updates', $page);
        $this->assertStringContainsString('linux-image-generic', $page);
        $this->postJson('/api/admin/packages/security')->assertOk();
        $this->postJson('/api/admin/packages/all')->assertStatus(422)->assertSee('Wait for the job');
        $this->postJson('/api/admin/packages/nope')->assertNotFound();
        Cache::forget('panel.apt.job');

        $this->artisan('panel:backup-verify', ['--file' => '2026-12-23_0240/demo-shop.db.demo_shop.sql.gz'])->assertSuccessful();
        $this->assertTrue(Cache::get('backup.verify')['2026-12-23_0240/demo-shop.db.demo_shop.sql.gz']['ok']);
        $this->assertStringContainsString('42 tables', $this->text('/backups'));
        $this->postJson('/api/admin/backups/verify?file=../etc/passwd')->assertStatus(422);
    }

    public function test_deploy_logs_and_nested_scripts(): void
    {
        $this->assertSame("  laravel/tinker .. DONE\nprogress 100%\n", \App\Services\DeployScripts::plain("  laravel/tinker \e[90m.\e[39m\e[90m.\e[39m \e[32;1mDONE\e[39;22m\nprogress 10%\rprogress 100%\n"));
        $list = [['id' => 'a', 'project' => 'one-post', 'dir' => '/var/www/one-post'], ['id' => 'b', 'project' => 'one-post/api', 'dir' => '/var/www/one-post/api'],
            ['id' => 'c', 'project' => 'one-post/nuxt', 'dir' => '/var/www/one-post/nuxt'], ['id' => 'd', 'project' => 'pay4me/api', 'dir' => '/var/www/pay4me/api']];
        $this->assertSame(['a', 'd'], array_column(\App\Repositories\ProjectRepository::withoutCovered($list), 'id'));
    }
}
