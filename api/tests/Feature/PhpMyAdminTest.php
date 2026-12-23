<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Site;
use App\Services\PhpMyAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PhpMyAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake']);
        Cache::flush();
        @unlink(storage_path('app/pma.json'));
        $this->actingAs(Admin::query()->create(['name' => 'R', 'email' => 'r@example.com', 'password' => 'x']), 'sanctum');
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/pma.json'));
        parent::tearDown();
    }

    public function test_apex_domains(): void
    {
        $this->assertSame('example.com', PhpMyAdmin::apex('api.shop.example.com'));
        $this->assertSame('shop.co.uk', PhpMyAdmin::apex('www.shop.co.uk'));
    }

    public function test_install_then_add_pma_site_with_https_and_gate(): void
    {
        Site::query()->create(['domain' => 'api.shop.example.com', 'type' => 'static', 'enabled' => true, 'max_body_mb' => 64]);
        $this->getJson('/api/admin/dynamic-page?path=/phpmyadmin')->assertOk()->assertSee('Install phpMyAdmin')->assertSee('pma.example.com');

        Artisan::call('panel:pma', ['--domains' => 'example.com']);

        $site = Site::query()->where('domain', 'pma.example.com')->firstOrFail();
        $this->assertTrue($site->ssl);
        $this->assertStringContainsString('auth_basic_user_file /etc/nginx/.htpasswd-pma;', $site->nginx_config);
        $this->assertStringContainsString('root /usr/share/ariya-phpmyadmin;', $site->nginx_config);
        $this->assertStringContainsString('ssl_certificate /etc/letsencrypt/live/pma.example.com/', $site->nginx_config);
        $this->assertSame('succeeded', app(PhpMyAdmin::class)->state()['status']);

        $this->getJson('/api/admin/dynamic-page?path=/phpmyadmin')->assertOk()->assertSee('demo-gate-7f3a9c')->assertSee('Ready');
        $this->postJson('/api/admin/phpmyadmin/dismiss')->assertOk();
        $this->getJson('/api/admin/dynamic-page?path=/phpmyadmin')->assertDontSee('demo-gate-7f3a9c');
        $this->postJson('/api/admin/phpmyadmin/sites?domain=example.com')->assertStatus(422); // already there
    }
}
