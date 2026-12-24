<?php

namespace App\Schemas\Dns;

use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

class ZoneTable extends ResourceTable
{
    protected function columns(): array
    {
        return [
            TableColumn::text('name', 'Zone')->hasAction()->cardTitle(),
            TableColumn::text('status', 'Status')->badgeColors(['active' => BadgeColor::Green, 'pending' => BadgeColor::Amber]),
            TableColumn::text('plan', 'Plan'),
            TableColumn::text('name_servers', 'Name servers')->notSortable(),
            TableColumn::actions(),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.dns.zones');
    }

    protected function dataKey(): ?string
    {
        return 'zones';
    }

    protected function defaultSort(): ?array
    {
        return ['name', 'asc'];
    }

    protected function quickSearch(): bool
    {
        return true;
    }

    public static function row(array $z): array
    {
        return [
            'id' => $z['id'],
            'name' => [ColumnAction::linkAction(link: "/dns/{$z['id']}", label: $z['name'], iconName: null)],
            'status' => $z['status'],
            'plan' => $z['plan'],
            'name_servers' => implode(', ', $z['name_servers'] ?? []),
            'actions' => [
                ColumnAction::linkAction(route('admin.dns.purge', $z['id']), \AriyaTech\DynamicUI\enums\LucideIcons::Eraser, null,
                    \AriyaTech\DynamicUI\enums\TailwindClasses::TextWarning, null, \AriyaTech\DynamicUI\enums\FormMethods::Post),
            ],
        ];
    }
}
