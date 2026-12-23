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
        $mailHost = $this->settings->get('mail_host');
        $ip = $this->settings->get('server_ip');
        $policy = $this->settings->get('dmarc_policy') ?: 'quarantine';

        $records = [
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

        if (strtolower($mailHost) !== strtolower("mail.{$domain}")) {
            $records[] = ['key' => 'mail', 'type' => 'CNAME', 'name' => "mail.{$domain}", 'value' => $mailHost, 'priority' => null, 'prefix' => null, 'required' => false];
        }
        $records[] = ['key' => 'autoconfig', 'type' => 'CNAME', 'name' => "autoconfig.{$domain}", 'value' => $mailHost, 'priority' => null, 'prefix' => null, 'required' => false];

        return $records;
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
        foreach ($this->expected($domain) as $r) {
            if (str_starts_with($r['value'], '(')) {
                $report[] = "{$r['name']} {$r['type']}: skipped (no DKIM key yet)";
                continue;
            }
            $payload = ['type' => $r['type'], 'name' => $r['name'], 'content' => $r['value'], 'ttl' => 1];
            if ($r['type'] === 'MX') {
                $payload['priority'] = $r['priority'];
            }
            if ($r['type'] === 'CNAME') {
                $payload['proxied'] = false; // mail clients need the real host, not the CDN
            }
            $result = $this->cloudflare->upsert($zone['id'], $payload, $r['type'] === 'TXT' ? $r['prefix'] : null);
            $report[] = "{$r['name']} {$r['type']}: {$result}";
        }

        return $report;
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
