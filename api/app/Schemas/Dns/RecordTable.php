<?php

namespace App\Schemas\Dns;

use App\Services\Cloudflare;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Form\SelectInputValue;
use AriyaTech\DynamicUI\Models\Table\AllowedValuesSelectInput;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

class RecordTable extends ResourceTable
{
    public function __construct(private readonly string $zoneId)
    {
    }

    protected function columns(): array
    {
        $types = AllowedValuesSelectInput::static(array_map(fn ($t) => new SelectInputValue($t, $t), Cloudflare::TYPES));

        return [
            TableColumn::select('type', $types, 'Type')->badgeColors([
                'A' => BadgeColor::Blue, 'AAAA' => BadgeColor::Indigo, 'CNAME' => BadgeColor::Violet,
                'MX' => BadgeColor::Amber, 'TXT' => BadgeColor::Teal, 'NS' => BadgeColor::Gray,
            ]),
            TableColumn::text('name', 'Name')->cardTitle(),
            TableColumn::text('content', 'Content')->maxChars(60),
            TableColumn::number('priority', 'Priority'),
            TableColumn::text('proxied', 'Proxy')->badgeColors(['Proxied' => BadgeColor::Orange, 'DNS only' => BadgeColor::Gray]),
            TableColumn::text('ttl', 'TTL')->notSortable(),
            TableColumn::actions(),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.dns.records', $this->zoneId);
    }

    protected function dataKey(): ?string
    {
        return 'records';
    }

    protected function createUrl(): ?string
    {
        return "/dns/{$this->zoneId}/create";
    }

    protected function createLabel(): ?string
    {
        return 'Add record';
    }

    protected function defaultSort(): ?array
    {
        return ['type', 'asc'];
    }

    protected function perPage(): ?int
    {
        return 50;
    }

    protected function quickSearch(): bool
    {
        return true;
    }

    public static function row(string $zoneId, array $r): array
    {
        return [
            'id' => $r['id'],
            'type' => $r['type'],
            'name' => $r['name'],
            'content' => $r['content'],
            'priority' => $r['priority'] ?? null,
            'proxied' => ($r['proxied'] ?? false) ? 'Proxied' : 'DNS only',
            'ttl' => ($r['ttl'] ?? 1) === 1 ? 'Auto' : $r['ttl'] . 's',
            'actions' => [
                (new ColumnAction(link: "/dns/{$zoneId}/{$r['id']}/edit", iconName: LucideIcons::Pen))->tooltip('Edit')->toArray(),
                (new ColumnAction(link: route('admin.dns.records.destroy', [$zoneId, $r['id']]), emitName: ColumnAction::deleteButtonClickedEventName,
                    iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete')->toArray(),
            ],
        ];
    }
}
