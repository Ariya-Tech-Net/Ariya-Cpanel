<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Site;
use App\Repositories\CertificateRepository;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CertificateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake']);
        Cache::flush();
        $this->actingAs(Admin::query()->create(['name' => 'R', 'email' => 'r@example.com', 'password' => 'x']), 'sanctum');
    }

    private function page(string $path): string
    {
        return json_encode($this->getJson('/api/admin/dynamic-page?path=' . urlencode($path))->assertOk()->json(), JSON_UNESCAPED_SLASHES);
    }

    public function test_list_shows_path_source_and_view(): void
    {
        $page = $this->page('/certificates');
        $this->assertStringContainsString('/etc/letsencrypt/live/demo-company.com/', $page);
        $this->assertStringContainsString("Let's Encrypt", $page);
        $this->assertStringContainsString('"link":"/certificates/demo-company.com"', $page);
        $this->assertStringContainsString('Cloudflare origin certificate', $page);

        $show = $this->page('/certificates/demo-company.com');
        foreach (['/etc/letsencrypt/live/demo-company.com/fullchain.pem', '/etc/letsencrypt/live/demo-company.com/privkey.pem',
            'BEGIN CERTIFICATE', 'SHA-256 fingerprint', 'Renew if due', '/etc/letsencrypt/renewal/demo-company.com.conf'] as $see) {
            $this->assertStringContainsString($see, $show);
        }
        $this->getJson('/api/admin/dynamic-page?path=' . urlencode('/certificates/nope.example'))->assertNotFound();
    }

    public function test_cloudflare_origin_certificate(): void
    {
        $this->postJson('/api/admin/certificates/cloudflare', ['hostnames' => ['shop.example.com'], 'validity' => 5475])
            ->assertStatus(422)->assertSee('Cloudflare is not connected');

        app(Settings::class)->set('cloudflare_token', 'cf-test-token');
        Http::fake(['api.cloudflare.com/client/v4/certificates' => Http::response(['success' => true, 'result' => [
            'id' => '328578533902268680212849205732770752308931942346', 'certificate' => "-----BEGIN CERTIFICATE-----\nMIIFake\n-----END CERTIFICATE-----",
            'hostnames' => ['example.com', '*.example.com'], 'expires_on' => '2041-12-24 10:00:00 +0000 UTC',
        ]])]);
        $this->postJson('/api/admin/certificates/cloudflare', ['hostnames' => ['example.com', '*.example.com'], 'validity' => 3])->assertStatus(422);
        $this->postJson('/api/admin/certificates/cloudflare', ['hostnames' => ['Example.com', '*.example.com'], 'validity' => 5475])
            ->assertOk()->assertJsonPath('redirect_to', '/certificates/example.com');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.cloudflare.com/client/v4/certificates'
            && $r['request_type'] === 'origin-rsa' && $r['requested_validity'] === 5475 && $r['hostnames'] === ['example.com', '*.example.com']
            && str_contains($r['csr'], 'BEGIN CERTIFICATE REQUEST') && $r->hasHeader('Authorization', 'Bearer cf-test-token'));

        $this->assertStringContainsString('/etc/ssl/ariya-panel/example.com/', $this->page('/certificates'));
        $show = $this->page('/certificates/example.com');
        $this->assertStringContainsString('Cloudflare origin certificate', $show);
        $this->assertStringContainsString('328578533902268680212849205732770752308931942346', $show);
        $this->assertStringNotContainsString('Renew if due', $show);

        // The wildcard covers www, so the site can switch to it.
        $site = Site::query()->create(['domain' => 'example.com', 'aliases' => ['www.example.com'], 'type' => 'static', 'enabled' => true, 'max_body_mb' => 64]);
        $this->assertStringContainsString('Use for example.com', $this->page('/certificates/example.com'));
        $this->postJson("/api/admin/certificates/example.com/use?site={$site->id}")->assertOk()->assertSee('now serves HTTPS');
        $this->assertTrue($site->refresh()->ssl);
        $this->assertSame('example.com', $site->cert_name);
        $this->postJson('/api/admin/certificates/example.com/renew')->assertOk(); // the fake helper does not refuse; the real one does
        $this->deleteJson('/api/admin/certificates/example.com')->assertStatus(422)->assertSee('still uses');
    }

    public function test_paste_certificate(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'pasted.example.org'], $key, ['digest_alg' => 'sha256']);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 400, ['digest_alg' => 'sha256']), $pem);
        openssl_pkey_export($key, $keyPem);

        $this->postJson('/api/admin/certificates/upload', ['name' => '../etc', 'certificate' => $pem, 'private_key' => $keyPem])->assertStatus(422);
        $this->postJson('/api/admin/certificates/upload', ['name' => 'Pasted.example.org', 'certificate' => $pem, 'private_key' => $keyPem])
            ->assertOk()->assertJsonPath('redirect_to', '/certificates/pasted.example.org');
        $show = $this->page('/certificates/pasted.example.org');
        $this->assertStringContainsString('Uploaded', $show);
        $this->assertStringNotContainsString('PRIVATE KEY-----', $show);
    }

    public function test_wildcard_coverage(): void
    {
        $this->assertTrue(CertificateRepository::covers(['example.com', '*.example.com'], ['example.com', 'www.example.com']));
        $this->assertFalse(CertificateRepository::covers(['*.example.com'], ['example.com']));
        $this->assertFalse(CertificateRepository::covers(['*.example.com'], ['a.b.example.com']));
        $this->assertFalse(CertificateRepository::covers(['*.example.com'], ['badexample.com']));
        $this->assertTrue(CertificateRepository::covers(['Shop.Example.com'], ['shop.example.com']));
    }
}
