<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake']);
        Cache::flush();
        $this->actingAs(Admin::query()->create(['name' => 'R', 'email' => 'r@example.com', 'password' => 'x']), 'sanctum');
    }

    /** The page as text with plain slashes, so paths can be looked for. */
    private function page(string $path, array $query = []): object
    {
        $r = $this->getJson('/api/admin/dynamic-page?' . http_build_query(['path' => $path] + $query))->assertOk();
        $text = json_encode($r->json(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $test = $this;

        return new class($text, $test)
        {
            public function __construct(private string $text, private TestCase $test)
            {
            }

            public function assertSee(string $s, bool $escape = true): static
            {
                $this->test->assertStringContainsString($s, $this->text);

                return $this;
            }

            public function assertDontSee(string $s, bool $escape = true): static
            {
                $this->test->assertStringNotContainsString($s, $this->text);

                return $this;
            }
        };
    }

    public function test_password_files_and_users(): void
    {
        $this->page('/passwords')->assertSee('team', false)->assertSee('sara', false);
        $this->postJson('/api/admin/passwords', ['name' => 'Bad Name', 'user' => 'a', 'password' => '12345678'])->assertStatus(422);
        $this->postJson('/api/admin/passwords', ['name' => 'clients', 'user' => 'acme', 'password' => 'short'])->assertStatus(422);
        $this->postJson('/api/admin/passwords', ['name' => 'clients', 'user' => 'acme', 'password' => 'long-enough-1'])->assertOk();
        $this->postJson('/api/admin/passwords', ['name' => 'clients', 'user' => 'acme', 'password' => 'long-enough-1'])->assertStatus(422); // exists
        $this->postJson('/api/admin/passwords/clients/users', ['user' => 'beta', 'password' => 'long-enough-2'])->assertOk();
        $this->page('/passwords/clients')->assertSee('acme', false)->assertSee('beta', false);
        $this->page('/passwords/clients/users/create', ['user' => 'beta'])->assertSee('New password for beta', false);
        $this->deleteJson('/api/admin/passwords/clients/users?user=beta')->assertOk();
        $this->assertSame(['acme'], Cache::get('fake.htpasswd')['clients']);
        $this->getJson('/api/admin/dynamic-page?path=' . urlencode('/passwords/nope'))->assertNotFound();
    }

    public function test_site_protection_generated_and_custom(): void
    {
        $site = Site::query()->create(['domain' => 'shop.example.com', 'type' => 'static', 'enabled' => true, 'max_body_mb' => 64]);
        $this->page("/sites/{$site->id}/password")->assertSee('team (2 users)', false);
        $this->postJson("/api/admin/sites/{$site->id}/auth", ['file' => 'missing'])->assertStatus(422);
        $this->postJson("/api/admin/sites/{$site->id}/auth", ['file' => 'team'])->assertOk();
        $this->assertSame('/etc/nginx/.htpasswd-team', $site->fresh()->auth_file);
        $this->assertSame('/etc/nginx/.htpasswd-team', $site->fresh()->helperPayload()['auth_file']);
        $this->page("/sites/{$site->id}/show")->assertSee('Login required: team', false);
        $this->page('/passwords/team')->assertSee('shop.example.com', false);
        $this->deleteJson('/api/admin/passwords/team')->assertStatus(422); // in use
        $this->deleteJson("/api/admin/sites/{$site->id}/auth")->assertOk();
        $this->assertNull($site->fresh()->auth_file);

        $config = "server {\n    listen 443 ssl;\n    server_name app.example.com;\n    auth_basic \"app\";\n    auth_basic_user_file /etc/nginx/.htpasswd-old;\n    location ^~ /.well-known/acme-challenge/ {\n        root /var/www/acme;\n    }\n    location / {\n        proxy_pass http://127.0.0.1:3000;\n    }\n}\n";
        $custom = Site::query()->create(['domain' => 'app.example.com', 'type' => 'custom', 'enabled' => true, 'max_body_mb' => 64, 'nginx_config' => $config, 'auth_file' => '/etc/nginx/.htpasswd-old']);
        $this->postJson("/api/admin/sites/{$custom->id}/auth", ['file' => 'team'])->assertOk();
        $c = $custom->fresh()->nginx_config;
        $this->assertStringContainsString("auth_basic \"app\";\n    auth_basic_user_file /etc/nginx/.htpasswd-team;", $c);
        $this->assertStringNotContainsString('htpasswd-old', $c);
        $this->assertStringContainsString("{\n        auth_basic off;\n        root /var/www/acme;", $c);
        $this->deleteJson("/api/admin/sites/{$custom->id}/auth")->assertOk();
        $this->assertStringNotContainsString('auth_basic_user_file', $custom->fresh()->nginx_config);
        $this->assertNull($custom->fresh()->auth_file);
        $this->deleteJson('/api/admin/passwords/team')->assertOk();
    }

    public function test_ftp_accounts(): void
    {
        $this->page('/ftp')->assertSee('demo-designer', false)->assertSee('40110 40210', false);
        $this->page('/ftp/create')->assertSee('/var/www/sites/demo-crm/api', false);
        $this->postJson('/api/admin/ftp', ['user' => 'Shop', 'dir' => '/var/www/sites/demo-crm', 'password' => 'long-enough-1'])->assertStatus(422);
        $this->postJson('/api/admin/ftp', ['user' => 'shop-dev', 'dir' => '/var/www/sites/demo-crm', 'password' => 'short'])->assertStatus(422);
        $this->postJson('/api/admin/ftp', ['user' => 'shop-dev', 'dir' => '/var/www/sites/demo-crm', 'password' => 'long-enough-1'])->assertOk();
        $this->page('/ftp/shop-dev/edit')->assertSee('FTP account shop-dev', false);
        $this->putJson('/api/admin/ftp', ['user' => 'shop-dev', 'dir' => '/var/www/sites/demo-crm/api', 'password' => ''])->assertOk();
        $this->assertSame('/var/www/sites/demo-crm/api', collect(Cache::get('fake.ftp'))->firstWhere('user', 'shop-dev')['dir']);
        $this->deleteJson('/api/admin/ftp?user=shop-dev')->assertOk();
        $this->deleteJson('/api/admin/ftp?user=shop-dev')->assertStatus(422);
        Cache::forever('fake.ftp.on', false);
        $this->page('/ftp')->assertSee('Turn on FTP accounts', false);
        $this->postJson('/api/admin/ftp/setup')->assertOk();
    }

    public function test_hook_page_lists_each_repository(): void
    {
        $script = app(\App\Services\DeployScripts::class)->list()[0];
        $this->postJson('/api/admin/deploy-hooks?script=' . $script['id'])->assertOk();
        $hook = \App\Models\DeployHook::query()->firstOrFail();
        $this->page("/deploy-hooks/{$hook->id}")->assertSee('demo-company/crm-api', false)->assertSee('demo-company/crm-web', false)
            ->assertSee('Do it in each repository', false)->assertDontSee('not a git checkout', false);
    }

    public function test_disk_refresh_starts(): void
    {
        $this->postJson('/api/admin/disk/refresh')->assertOk()->assertDontSee('must be of type string', false);
    }
}
