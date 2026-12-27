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
            TableColumn::text('source', 'Source'),
            TableColumn::text('path', 'Path'),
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
        $le = ($c['source'] ?? 'letsencrypt') === 'letsencrypt';
        $dir = $c['dir'] ?? (isset($c['cert_path']) ? dirname($c['cert_path']) : null);

        return [
            'id' => $c['name'],
            'name' => $c['name'],
            'domains' => implode(', ', $c['domains'] ?? []),
            'source' => \App\Repositories\CertificateRepository::sourceLabel($c['source'] ?? null),
            'path' => $dir ? rtrim($dir, '/') . '/' : '—',
            'expires_at' => substr((string) ($c['expires_at'] ?? ''), 0, 16),
            'days_left' => $days,
            'state' => ! ($c['valid'] ?? false) || $days <= 0 ? 'Expired' : ($days <= 20 ? 'Expiring soon' : 'Valid'),
            'actions' => array_values(array_filter([
                (new ColumnAction(link: '/certificates/' . $c['name'], iconName: LucideIcons::Eye))->tooltip('View')->toArray(),
                $le ? (new ColumnAction(link: route('admin.certificates.renew', ['name' => $c['name']]), iconName: LucideIcons::RefreshCw))
                    ->method(FormMethods::Post)->tooltip('Renew if due')->toArray() : null,
                $le ? (new ColumnAction(link: route('admin.certificates.renew', ['name' => $c['name'], 'force' => 1]), iconName: LucideIcons::RotateCw,
                    tailwindClasses: TailwindClasses::TextWarning))->method(FormMethods::Post)->tooltip('Force renew now')->toArray() : null,
                (new ColumnAction(link: route('admin.certificates.destroy', ['name' => $c['name']]), emitName: ColumnAction::deleteButtonClickedEventName,
                    iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete')->toArray(),
            ])),
        ];
    }
}
