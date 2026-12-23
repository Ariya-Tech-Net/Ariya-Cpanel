<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Project;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Projects group sites: save picks the sites, delete keeps them, detect groups by the server folders. */
class ProjectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake']);
        $this->actingAs(Admin::query()->create(['name' => 'A', 'email' => 'a@example.com', 'password' => bcrypt('secret123')]), 'sanctum');
    }

    private function site(string $domain, array $extra = []): Site
    {
        return Site::query()->create($extra + ['domain' => $domain, 'type' => 'static', 'max_body_mb' => 64]);
    }

    public function test_a_project_takes_its_sites_and_gives_them_back_on_delete(): void
    {
        $api = $this->site('api.shop.test');
        $front = $this->site('shop.test');
        $other = $this->site('blog.test');

        $id = $this->postJson('/api/admin/projects', ['name' => 'shop', 'site_ids' => [(string) $api->id, (string) $front->id]])
            ->assertOk()->json('id');
        $this->assertSame([$api->id, $front->id], Site::query()->where('project_id', $id)->orderBy('id')->pluck('id')->all());
        $this->assertNull($other->fresh()->project_id);

        $this->putJson("/api/admin/projects/{$id}", ['name' => 'shop', 'site_ids' => [(string) $front->id]])->assertOk();
        $this->assertNull($api->fresh()->project_id);

        $this->postJson('/api/admin/projects', ['name' => 'shop'])->assertStatus(422);
        $this->postJson('/api/admin/projects', ['name' => 'x', 'folder' => '/var/../etc'])->assertStatus(422);

        $this->deleteJson("/api/admin/projects/{$id}")->assertOk();
        $this->assertNull($front->fresh()->project_id);
        $this->assertSame(3, Site::query()->count());
    }

    public function test_detect_makes_one_project_per_folder_and_groups_the_sites(): void
    {
        $app = $this->site('app.shop.test', ['type' => 'proxy', 'proxy_port' => 3000]); // pm2 DemoShop:3000 runs in demo-shop/nuxt

        $this->postJson('/api/admin/projects/detect')->assertOk();

        $this->assertEqualsCanonicalizing(['demo-crm', 'demo-docs', 'demo-shop'], Project::query()->pluck('name')->all());
        $shop = Project::query()->where('name', 'demo-shop')->first();
        $this->assertSame('/var/www/sites/demo-shop', $shop->folder);
        $this->assertSame($shop->id, $app->fresh()->project_id);

        $page = $this->getJson('/api/admin/dynamic-page?path=/projects/' . $shop->id . '/show')->assertOk()->json('page.schema');
        $this->assertContains('Run all.sh (2)', array_column($page['actions'], 'label'));
    }

    public function test_a_renamed_project_is_found_again_by_its_folder(): void
    {
        $this->postJson('/api/admin/projects/detect')->assertOk();
        $shop = Project::query()->where('name', 'demo-shop')->first();
        $this->putJson("/api/admin/projects/{$shop->id}", ['name' => 'Demo Shop', 'folder' => $shop->folder])->assertOk();

        $this->postJson('/api/admin/projects/detect')->assertOk();

        $this->assertSame(3, Project::query()->count());
        $this->assertSame(1, Project::query()->where('folder', '/var/www/sites/demo-shop')->count());
        $this->assertSame('Demo Shop', $shop->fresh()->name);
        $this->postJson('/api/admin/projects', ['name' => 'copy', 'folder' => '/var/www/sites/demo-shop'])->assertStatus(422);
    }
}
