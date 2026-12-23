<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\Backups;
use App\Services\Settings;
use App\Services\Telegram\Telegram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake', 'app.url' => 'https://api.panel.test']);
        Cache::flush();
        Telegram::$fakeCalls = [];
        File::deleteDirectory(storage_path('app/fake-backups'));
        @unlink(storage_path('app/panel-backup.json'));
        app(Settings::class)->set('telegram_token', '123456:' . str_repeat('A', 35));
        Admin::query()->create(['name' => 'Rana', 'email' => 'rana@example.com', 'password' => 'secret123'])->forceFill(['telegram_chat_id' => '777'])->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/fake-backups'));
        @unlink(storage_path('app/panel-backup.json'));
        parent::tearDown();
    }

    public function test_a_run_backs_up_every_project_copies_off_site_and_reports(): void
    {
        $s = app(Settings::class);
        $s->set('s3_endpoint', 'https://acc.r2.cloudflarestorage.com');
        $s->set('s3_bucket', 'backups');
        $s->set('s3_key', 'KEY');
        $s->set('s3_secret', 'SECRET');
        Http::fake([
            'acc.r2.cloudflarestorage.com/backups?*' => Http::response('<ListBucketResult><Contents><Key>api.panel.test/2020-01-01_0240/old.files.tar.gz</Key><Size>5</Size><LastModified>2020-01-01T02:40:00Z</LastModified></Contents><IsTruncated>false</IsTruncated></ListBucketResult>'),
            '*' => Http::response(''),
        ]);

        Artisan::call('panel:backup', ['--trigger' => 'nightly']);

        $run = DB::table('backup_runs')->first();
        $this->assertSame('ok', $run->status);
        $this->assertCount(5, json_decode($run->files, true)); // 2 databases + 3 file archives
        $this->assertSame(5, $run->uploaded);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), '/backups/api.panel.test/') && str_contains($r->url(), 'demo-shop.db.demo_shop.sql.gz')
            && str_starts_with($r->header('Authorization')[0], 'AWS4-HMAC-SHA256 Credential=KEY/'));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'old.files.tar.gz'));
        $this->assertFalse(app(Backups::class)->state()['running']);

        $msg = collect(Telegram::$fakeCalls)->last(fn ($c) => $c[0] === 'sendMessage')[1]['text'];
        $this->assertStringContainsString('Backup done', $msg);
        $this->assertStringContainsString('off-site ✔', $msg);
    }

    public function test_page_restore_page_and_restore_with_a_safety_copy(): void
    {
        $this->actingAs(Admin::first(), 'sanctum');
        Artisan::call('panel:backup', ['--trigger' => 'manual']);
        $file = collect(app(Backups::class)->local()['files'])->firstWhere('kind', 'database')['file'];

        $this->getJson('/api/admin/dynamic-page?path=/backups')->assertOk()->assertSee('demo-shop')->assertSee('Not set up');
        $this->getJson('/api/admin/dynamic-page?path=' . urlencode('/backups/restore') . '&file=' . urlencode($file))->assertOk()->assertSee('Safety copy');

        $this->travel(2)->minutes();
        Artisan::call('panel:backup', ['--trigger' => 'restore', '--restore' => $file]);
        $this->assertSame(['manual', 'before-restore', 'restore'], DB::table('backup_runs')->orderBy('id')->pluck('trigger')->all());
        $this->assertSame('ok', DB::table('backup_runs')->where('trigger', 'restore')->value('status'));
        $this->assertStringContainsString('Restored', collect(Telegram::$fakeCalls)->last(fn ($c) => $c[0] === 'sendMessage')[1]['text']);

        $this->postJson('/api/admin/backups/restore?file=../../etc/passwd')->assertStatus(422);
        $this->postJson('/api/admin/backups/run?target=nope')->assertStatus(422);
    }

    public function test_settings_refuse_storage_that_does_not_work(): void
    {
        $this->actingAs(Admin::first(), 'sanctum');
        Http::fake(['*' => Http::response('<Error><Message>Access Denied</Message></Error>', 403)]);
        $this->putJson('/api/admin/backups/settings', ['backup_enabled' => true, 'backup_time' => '03:15', 'backup_keep_days' => 7, 's3_keep_days' => 30,
            's3_endpoint' => 'acc.r2.cloudflarestorage.com', 's3_bucket' => 'backups', 's3_key' => 'K', 's3_secret' => 'S'])
            ->assertStatus(422)->assertJsonFragment(['s3_endpoint' => ['The storage did not accept a test file: Storage PUT failed: Access Denied']]);
        $this->assertNull(app(Settings::class)->get('s3_key'));
        $this->assertSame('03:15', app(Backups::class)->time());
    }
}
