<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PhpVersionsTest extends TestCase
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

    public function test_versions_page_and_jobs(): void
    {
        $page = $this->text('/php');
        $this->assertStringContainsString('PHP 8.2 · command-line default', $page);
        $this->assertStringContainsString('all present', $page);
        $this->assertStringContainsString('PHP 8.3', $page);
        $this->assertStringContainsString('PHP 8.5', $this->text('/php/create'));
        $this->assertStringNotContainsString('"PHP 8.2"', $this->text('/php/create'));
        $this->assertStringContainsString('imagick', $this->text('/php/8.3/extension'));

        $this->postJson('/api/admin/php', ['version' => '9.9'])->assertStatus(422);
        $this->postJson('/api/admin/php', ['version' => '8.4'])->assertOk();
        $this->assertStringContainsString('Installing PHP 8.4', $this->text('/php'));
        $this->postJson('/api/admin/php/8.3/extension', ['extension' => 'imagick'])->assertStatus(422)->assertSee('Wait for the job');
        Cache::forget('panel.php.job');
        $this->postJson('/api/admin/php/8.3/extension', ['extension' => 'imagick'])->assertOk();
        Cache::forget('panel.php.job');

        $this->postJson('/api/admin/php/8.3/cli')->assertOk();
        $this->assertStringContainsString('PHP 8.3 · command-line default', $this->text('/php'));
    }

    public function test_site_php_version(): void
    {
        $site = Site::query()->create(['domain' => 'api.shop.example.com', 'type' => 'php', 'enabled' => true, 'max_body_mb' => 64]);
        $static = Site::query()->create(['domain' => 'static.example.com', 'type' => 'static', 'enabled' => true, 'max_body_mb' => 64]);
        $this->assertStringContainsString('Server default (PHP 8.2)', $this->text("/sites/{$site->id}/php"));
        $this->getJson('/api/admin/dynamic-page?' . http_build_query(['path' => "/sites/{$static->id}/php"]))->assertNotFound();
        $this->postJson("/api/admin/sites/{$static->id}/php", ['version' => '8.3'])->assertStatus(422);
        $this->postJson("/api/admin/sites/{$site->id}/php", ['version' => '8.1'])->assertStatus(422); // not installed
        $this->postJson("/api/admin/sites/{$site->id}/php", ['version' => '8.3'])->assertOk();
        $this->assertSame('8.3', $site->fresh()->php_version);
        $this->assertSame('8.3', $site->fresh()->helperPayload()['php_version']);
        $this->assertStringContainsString('PHP 8.3', $this->text("/sites/{$site->id}/show"));
        $this->postJson("/api/admin/sites/{$site->id}/php", ['version' => ''])->assertOk();
        $this->assertNull($site->fresh()->php_version);

        $config = "server {\n    server_name app.example.com;\n    root /var/www/app/public;\n    location ~ \\.php\$ {\n        fastcgi_pass unix:/var/run/php/php8.2-fpm.sock;\n    }\n}\n";
        $custom = Site::query()->create(['domain' => 'app.example.com', 'type' => 'custom', 'enabled' => true, 'max_body_mb' => 64, 'nginx_config' => $config, 'php_version' => '8.2']);
        $this->assertTrue($custom->usesPhp());
        $this->postJson("/api/admin/sites/{$custom->id}/php", ['version' => ''])->assertStatus(422);
        $this->postJson("/api/admin/sites/{$custom->id}/php", ['version' => '8.3'])->assertOk();
        $this->assertStringContainsString('fastcgi_pass unix:/run/php/php8.3-fpm.sock;', $custom->fresh()->nginx_config);
        $this->assertSame('8.3', $custom->fresh()->php_version);
        $this->assertSame('8.3', Site::parseConfig($custom->fresh()->nginx_config, 'app.example.com')['php_version']);
    }
}
