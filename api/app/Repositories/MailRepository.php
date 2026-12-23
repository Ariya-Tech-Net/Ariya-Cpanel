<?php

namespace App\Repositories;

use App\Models\Mail\Forwarder;
use App\Models\Mail\MailDomain;
use App\Models\Mail\Mailbox;
use App\Schemas\Mail\ForwarderForm;
use App\Schemas\Mail\ForwarderTable;
use App\Schemas\Mail\MailboxForm;
use App\Schemas\Mail\MailboxTable;
use App\Schemas\Mail\MailDomainTable;
use App\Services\Activity;
use App\Services\Cloudflare;
use App\Services\HelperException;
use App\Services\MailDns;
use App\Services\ServerHelper;
use App\Services\Settings;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Show\DynamicShow;
use AriyaTech\DynamicUI\Models\Show\Sections\KeyValueSection;
use AriyaTech\DynamicUI\Models\Show\Sections\TableSection;
use AriyaTech\DynamicUI\Models\Show\ShowAction;
use AriyaTech\DynamicUI\Models\Show\ShowColumn;
use AriyaTech\DynamicUI\Models\Show\ShowField;
use AriyaTech\DynamicUI\Models\Table\TableFilter;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class MailRepository
{
    public function __construct(
        private readonly ServerHelper $helper,
        private readonly MailDns $dns,
        private readonly Cloudflare $cloudflare,
        private readonly Settings $settings,
    ) {
    }

    private function filters(Request $request): array
    {
        $filters = $request->all();
        if (is_string($filters['filters'] ?? null)) {
            $filters['filters'] = json_decode($filters['filters'], true) ?: [];
        }

        return $filters;
    }

    /** Bytes per mailbox, from `du` on the maildirs (cached: du is slow). */
    public function usage(): array
    {
        try {
            return Cache::remember('panel.mail-usage', 300, fn () => $this->helper->call('mail-usage')['usage'] ?? []);
        } catch (HelperException) {
            return [];
        }
    }

    // ---- Domains ------------------------------------------------------------

    public function domains(Request $request): LengthAwarePaginator
    {
        $page = TableFilter::for((new MailDomainTable)->build())
            ->apply(MailDomain::query()->withCount(['mailboxes', 'forwarders']), $this->filters($request));
        $cloudflare = $this->cloudflare->configured();
        $page->setCollection($page->getCollection()->map(fn ($d) => MailDomainTable::row($d, $this->dns->summary($d->name), $cloudflare)));

        return $page;
    }

    /**
     * Email domains as a page (not a bare table) so it can carry a Refresh button:
     * the DNS columns are cached a minute, and Refresh re-checks them now.
     */
    public function domainsPage(): DynamicShow
    {
        $cloudflare = $this->cloudflare->configured();
        $webmail = app(\App\Services\Webmail::class);
        $wm = $webmail->status();
        $job = $webmail->state();
        $sites = \App\Models\Site::query()->pluck('domain')->flip();
        $rows = MailDomain::query()->withCount(['mailboxes', 'forwarders'])->orderBy('name')->get()
            ->map(fn ($d) => ['accounts' => $d->mailboxes_count . ($d->forwarders_count ? " · {$d->forwarders_count} fwd" : '')]
                + MailDomainTable::row($d, $this->dns->summary($d->name), $cloudflare, isset($sites[MailDns::host($d->name)])))->all();
        $colors = ['OK' => BadgeColor::Green, 'Wrong' => BadgeColor::Amber, 'Missing' => BadgeColor::Red, 'No key' => BadgeColor::Red];
        $mailOn = $webmail->mailOn() !== false;
        $missing = $wm['installed'] && $mailOn ? count($webmail->missing()) : 0;
        $running = $job['running'] ?? false;

        $show = DynamicShow::make('Email domains', 'Domains that receive mail on this server, each as mail.<domain>. Its A record, MX, SPF, DKIM and DMARC are checked live; '
            . 'Refresh checks them again now (after a DNS change). '
            . (! $mailOn ? 'THE MAIL SERVICE IS OFF (Panel settings): nothing is received or sent; mailboxes and accounts are kept.'
                : ($wm['installed'] ? "Webmail: Roundcube {$wm['version']} on every mail.<domain> site." : 'Webmail: Roundcube is not installed.')), LucideIcons::Mail)
            ->actions(array_values(array_filter([
                ShowAction::link('Add email domain', '/mail/domains/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess),
                ! $running && $mailOn && ! $wm['installed'] && empty($wm['helper_outdated'])
                    ? ShowAction::link('Install Roundcube', route('admin.mail.webmail'), LucideIcons::Download, FormMethods::Post, TailwindClasses::TextSuccess) : null,
                ! $running && $missing
                    ? ShowAction::link("Add webmail sites ({$missing})", route('admin.mail.webmail'), LucideIcons::Globe, FormMethods::Post, TailwindClasses::TextSuccess) : null,
                ShowAction::link('Refresh', route('admin.mail.domains.refresh'), LucideIcons::RefreshCw, FormMethods::Post),
            ])));

        if ($running || (isset($job['finished_at']) && now()->diffInMinutes(\Carbon\Carbon::parse($job['finished_at'])) < 30)) {
            $what = match ($job['mail'] ?? null) { 'off' => 'Turning the mail service off', 'on' => 'Turning the mail service on', default => 'Webmail setup' };
            $show->section(KeyValueSection::make($what . ($running ? '…' : (($job['status'] ?? '') === 'succeeded' ? ' — finished' : ' — failed')), LucideIcons::Inbox)->addMany([
                ShowField::html('Progress', '<pre style="white-space:pre-wrap;margin:0;font-size:12px;line-height:1.6">'
                    . e(implode("\n", $job['lines'] ?? []) ?: 'Starting…') . '</pre>')->colSpan(2),
            ]));
        }

        return $show->section(TableSection::make('Domains', LucideIcons::Mail, 'No email domains yet — click Add email domain.')
                ->columns([
                    ShowColumn::actions('name', 'Domain'),
                    ShowColumn::make('accounts', 'Accounts'),
                    ShowColumn::badge('dns_mail', 'mail. A', $colors),
                    ShowColumn::badge('dns_mx', 'MX', $colors),
                    ShowColumn::badge('dns_spf', 'SPF', $colors),
                    ShowColumn::badge('dns_dkim', 'DKIM', $colors),
                    ShowColumn::badge('dns_dmarc', 'DMARC', $colors),
                    ShowColumn::actions(),
                ])
                ->rows($rows)
                ->sortableColumns([]));
    }

    /** Drop the cached DNS answers of every email domain, so the next load checks them live. */
    public function refreshDns(): int
    {
        $names = MailDomain::query()->pluck('name');
        $names->each(fn ($name) => $this->dns->forget($name));

        return $names->count();
    }

    /** @return array{domain: MailDomain, report: array<int, string>} */
    public function storeDomain(array $data): array
    {
        $domain = MailDomain::query()->create(['name' => $data['name']]);
        Activity::log('mail.domain.create', $domain->name);
        $report = ["Email domain {$domain->name} added."];

        if (! empty($data['dkim'])) {
            $report[] = $this->generateDkim($domain, false);
        }
        if (! empty($data['apply_dns'])) {
            $report[] = $this->applyDns($domain);
        }

        return ['domain' => $domain, 'report' => $report];
    }

    public function destroyDomain(MailDomain $domain): void
    {
        $emails = $domain->mailboxes()->pluck('email');
        $domain->delete(); // cascades to virtual_users / virtual_aliases (FKs)
        foreach ($emails as $email) {
            try {
                $this->helper->call('mailbox-purge', [$email]);
            } catch (HelperException) {
                // The account is gone either way; a leftover maildir only costs disk.
            }
        }
        try {
            $this->helper->call('dkim-remove', [$domain->name]);
        } catch (HelperException) {
        }
        Activity::log('mail.domain.delete', $domain->name, true, $emails->count() . ' accounts removed');
    }

    public function generateDkim(MailDomain $domain, bool $rotate): string
    {
        try {
            $this->helper->call('dkim-generate', array_filter([$domain->name, 'default', $rotate ? '--force' : null]));
            Activity::log('mail.dkim', $domain->name, true, $rotate ? 'rotated' : 'generated');

            return 'DKIM key ' . ($rotate ? 'rotated' : 'generated') . ' — publish the new TXT record.';
        } catch (HelperException $e) {
            Activity::log('mail.dkim', $domain->name, false, $e->getMessage());

            return 'DKIM: ' . $e->getMessage();
        }
    }

    public function applyDns(MailDomain $domain): string
    {
        try {
            // Publishing means "make it right": a domain without a DKIM key gets one first,
            // otherwise its DKIM record could never be published.
            if (($this->dns->summary($domain->name)['dkim'] ?? null) === 'missing key') {
                $this->helper->call('dkim-generate', [$domain->name, 'default']);
            }
            $lines = $this->dns->apply($domain->name);
            $this->dns->forget($domain->name);
            Activity::log('mail.dns', $domain->name, true, implode("\n", $lines));
            // With mail.<domain> pointing here, give it its certificate in Postfix/Dovecot.
            // A brand-new record can take a minute to be seen by Let's Encrypt: say so.
            sleep(config('panel.helper.mode') === 'fake' ? 0 : 5);
            $host = $this->secureMailHost($domain);

            return 'Cloudflare: ' . implode('; ', $lines) . ' — ' . $host;
        } catch (HelperException $e) {
            Activity::log('mail.dns', $domain->name, false, $e->getMessage());

            return 'DNS records were not published: ' . $e->getMessage();
        }
    }

    /**
     * Make mail.<domain> a working mail server name here: a certificate for it, presented
     * by Postfix and Dovecot. Needs its A record to point at this server first.
     */
    public function secureMailHost(MailDomain $domain): string
    {
        $host = MailDns::host($domain->name);
        try {
            $r = $this->helper->call('mail-host', [], ['domain' => $domain->name], 300);
            Activity::log('mail.host', $host, true, implode("\n", $r['steps'] ?? []));
            // With Roundcube installed, every mail.<domain> also serves webmail.
            $webmail = app(\App\Services\Webmail::class);
            $site = $webmail->status()['installed'] ? ' ' . $webmail->ensureSite($domain->name) . '.' : '';

            return "{$host} is ready: mail apps can use it for IMAP, POP3 and SMTP.{$site}";
        } catch (HelperException $e) {
            Activity::log('mail.host', $host, false, $e->getMessage());

            return "{$host} has no certificate yet — " . (str_contains($e->getMessage(), 'certbot')
                ? 'its A record may still be propagating; click "Secure ' . $host . '" in a minute.'
                : mb_substr($e->getMessage(), 0, 500));
        }
    }

    public function showDomain(MailDomain $domain): DynamicShow
    {
        $usage = $this->usage();
        $mailHost = MailDns::host($domain->name);
        $colors = ['ok' => BadgeColor::Green, 'different' => BadgeColor::Amber, 'missing' => BadgeColor::Red, 'missing key' => BadgeColor::Red, 'optional' => BadgeColor::Gray];

        $rows = [];
        $expected = $this->dns->expected($domain->name);
        foreach ($expected as $i => $r) {
            $status = $this->dns->check($r);
            $rows[] = [
                'id' => $i,
                'type' => $r['type'],
                'name' => $r['name'],
                'value' => ($r['priority'] ? $r['priority'] . ' ' : '') . $r['value'],
                'status' => $status === 'ok' ? 'ok' : ($r['required'] ? $status : 'optional'),
            ];
        }

        $hasKey = collect($expected)->contains(fn ($r) => str_contains($r['name'], '._domainkey.') && ! str_starts_with($r['value'], '('));

        $dnsSection = TableSection::make('DNS records for email', LucideIcons::Network)
            ->columns([
                ShowColumn::make('type', 'Type'),
                ShowColumn::make('name', 'Name'),
                ShowColumn::make('value', 'Value'),
                ShowColumn::badge('status', 'Status', $colors),
            ])
            ->rows($rows)
            ->sortableColumns([]);

        $mailboxes = TableSection::make('Email accounts', LucideIcons::Inbox, 'No accounts yet.')
            ->columns([ShowColumn::make('email', 'Account'), ShowColumn::make('usage', 'Disk used'), ShowColumn::actions()])
            ->rows($domain->mailboxes()->orderBy('email')->get()->map(fn (Mailbox $m) => [
                'id' => $m->id,
                'email' => $m->email,
                'usage' => isset($usage[$m->email]) ? MailboxTable::bytes($usage[$m->email]) : '—',
                'actions' => MailboxTable::actions($m),
            ])->all())
            ->action(ShowAction::link('Create account', route('admin.mail.domains.mailbox-form', $domain->id), LucideIcons::MailPlus));

        $forwarders = TableSection::make('Forwarders', LucideIcons::Forward, 'No forwarders yet.')
            ->columns([ShowColumn::make('source', 'Address'), ShowColumn::make('destination', 'Forwards to'), ShowColumn::actions()])
            ->rows($domain->forwarders()->orderBy('source')->get()->map(fn (Forwarder $f) => [
                'id' => $f->id, 'source' => $f->source, 'destination' => $f->destination, 'actions' => ForwarderTable::actions($f),
            ])->all())
            ->action(ShowAction::link('Add forwarder', route('admin.mail.domains.forwarder-form', $domain->id), LucideIcons::Forward));

        $clients = KeyValueSection::make('Mail client settings', LucideIcons::Settings)->addMany([
            ShowField::text('Incoming (IMAP)', "{$mailHost} — port 993, SSL/TLS"),
            ShowField::text('Incoming (POP3)', "{$mailHost} — port 995, SSL/TLS"),
            ShowField::text('Outgoing (SMTP)', "{$mailHost} — port 465 SSL/TLS or 587 STARTTLS"),
            ShowField::text('Username', 'The full email address'),
            ShowField::text('Server name', "Every email domain has its own: {$mailHost}. \"Secure {$mailHost}\" gives it its certificate (Publish DNS does it too)."),
        ]);

        return DynamicShow::make($domain->name, 'Email domain', LucideIcons::Mail)
            ->actions(array_filter([
                $hasKey ? null : ShowAction::link('Generate DKIM key', route('admin.mail.domains.dkim', $domain->id), LucideIcons::KeyRound, FormMethods::Post),
                ! $hasKey ? null : ShowAction::link('Rotate DKIM key', route('admin.mail.domains.dkim', ['domain' => $domain->id, 'rotate' => 1]), LucideIcons::RotateCw, FormMethods::Post, TailwindClasses::TextWarning),
                $this->cloudflare->configured()
                    ? ShowAction::link('Publish DNS in Cloudflare', route('admin.mail.domains.dns', $domain->id), LucideIcons::Cloud, FormMethods::Post, TailwindClasses::TextSuccess)
                    : null,
                ShowAction::link("Secure {$mailHost}", route('admin.mail.domains.mail-host', $domain->id), LucideIcons::Lock, FormMethods::Post),
            ]))
            ->section($dnsSection)
            ->section($mailboxes)
            ->section($forwarders)
            ->section($clients);
    }

    // ---- Mailboxes ----------------------------------------------------------

    public function mailboxes(Request $request): LengthAwarePaginator
    {
        $usage = $this->usage();
        $page = TableFilter::for((new MailboxTable)->build())
            ->apply(Mailbox::query()->with('domain'), $this->filters($request));
        $page->setCollection($page->getCollection()->map(fn ($m) => MailboxTable::row($m, $usage)));

        return $page;
    }

    public function mailboxForm(?Mailbox $mailbox = null, ?int $domainId = null, ?string $redirect = null)
    {
        return (new MailboxForm($domainId, $redirect))->build($mailbox);
    }

    public function storeMailbox(MailDomain $domain, string $local, string $password): Mailbox
    {
        $mailbox = Mailbox::query()->create([
            'domain_id' => $domain->id,
            'email' => strtolower($local) . '@' . $domain->name,
            'password' => Mailbox::hashPassword($password),
        ]);
        Activity::log('mail.account.create', $mailbox->email);

        return $mailbox;
    }

    public function updateMailboxPassword(Mailbox $mailbox, string $password): void
    {
        $mailbox->update(['password' => Mailbox::hashPassword($password)]);
        Activity::log('mail.account.password', $mailbox->email);
    }

    public function destroyMailbox(Mailbox $mailbox): void
    {
        $email = $mailbox->email;
        $mailbox->delete();
        try {
            $this->helper->call('mailbox-purge', [$email]);
        } catch (HelperException) {
        }
        Cache::forget('panel.mail-usage');
        Activity::log('mail.account.delete', $email);
    }

    // ---- Forwarders ---------------------------------------------------------

    public function forwarders(Request $request): LengthAwarePaginator
    {
        $page = TableFilter::for((new ForwarderTable)->build())->apply(Forwarder::query(), $this->filters($request));
        $page->setCollection($page->getCollection()->map(fn ($f) => ForwarderTable::row($f)));

        return $page;
    }

    public function forwarderForm(?Forwarder $forwarder = null, ?int $domainId = null, ?string $redirect = null)
    {
        return (new ForwarderForm($domainId, $redirect))->build($forwarder);
    }

    public function saveForwarder(?Forwarder $forwarder, MailDomain $domain, string $local, array $destinations): Forwarder
    {
        // `@domain` is Postfix's catch-all key in virtual_alias_maps.
        $source = $local === '*' ? '@' . $domain->name : strtolower($local) . '@' . $domain->name;
        $forwarder ??= new Forwarder;
        $forwarder->fill([
            'domain_id' => $domain->id,
            'source' => $source,
            'destination' => implode(',', array_map(fn ($d) => strtolower(trim($d)), $destinations)),
        ])->save();
        Activity::log('mail.forwarder.save', $source, true, $forwarder->destination);

        return $forwarder;
    }

    public function destroyForwarder(Forwarder $forwarder): void
    {
        $forwarder->delete();
        Activity::log('mail.forwarder.delete', $forwarder->source);
    }
}
