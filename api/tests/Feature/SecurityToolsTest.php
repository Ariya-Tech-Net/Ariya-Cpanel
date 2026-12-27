<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Site;
use App\Services\PhpMyAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SecurityToolsTest extends TestCase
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

    public function test_security_pages_render(): void
    {
        foreach (['/firewall' => 'Harden SSH jail', '/firewall/ban' => 'nginx-botsearch', '/ssh' => 'github-actions', '/ssh/create' => 'Allow this key',
            '/databases' => 'demo_shop', '/databases/create' => 'Create', '/deploy-hooks' => 'demo-crm'] as $path => $see) {
            $this->getJson('/api/admin/dynamic-page?path=' . urlencode($path))->assertOk()->assertSee($see, false);
        }
    }

    public function test_firewall_ban_unban_harden(): void
    {
        $this->postJson('/api/admin/firewall/ban', ['ip' => '127.0.0.1', 'jail' => 'sshd'])->assertStatus(422);
        $this->postJson('/api/admin/firewall/ban', ['ip' => '198.51.100.77', 'jail' => 'sshd'])->assertOk();
        $this->getJson('/api/admin/dynamic-page?path=/firewall')->assertSee('198.51.100.77');
        $this->postJson('/api/admin/firewall/unban?jail=sshd&ip=198.51.100.77')->assertOk();
        $this->getJson('/api/admin/dynamic-page?path=/firewall')->assertDontSee('198.51.100.77');
        $this->postJson('/api/admin/firewall/harden')->assertOk()->assertSee('banned for a day');
        $this->getJson('/api/admin/dynamic-page?path=/firewall')->assertSee('Hardened');
    }

    public function test_ssh_keys_guard_and_private_key(): void
    {
        $this->postJson('/api/admin/ssh/keys', ['key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc"])->assertStatus(422)->assertSee('PRIVATE');
        $this->postJson('/api/admin/ssh/keys', ['key' => 'hello'])->assertStatus(422);
        $pub = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBrandNewKeyForTestOnlyAAAAAAAAAAAAAAAAAAAAA ci@test';
        $this->postJson('/api/admin/ssh/keys', ['key' => $pub])->assertOk();
        $this->postJson('/api/admin/ssh/keys', ['key' => $pub])->assertStatus(422);
        $keys = app(\App\Services\SshKeys::class);
        foreach (array_slice($keys->keys(), 0, -1) as $k) {
            $this->deleteJson('/api/admin/ssh/keys?fingerprint=' . urlencode($k['fingerprint']))->assertOk();
        }
        $last = $keys->keys()[0]['fingerprint'];
        $this->deleteJson('/api/admin/ssh/keys?fingerprint=' . urlencode($last))->assertStatus(422)->assertSee('only key');
    }

    public function test_database_create(): void
    {
        $this->postJson('/api/admin/databases', ['database' => 'new-db', 'user' => 'u', 'password' => 'short'])->assertStatus(422);
        $this->postJson('/api/admin/databases', ['database' => 'crm_prod', 'user' => 'crm_prod', 'password' => 'Aa1Bb2Cc3Dd4Ee5'])->assertOk();
        $this->getJson('/api/admin/dynamic-page?path=/databases')->assertSee('crm_prod');
    }

    public function test_database_download(): void
    {
        $page = json_encode($this->getJson('/api/admin/dynamic-page?path=/databases')->json());
        $this->assertMatchesRegularExpression('#databases\\\\/demo_shop\\\\/download\\?admin=\\d+&expires=\\d+&signature=#', $page);
        $url = \App\Http\Controllers\Admin\ServerSecurityController::downloadUrl('demo_shop');

        $this->get(str_replace('signature=', 'signature=x', $url))->assertStatus(403)->assertSee('expired');
        $res = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/gzip');
        $this->assertStringContainsString('demo_shop-', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('fake dump of demo_shop', gzdecode(file_get_contents($dump = $res->baseResponse->getFile()->getPathname())));
        @unlink($dump); // sent responses delete it; a test response is never sent
        $this->assertDatabaseHas('activity_logs', ['action' => 'database.download', 'subject' => 'demo_shop', 'success' => true]);

        $this->get(\App\Http\Controllers\Admin\ServerSecurityController::downloadUrl('nope'))->assertStatus(422);
        $this->travel(31)->minutes();
        $this->get($url)->assertStatus(403);
    }

    public function test_push_to_deploy_and_promotion(): void
    {
        $state = storage_path('app/deploy-scripts.json');
        $saved = is_file($state) ? file_get_contents($state) : null;
        @unlink($state);
        $this->beforeApplicationDestroyed(fn () => $saved === null ? @unlink($state) : file_put_contents($state, $saved));
        $script = app(\App\Services\DeployScripts::class)->list()[0];
        $this->postJson('/api/admin/deploy-hooks?script=' . $script['id'])->assertOk();
        $hook = \App\Models\DeployHook::query()->firstOrFail();
        $url = '/api/hooks/deploy/' . $hook->uuid;
        $push = fn (string $ref) => json_encode(['ref' => $ref, 'after' => str_repeat('a', 40), 'head_commit' => ['message' => "Fix cart\n\nbody"], 'pusher' => ['name' => 'dev']]);

        $this->call('POST', $url, [], [], [], ['HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad', 'CONTENT_TYPE' => 'application/json'], $push('refs/heads/main'))->assertStatus(401);
        $body = $push('refs/heads/feature');
        $this->call('POST', $url, [], [], [], ['HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_HUB_SIGNATURE_256' => \App\Services\DeployHooks::sign($hook->secret, $body), 'CONTENT_TYPE' => 'application/json'], $body)
            ->assertOk()->assertSee('ignored');
        $body = '{"zen":"hi"}';
        $this->call('POST', $url, [], [], [], ['HTTP_X_GITHUB_EVENT' => 'ping', 'HTTP_X_HUB_SIGNATURE_256' => \App\Services\DeployHooks::sign($hook->secret, $body), 'CONTENT_TYPE' => 'application/json'], $body)
            ->assertOk()->assertSee('pong');
        $body = $push('refs/heads/' . $hook->branch);
        $this->call('POST', $url, [], [], [], ['HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_HUB_SIGNATURE_256' => \App\Services\DeployHooks::sign($hook->secret, $body), 'CONTENT_TYPE' => 'application/json'], $body)
            ->assertStatus(202);
        $hook->refresh();
        $this->assertContains($hook->last_status, ['started', 'queued']);
        $this->assertSame('Fix cart — dev', $hook->last_message);

        $this->postJson("/api/admin/deploy-hooks/{$hook->id}/promote")->assertStatus(422);
        $this->putJson("/api/admin/deploy-hooks/{$hook->id}", ['branch' => 'main', 'enabled' => true, 'promote_url' => 'https://api-cpanel.example.com/api/hooks/deploy/' . \Illuminate\Support\Str::uuid(), 'promote_secret' => 'other-secret'])->assertOk();
        $this->postJson("/api/admin/deploy-hooks/{$hook->id}/promote")->assertOk()->assertSee('api-cpanel.example.com');
        $this->getJson('/api/admin/dynamic-page?path=' . urlencode("/deploy-hooks/{$hook->id}"))->assertOk()->assertSee($hook->uuid)
            ->assertSee('GitLab webhooks')->assertSee('https:\/\/gitlab.com\/demo-company\/crm-api\/-\/hooks', false);
        $this->assertStringNotContainsString('other-secret', json_encode($this->getJson('/api/admin/dynamic-page?path=' . urlencode("/deploy-hooks/{$hook->id}/edit"))->json()));
    }

    public function test_gitlab_push_and_branch_lists(): void
    {
        $state = storage_path('app/deploy-scripts.json');
        $saved = is_file($state) ? file_get_contents($state) : null;
        @unlink($state);
        $this->beforeApplicationDestroyed(fn () => $saved === null ? @unlink($state) : file_put_contents($state, $saved));

        config(['panel.deploy_branches' => 'main,master']);
        $script = app(\App\Services\DeployScripts::class)->list()[1];
        $this->postJson('/api/admin/deploy-hooks?script=' . $script['id'])->assertOk();
        $hook = \App\Models\DeployHook::query()->firstOrFail();
        $this->assertSame('main,master', $hook->branch);
        $url = '/api/hooks/deploy/' . $hook->uuid;
        $push = fn (string $branch) => json_encode(['object_kind' => 'push', 'ref' => "refs/heads/{$branch}", 'checkout_sha' => str_repeat('b', 40),
            'user_name' => 'Dev', 'project' => ['path_with_namespace' => 'group/shop-api'], 'commits' => [['message' => "First\n"], ['message' => "Add invoices\n\nmore"]]]);
        $send = fn (string $token, string $body) => $this->call('POST', $url, [], [], [], ['HTTP_X_GITLAB_EVENT' => 'Push Hook', 'HTTP_X_GITLAB_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json'], $body);

        $send('wrong', $push('main'))->assertStatus(401);
        $send($hook->secret, $push('develop'))->assertOk()->assertSee('ignored');
        $send($hook->secret, $push('master'))->assertStatus(202);
        $hook->refresh();
        $this->assertSame('shop-api: Add invoices — Dev', $hook->last_message);
        $this->assertSame(str_repeat('b', 40), $hook->last_commit);

        $this->putJson("/api/admin/deploy-hooks/{$hook->id}", ['branch' => 'develop', 'enabled' => true])->assertOk();
        $this->putJson("/api/admin/deploy-hooks/{$hook->id}", ['branch' => 'bad branch!', 'enabled' => true])->assertStatus(422);
        $this->assertSame('develop', $hook->fresh()->branch);
    }
}
