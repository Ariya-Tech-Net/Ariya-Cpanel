<?php

namespace App\Schemas\Mail;

use App\Models\Mail\MailDomain;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

class MailDomainTable extends ResourceTable
{
    protected function columns(): array
    {
        return [
            TableColumn::text('name', 'Domain')->hasAction()->cardTitle(),
            TableColumn::number('mailboxes_count', 'Accounts')->notSearchable(),
            TableColumn::number('forwarders_count', 'Forwarders')->notSearchable(),
            ...array_map(fn ($key) => TableColumn::text("dns_{$key}", $key === 'mail' ? 'mail. A' : strtoupper($key))->notSortable()->notSearchable()
                ->badgeColors(['OK' => BadgeColor::Green, 'Wrong' => BadgeColor::Amber, 'Missing' => BadgeColor::Red, 'No key' => BadgeColor::Red]),
                \App\Services\MailDns::SUMMARY_KEYS),
            TableColumn::actions(),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.mail.domains.index');
    }

    protected function dataKey(): ?string
    {
        return 'domains';
    }

    protected function createUrl(): ?string
    {
        return '/mail/domains/create';
    }

    protected function createLabel(): ?string
    {
        return 'Add email domain';
    }

    protected function defaultSort(): ?array
    {
        return ['name', 'asc'];
    }

    protected function quickSearch(): bool
    {
        return true;
    }

    private const DNS_LABELS = ['ok' => 'OK', 'different' => 'Wrong', 'missing' => 'Missing', 'missing key' => 'No key'];

    /** @param array<string, string> $dns  MailDns::summary() — the live MX/SPF/DKIM/DMARC check */
    public static function row(MailDomain $d, array $dns = [], bool $cloudflare = false, bool $webmail = false): array
    {
        $broken = array_filter($dns, fn ($state) => $state !== 'ok');
        $fix = $broken
            ? ($cloudflare
                ? (new ColumnAction(link: route('admin.mail.domains.dns', $d->id), iconName: LucideIcons::CloudUpload,
                    label: 'Publish DNS', tailwindClasses: TailwindClasses::TextSuccess))->method(FormMethods::Post)
                    ->tooltip('Publish the correct ' . str_replace('MAIL', 'mail. A', strtoupper(implode(', ', array_keys($broken)))) . ' records to Cloudflare')->toArray()
                : (new ColumnAction(link: '/settings', iconName: LucideIcons::Cloud,
                    tailwindClasses: TailwindClasses::TextWarning))->tooltip('Add a Cloudflare token in Panel settings to publish records')->toArray())
            : null;

        return [
            'id' => $d->id,
            'name' => [ColumnAction::linkAction(link: "/mail/domains/{$d->id}/show", label: $d->name, iconName: null)],
            'mailboxes_count' => $d->mailboxes_count,
            'forwarders_count' => $d->forwarders_count,
            ...collect(\App\Services\MailDns::SUMMARY_KEYS)->mapWithKeys(fn ($k) => ["dns_{$k}" => self::DNS_LABELS[$dns[$k] ?? ''] ?? '—'])->all(),
            'actions' => [
                ...($fix ? [$fix] : []),
                ...($webmail ? [(new ColumnAction(link: 'https://' . \App\Services\MailDns::host($d->name), iconName: LucideIcons::Inbox))
                    ->tooltip('Open webmail (https://' . \App\Services\MailDns::host($d->name) . ')')->toArray()] : []),
                (new ColumnAction(link: "/mail/domains/{$d->id}/show", iconName: LucideIcons::Eye))->tooltip('Accounts & DNS')->toArray(),
                (new ColumnAction(link: route('admin.mail.domains.destroy', $d->id), emitName: ColumnAction::deleteButtonClickedEventName,
                    iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete domain and all its accounts')->toArray(),
            ],
        ];
    }
}
