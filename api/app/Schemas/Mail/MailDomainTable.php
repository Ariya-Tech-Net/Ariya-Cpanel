<?php

namespace App\Schemas\Mail;

use App\Models\Mail\MailDomain;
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

    public static function row(MailDomain $d): array
    {
        return [
            'id' => $d->id,
            'name' => [ColumnAction::linkAction(link: "/mail/domains/{$d->id}/show", label: $d->name, iconName: null)],
            'mailboxes_count' => $d->mailboxes_count,
            'forwarders_count' => $d->forwarders_count,
            'actions' => [
                (new ColumnAction(link: "/mail/domains/{$d->id}/show", iconName: LucideIcons::Eye))->tooltip('Accounts & DNS')->toArray(),
                (new ColumnAction(link: route('admin.mail.domains.destroy', $d->id), emitName: ColumnAction::deleteButtonClickedEventName,
                    iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete domain and all its accounts')->toArray(),
            ],
        ];
    }
}
