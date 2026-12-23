<?php

namespace App\Services;

/**
 * The DNS records a mail domain on this server needs (MX, SPF, DKIM, DMARC and the
 * autoconfig names), what is published right now, and pushing the missing ones to
 * Cloudflare.
 */
class MailDns
{
    public function __construct(
        private readonly Settings $settings,
        private readonly ServerHelper $helper,
        private readonly Cloudflare $cloudflare,
    ) {
    }

    /**
     * @return array<int, array{key: string, type: string, name: string, value: string, priority: ?int, prefix: ?string, required: bool}>
     */
    public function expected(string $domain): array
    {
        // Every mail domain is served by this server under its own name: mail.<domain>
        // is an A record to the server, and the MX and autoconfig point at it.
        $mailHost = self::host($domain);
        $ip = $this->settings->get('server_ip');
        $policy = $this->settings->get('dmarc_policy') ?: 'quarantine';

        $records = [
            ['key' => 'mail', 'type' => 'A', 'name' => $mailHost, 'value' => $ip, 'priority' => null, 'prefix' => null, 'required' => true],
            ['key' => 'mx', 'type' => 'MX', 'name' => $domain, 'value' => $mailHost, 'priority' => 10, 'prefix' => null, 'required' => true],
            ['key' => 'spf', 'type' => 'TXT', 'name' => $domain, 'value' => "v=spf1 a mx ip4:{$ip} ~all", 'priority' => null, 'prefix' => 'v=spf1', 'required' => true],
        ];

        try {
            $dkim = $this->helper->call('dkim-show', [$domain]);
        } catch (HelperException) {
            $dkim = ['exists' => false];
        }
        $records[] = ($dkim['exists'] ?? false)
            ? ['key' => 'dkim', 'type' => 'TXT', 'name' => $dkim['host'], 'value' => $dkim['value'], 'priority' => null, 'prefix' => 'v=DKIM1', 'required' => true]
            : ['key' => 'dkim', 'type' => 'TXT', 'name' => "default._domainkey.{$domain}", 'value' => '(generate a DKIM key first)', 'priority' => null, 'prefix' => 'v=DKIM1', 'required' => true];

        $records[] = ['key' => 'dmarc', 'type' => 'TXT', 'name' => "_dmarc.{$domain}", 'value' => "v=DMARC1; p={$policy}; rua=mailto:postmaster@{$domain}", 'priority' => null, 'prefix' => 'v=DMARC1', 'required' => true];

        $records[] = ['key' => 'autoconfig', 'type' => 'CNAME', 'name' => "autoconfig.{$domain}", 'value' => $mailHost, 'priority' => null, 'prefix' => null, 'required' => false];

        return $records;
    }

    /** The domain's own mail server name: mail.<domain>. */
    public static function host(string $domain): string
    {
        return 'mail.' . strtolower($domain);
    }

    /** Whether the live DNS answer already carries what {@see expected()} asks for. */
    public function check(array $record): string
    {
        if (str_starts_with($record['value'], '(')) {
            return 'missing key';
        }

        $type = match ($record['type']) {
            'MX' => DNS_MX, 'TXT' => DNS_TXT, 'CNAME' => DNS_CNAME, default => DNS_A,
        };
        $answers = self::lookup($record['name'], $type);

        foreach ($answers as $a) {
            $value = match ($record['type']) {
                'MX' => $a['target'] ?? '',
                'TXT' => $a['txt'] ?? implode('', $a['entries'] ?? []),
                'CNAME' => $a['target'] ?? '',
                default => $a['ip'] ?? '',
            };
            $value = rtrim(strtolower(trim($value)), '.');

            if ($record['type'] === 'TXT') {
                if ($record['key'] === 'dkim') {
                    // Compare the key itself: Cloudflare may split or re-space the string.
                    $want = preg_replace('/\s+/', '', strtolower($record['value']));
                    if (preg_replace('/\s+/', '', $value) === $want) {
                        return 'ok';
                    }
                } elseif (str_starts_with($value, strtolower($record['prefix']))) {
                    return $value === strtolower($record['value']) ? 'ok' : 'different';
                }

                continue;
            }

            if ($value === strtolower(rtrim($record['value'], '.'))) {
                return 'ok';
            }
        }

        // A CNAME that resolves to the same host through an A record is fine too.
        if ($record['type'] === 'CNAME' && $answers === []) {
            $a = self::lookup($record['name'], DNS_A);
            $target = self::lookup($record['value'], DNS_A);
            if ($a && $target && array_intersect(array_column($a, 'ip'), array_column($target, 'ip'))) {
                return 'ok';
            }
        }

        return $answers ? 'different' : 'missing';
    }

    /**
     * Push every expected record to the domain's Cloudflare zone.
     *
     * @return array<int, string> one line per record
     */
    public function apply(string $domain): array
    {
        $zone = $this->cloudflare->zoneFor($domain);
        if (! $zone) {
            throw new HelperException("No Cloudflare zone found for {$domain}. Add the domain to Cloudflare first.");
        }

        $report = [];
        $zoneRecords = null;
        foreach ($this->expected($domain) as $r) {
            if (str_starts_with($r['value'], '(')) {
                $report[] = "{$r['name']} {$r['type']}: skipped (no DKIM key yet)";
                continue;
            }
            // A CNAME cannot sit beside an A/AAAA on the same name, and Cloudflare refuses it.
            // These CNAMEs are optional conveniences (mail., autoconfig.): a host the owner
            // already pointed somewhere is theirs, never replaced, and must not fail the
            // publish of the records mail actually depends on.
            if ($r['key'] === 'mail') {
                // mail.<domain> must reach this server only: replace a wrong A, and drop
                // a CNAME or AAAA on the name (they would send clients elsewhere).
                $zoneRecords ??= $this->cloudflare->records($zone['id']);
                $report[] = $this->pointMailHost($zone['id'], $zoneRecords, $r);
                continue;
            }
            if ($r['type'] === 'CNAME') {
                $zoneRecords ??= $this->cloudflare->records($zone['id']);
                $taken = collect($zoneRecords)->first(fn ($z) => in_array($z['type'], ['A', 'AAAA'], true)
                    && strtolower($z['name']) === strtolower($r['name']));
                if ($taken) {
                    $report[] = "{$r['name']} CNAME: skipped (kept the existing {$taken['type']} record)";
                    continue;
                }
            }
            $payload = ['type' => $r['type'], 'name' => $r['name'], 'content' => $r['value'], 'ttl' => 1];
            if ($r['type'] === 'MX') {
                $payload['priority'] = $r['priority'];
            }
            if ($r['type'] === 'CNAME') {
                $payload['proxied'] = false; // mail clients need the real host, not the CDN
            }
            try {
                $result = $this->cloudflare->upsert($zone['id'], $payload, $r['type'] === 'TXT' ? $r['prefix'] : null);
            } catch (HelperException $e) {
                if ($r['required']) {
                    throw $e;
                }
                $result = 'skipped (' . $e->getMessage() . ')'; // optional: report it, keep going
            }
            $report[] = "{$r['name']} {$r['type']}: {$result}";
        }

        return $report;
    }

    private function pointMailHost(string $zoneId, array $zoneRecords, array $r): string
    {
        $same = collect($zoneRecords)->filter(fn ($z) => strtolower($z['name']) === strtolower($r['name']));
        $done = [];
        foreach ($same->whereIn('type', ['CNAME', 'AAAA']) as $z) {
            $this->cloudflare->deleteRecord($zoneId, $z['id']);
            $done[] = "removed {$z['type']} → {$z['content']}";
        }
        $a = $same->where('type', 'A')->values();
        $keep = $a->firstWhere('content', $r['value']) ?? $a->first();
        foreach ($a as $z) {
            if ($z['id'] !== $keep['id']) {
                $this->cloudflare->deleteRecord($zoneId, $z['id']);
                $done[] = "removed A → {$z['content']}";
            }
        }
        $payload = ['type' => 'A', 'name' => $r['name'], 'content' => $r['value'], 'ttl' => 1, 'proxied' => false];
        if (! $keep) {
            $this->cloudflare->createRecord($zoneId, $payload);
            $done[] = 'created';
        } elseif ($keep['content'] !== $r['value'] || ($keep['proxied'] ?? false)) {
            $this->cloudflare->updateRecord($zoneId, $keep['id'], $payload);
            $done[] = "updated (was {$keep['content']}" . (($keep['proxied'] ?? false) ? ', proxied' : '') . ')';
        } else {
            $done[] = 'already right';
        }

        return "{$r['name']} A → {$r['value']}: " . implode(', ', $done);
    }

    public const SUMMARY_KEYS = ['mail', 'mx', 'spf', 'dkim', 'dmarc'];

    /**
     * The four records mail delivery depends on, checked live: ok | different |
     * missing | missing key. Cached a minute per domain so the domains table stays
     * quick; {@see forget()} drops it after a publish.
     *
     * @return array<string, string>
     */
    public function summary(string $domain): array
    {
        if (config('panel.helper.mode') === 'fake') {
            // Local development: a believable mix, the same on every load.
            $n = crc32($domain) % 3;

            return [
                'mail' => $n === 1 ? 'different' : 'ok', 'mx' => 'ok', 'spf' => $n === 2 ? 'different' : 'ok',
                'dkim' => \Illuminate\Support\Facades\Cache::has("fake.dkim.{$domain}") ? 'ok' : ($n === 0 ? 'ok' : 'missing key'),
                'dmarc' => $n === 1 ? 'missing' : 'ok',
            ];
        }

        return \Illuminate\Support\Facades\Cache::remember('maildns:summary:' . strtolower($domain), 60, function () use ($domain) {
            $out = [];
            foreach ($this->expected($domain) as $r) {
                if (in_array($r['key'], self::SUMMARY_KEYS, true)) {
                    $out[$r['key']] = $this->check($r);
                }
            }

            return $out;
        });
    }

    /** Drop the cached answers for a domain, so the next check sees the new records. */
    public function forget(string $domain): void
    {
        $cache = \Illuminate\Support\Facades\Cache::store();
        $cache->forget('maildns:summary:' . strtolower($domain));
        foreach ($this->expected($domain) as $r) {
            foreach ([DNS_MX, DNS_TXT, DNS_CNAME, DNS_A] as $type) {
                $cache->forget("dns:{$type}:" . strtolower($r['name']));
            }
        }
    }

    /** A DNS answer, cached for a minute so a page with many records never stalls. */
    public static function lookup(string $name, int $type): array
    {
        if (config('panel.helper.mode') === 'fake') {
            return []; // local development: no real DNS
        }

        return \Illuminate\Support\Facades\Cache::remember("dns:{$type}:" . strtolower($name), 60,
            fn () => @dns_get_record($name, $type) ?: []);
    }
}
