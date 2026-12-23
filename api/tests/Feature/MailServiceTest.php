<?php

namespace Tests\Feature;

use App\Models\Mail\MailDomain;
use App\Models\Mail\Mailbox;
use App\Models\Site;
use App\Services\Webmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MailServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The mail tables live on their own connection: use a throwaway one, never the dev file.
        config(['database.connections.mail' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        \Illuminate\Support\Facades\DB::purge('mail');
        $db = \Illuminate\Support\Facades\DB::connection('mail');
        $db->statement('CREATE TABLE virtual_domains (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(50) NOT NULL)');
        $db->statement('CREATE TABLE virtual_users (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, password VARCHAR(106) NOT NULL, email VARCHAR(100) NOT NULL UNIQUE)');
        $db->statement('CREATE TABLE virtual_aliases (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, source VARCHAR(100) NOT NULL, destination VARCHAR(100) NOT NULL)');
    }

    public function test_mail_off_keeps_everything_and_on_brings_webmail_back(): void
    {
        config(['panel.helper.mode' => 'fake']);
        Cache::flush();
        Cache::forever('fake.webmail', true);
        $domain = MailDomain::query()->create(['name' => 'example.org']);
        Mailbox::query()->create(['domain_id' => $domain->id, 'email' => 'info@example.org', 'password' => '{SHA512-CRYPT}x']);
        $webmail = app(Webmail::class);
        $this->assertStringContainsString('ready', $webmail->ensureSite('example.org'));

        Artisan::call('panel:webmail', ['--mail' => 'off']);
        Cache::forget('panel.mail-service');
        $this->assertFalse($webmail->mailOn());
        $this->assertFalse($webmail->status(true)['installed']);
        $this->assertFalse(Site::query()->where('domain', 'mail.example.org')->value('enabled'));
        $this->assertSame(1, Mailbox::query()->count());
        $this->assertSame(1, MailDomain::query()->count());
        $this->assertSame('succeeded', $webmail->state()['status']);

        Artisan::call('panel:webmail', ['--mail' => 'on']);
        Cache::forget('panel.mail-service');
        $this->assertTrue($webmail->mailOn());
        $this->assertTrue($webmail->status(true)['installed']);
        $this->assertTrue(Site::query()->where('domain', 'mail.example.org')->value('enabled'));
        $this->assertSame(1, Site::query()->where('domain', 'mail.example.org')->count());
    }
}
