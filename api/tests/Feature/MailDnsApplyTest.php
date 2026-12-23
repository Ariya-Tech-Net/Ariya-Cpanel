<?php

namespace Tests\Feature;

use App\Services\Cloudflare;
use App\Services\MailDns;
use App\Services\ServerHelper;
use App\Services\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * "Publish DNS" on a domain whose zone already has an A record on mail./autoconfig.:
 * Cloudflare refuses a CNAME beside it, and that used to fail the whole publish (422)
 * even though the records mail depends on had been written.
 */
class MailDnsApplyTest extends TestCase
{
    public function test_an_existing_a_record_is_kept_and_the_publish_still_succeeds(): void
    {
        config(['cache.default' => 'array']);
        Cache::flush();

        $settings = Mockery::mock(Settings::class);
        $settings->shouldReceive('get')->andReturnUsing(fn ($key) => [
            'mail_host' => 'mail.ariya-tech.net', 'server_ip' => '203.0.113.5', 'cloudflare_token' => 'cf-token',
        ][$key] ?? null);
        $helper = Mockery::mock(ServerHelper::class);
        $helper->shouldReceive('call')->with('dkim-show', ['example.org'])
            ->andReturn(['exists' => true, 'host' => 'default._domainkey.example.org', 'value' => 'v=DKIM1; k=rsa; p=ABC']);

        $created = [];
        Http::fake(function ($request) use (&$created) {
            $url = $request->url();
            if (str_contains($url, '/zones?') || str_ends_with(parse_url($url, PHP_URL_PATH), '/zones')) {
                return Http::response(['success' => true, 'result' => [['id' => 'z1', 'name' => 'example.org', 'status' => 'active', 'plan' => ['name' => 'Free']]], 'result_info' => ['total_pages' => 1]]);
            }
            if ($request->method() === 'GET') {
                return Http::response(['success' => true, 'result' => [
                    ['id' => 'r1', 'type' => 'A', 'name' => 'mail.example.org', 'content' => '198.51.100.7'],
                ], 'result_info' => ['total_pages' => 1]]);
            }
            $created[] = $request['type'] . ' ' . $request['name'];
            if ($request['name'] === 'autoconfig.example.org') {
                return Http::response(['success' => false, 'errors' => [['code' => 81053, 'message' => 'An A, AAAA, or CNAME record with that host already exists.']]], 400);
            }

            return Http::response(['success' => true, 'result' => ['id' => 'new']]);
        });

        $dns = new MailDns($settings, $helper, new Cloudflare($settings));
        $report = $dns->apply('example.org');

        // MX, SPF, DKIM, DMARC written; mail. kept as the owner's A record (never sent);
        // autoconfig. refused by Cloudflare is reported, not fatal.
        $this->assertSame(['MX example.org', 'TXT example.org', 'TXT default._domainkey.example.org', 'TXT _dmarc.example.org', 'CNAME autoconfig.example.org'], $created);
        $this->assertContains('mail.example.org CNAME: skipped (kept the existing A record)', $report);
        $this->assertStringStartsWith('autoconfig.example.org CNAME: skipped (Cloudflare:', collect($report)->last());
    }

    public function test_a_required_record_refused_still_fails_the_publish(): void
    {
        config(['cache.default' => 'array']);
        Cache::flush();
        $settings = Mockery::mock(Settings::class);
        $settings->shouldReceive('get')->andReturnUsing(fn ($key) => ['mail_host' => 'mail.example.org', 'server_ip' => '203.0.113.5', 'cloudflare_token' => 't'][$key] ?? null);
        $helper = Mockery::mock(ServerHelper::class);
        $helper->shouldReceive('call')->andReturn(['exists' => false]);
        Http::fake(fn ($request) => $request->method() === 'GET'
            ? Http::response(['success' => true, 'result' => str_contains($request->url(), 'dns_records') ? [] : [['id' => 'z1', 'name' => 'example.org', 'status' => 'active']], 'result_info' => ['total_pages' => 1]])
            : Http::response(['success' => false, 'errors' => [['code' => 9000, 'message' => 'bad MX']]], 400));

        $this->expectException(\App\Services\HelperException::class);
        (new MailDns($settings, $helper, new Cloudflare($settings)))->apply('example.org');
    }
}
