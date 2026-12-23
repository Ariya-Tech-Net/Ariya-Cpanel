<?php

namespace App\Services;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A small S3 client (AWS Signature V4, path-style URLs) — enough for the off-site
 * copy of backups on Cloudflare R2, AWS S3, Backblaze B2 or MinIO, without the SDK.
 * Uploads stream from disk with an unsigned payload (allowed over HTTPS).
 */
class S3
{
    public const MAX_PUT = 5_000_000_000; // a single PUT; larger archives stay local only

    public function __construct(
        private readonly string $endpoint,
        private readonly string $bucket,
        private readonly string $key,
        private readonly string $secret,
        private readonly string $region = 'auto',
    ) {
    }

    public static function fromSettings(): ?self
    {
        $s = app(Settings::class);
        $endpoint = trim((string) $s->get('s3_endpoint'));
        $bucket = trim((string) $s->get('s3_bucket'));
        if ($endpoint === '' || $bucket === '' || ! $s->get('s3_key') || ! $s->get('s3_secret')) {
            return null;
        }

        return new self(rtrim(str_starts_with($endpoint, 'http') ? $endpoint : "https://{$endpoint}", '/'), $bucket,
            (string) $s->get('s3_key'), (string) $s->get('s3_secret'), trim((string) $s->get('s3_region')) ?: 'auto');
    }

    public function put(string $key, string $path): void
    {
        $size = filesize($path);
        if ($size > self::MAX_PUT) {
            throw new \RuntimeException(basename($path) . ' is over 5 GB: kept on this server only.');
        }
        $stream = Utils::streamFor(fopen($path, 'rb'));
        $this->send('PUT', $key, [], ['Content-Length' => (string) $size, 'Content-Type' => 'application/gzip'], $stream, 3600);
    }

    public function get(string $key, string $path): void
    {
        $this->send('GET', $key, [], [], null, 3600, $path);
    }

    public function delete(string $key): void
    {
        $this->send('DELETE', $key);
    }

    /** @return array<int, array{key: string, bytes: int, modified: int}> */
    public function list(string $prefix = ''): array
    {
        $items = [];
        $token = null;
        do {
            $query = ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1000'] + ($token ? ['continuation-token' => $token] : []);
            $xml = simplexml_load_string($this->send('GET', '', $query)->body());
            foreach ($xml->Contents ?? [] as $c) {
                $items[] = ['key' => (string) $c->Key, 'bytes' => (int) $c->Size, 'modified' => strtotime((string) $c->LastModified)];
            }
            $token = (string) ($xml->IsTruncated ?? '') === 'true' ? (string) $xml->NextContinuationToken : null;
        } while ($token);

        return $items;
    }

    /** AWS Signature V4 "Authorization" header for the given (lower-case) signed headers. */
    public static function authorization(string $method, string $path, string $qs, array $signed, string $payload, string $now, string $region, string $key, string $secret): string
    {
        $date = substr($now, 0, 8);
        ksort($signed);
        $canonical = implode("\n", [$method, $path, $qs,
            implode('', array_map(fn ($k, $v) => "{$k}:" . trim((string) $v) . "\n", array_keys($signed), $signed)), implode(';', array_keys($signed)), $payload]);
        $scope = "{$date}/{$region}/s3/aws4_request";
        $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $region, hash_hmac('sha256', $date, 'AWS4' . $secret, true), true), true), true);
        $signature = hash_hmac('sha256', "AWS4-HMAC-SHA256\n{$now}\n{$scope}\n" . hash('sha256', $canonical), $k);

        return "AWS4-HMAC-SHA256 Credential={$key}/{$scope}, SignedHeaders=" . implode(';', array_keys($signed)) . ", Signature={$signature}";
    }

    private function send(string $method, string $key, array $query = [], array $headers = [], $body = null, int $timeout = 60, ?string $sink = null): Response
    {
        $host = parse_url($this->endpoint, PHP_URL_HOST) . (($port = parse_url($this->endpoint, PHP_URL_PORT)) ? ":{$port}" : '');
        $path = '/' . rawurlencode($this->bucket) . ($key !== '' ? '/' . implode('/', array_map('rawurlencode', explode('/', $key))) : '');
        ksort($query);
        $qs = implode('&', array_map(fn ($k, $v) => rawurlencode($k) . '=' . rawurlencode((string) $v), array_keys($query), $query));
        $now = gmdate('Ymd\THis\Z');
        $payload = $body === null ? hash('sha256', '') : 'UNSIGNED-PAYLOAD';
        $auth = self::authorization($method, $path, $qs, ['host' => $host, 'x-amz-content-sha256' => $payload, 'x-amz-date' => $now],
            $payload, $now, $this->region, $this->key, $this->secret);

        $request = Http::timeout($timeout)->connectTimeout(15)->withHeaders($headers + [
            'Authorization' => $auth, 'x-amz-content-sha256' => $payload, 'x-amz-date' => $now,
        ]);
        if ($sink) {
            $request = $request->sink($sink);
        }
        if ($body !== null) {
            $request = $request->withBody($body, $headers['Content-Type'] ?? 'application/octet-stream');
        }
        $url = $this->endpoint . $path . ($qs !== '' ? "?{$qs}" : '');
        $response = $request->send($method, $url);
        if ($response->failed()) {
            $msg = preg_match('#<Message>(.*?)</Message>#s', $response->body(), $m) ? $m[1] : 'HTTP ' . $response->status();
            throw new \RuntimeException("Storage {$method} failed: {$msg}");
        }

        return $response;
    }
}
