<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Pages\PanelPageResolver;
use App\Pages\PanelSidebar;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/** PANEL_MAIL=false: a panel on a server without a mail server. */
class NoMailPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.mail' => false, 'panel.helper.mode' => 'fake',
            // Never reachable: any mail query would fail the test.
            'database.connections.mail' => ['driver' => 'sqlite', 'database' => '/nonexistent/mail.sqlite', 'prefix' => '']]);
        $this->actingAs(Admin::query()->create(['name' => 'A', 'email' => 'a@example.com', 'password' => bcrypt('secret123')]), 'sanctum');
    }

    public function test_no_email_menu_pages_tiles_or_services(): void
    {
        $sidebar = json_encode(PanelSidebar::make()->toArray());
        $this->assertStringNotContainsString('/mail/domains', $sidebar);
        $this->assertStringContainsString('/sites', $sidebar);

        $resolver = app(PanelPageResolver::class);
        $this->assertNull($resolver->resolve('mail/domains', Request::create('/')));
        $this->assertNotNull($resolver->resolve('sites', Request::create('/')));
        $settings = json_encode($resolver->resolve("settings", Request::create("/"))?->toArray());
        $this->assertStringNotContainsString('mail_enabled', $settings);
        $this->assertStringNotContainsString('mail_host', $settings);

        $home = $this->getJson('/api/admin/home')->assertOk()->json();
        $this->assertFalse($home['features']['mail']);
        $this->assertNull($home['counts']['domains']);
        $this->assertEmpty(array_intersect(['postfix', 'dovecot', 'opendkim'], array_column($home['services'], 'name')));
    }

    public function test_settings_save_without_a_mail_host(): void
    {
        $this->putJson('/api/admin/settings', ['server_ip' => '203.0.113.9', 'certbot_email' => 'ops@example.com', 'dmarc_policy' => 'none'])
            ->assertOk();
        $this->assertSame('203.0.113.9', app(Settings::class)->get('server_ip'));
    }
}
