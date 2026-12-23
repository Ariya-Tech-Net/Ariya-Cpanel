<?php

namespace App\Schemas\Certificates;

use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

class CertificateTable extends ResourceTable
{
    protected function columns(): array
    {
        return [
            TableColumn::text('name', 'Certificate')->cardTitle(),
            TableColumn::text('domains', 'Covers'),
            TableColumn::text('expires_at', 'Expires'),
            TableColumn::number('days_left', 'Days left'),
            TableColumn::text('state', 'Status')->badgeColors([
                'Valid' => BadgeColor::Green, 'Expiring soon' => BadgeColor::Amber, 'Expired' => BadgeColor::Red,
            ]),
            TableColumn::actions(),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.certificates.index');
    }

    protected function dataKey(): ?string
    {
        return 'certificates';
    }

    protected function createUrl(): ?string
    {
        return '/certificates/create';
    }

    protected function createLabel(): ?string
    {
        return 'Issue certificate';
    }

    protected function defaultSort(): ?array
    {
        return ['days_left', 'asc'];
    }

    protected function quickSearch(): bool
    {
        return true;
    }

    public static function row(array $c): array
    {
        $days = (int) ($c['days_left'] ?? 0);

        return [
            'id' => $c['name'],
            'name' => $c['name'],
            'domains' => implode(', ', $c['domains'] ?? []),
            'expires_at' => substr((string) ($c['expires_at'] ?? ''), 0, 16),
            'days_left' => $days,
            'state' => ! ($c['valid'] ?? false) || $days <= 0 ? 'Expired' : ($days <= 20 ? 'Expiring soon' : 'Valid'),
            'actions' => [
                (new ColumnAction(link: route('admin.certificates.renew', ['name' => $c['name']]), iconName: LucideIcons::RefreshCw))
                    ->method(FormMethods::Post)->tooltip('Renew if due')->toArray(),
                (new ColumnAction(link: route('admin.certificates.renew', ['name' => $c['name'], 'force' => 1]), iconName: LucideIcons::RotateCw,
                    tailwindClasses: TailwindClasses::TextWarning))->method(FormMethods::Post)->tooltip('Force renew now')->toArray(),
                (new ColumnAction(link: route('admin.certificates.destroy', ['name' => $c['name']]), emitName: ColumnAction::deleteButtonClickedEventName,
                    iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete')->toArray(),
            ],
        ];
    }
}
