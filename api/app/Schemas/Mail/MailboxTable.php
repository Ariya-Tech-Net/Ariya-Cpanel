<?php

namespace App\Schemas\Mail;

use App\Models\Mail\Mailbox;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

class MailboxTable extends ResourceTable
{
    protected function columns(): array
    {
        return [
            TableColumn::text('email', 'Email account')->cardTitle(),
            TableColumn::text('domain_name', 'Domain')->notSortable()->notSearchable(),
            TableColumn::text('usage', 'Disk used')->notSortable()->notSearchable(),
            TableColumn::actions(),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.mail.mailboxes.index');
    }

    protected function dataKey(): ?string
    {
        return 'mailboxes';
    }

    protected function createUrl(): ?string
    {
        return '/mail/accounts/create';
    }

    protected function createLabel(): ?string
    {
        return 'Create account';
    }

    protected function defaultSort(): ?array
    {
        return ['email', 'asc'];
    }

    protected function quickSearch(): bool
    {
        return true;
    }

    public static function actions(Mailbox $m): array
    {
        return [
            (new ColumnAction(link: "/mail/accounts/{$m->id}/edit", iconName: LucideIcons::KeyRound))->tooltip('Change password')->toArray(),
            (new ColumnAction(link: route('admin.mail.mailboxes.destroy', $m->id), emitName: ColumnAction::deleteButtonClickedEventName,
                iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete account and its mail')->toArray(),
        ];
    }

    public static function row(Mailbox $m, array $usage): array
    {
        return [
            'id' => $m->id,
            'email' => $m->email,
            'domain_name' => $m->domain?->name,
            'usage' => isset($usage[$m->email]) ? self::bytes($usage[$m->email]) : '—',
            'actions' => self::actions($m),
        ];
    }

    public static function bytes(int $b): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($b >= 1024 && $i < 4) {
            $b /= 1024;
            $i++;
        }

        return round($b, 1) . ' ' . $units[$i];
    }
}
