<?php

namespace App\Schemas\Admin;

use App\Models\ActivityLog;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

class ActivityTable extends ResourceTable
{
    protected function columns(): array
    {
        return [
            TableColumn::date('created_at', 'When'),
            TableColumn::text('admin_name', 'Admin')->notSortable()->notSearchable(),
            TableColumn::text('action', 'Action')->hasAction(),
            TableColumn::text('subject', 'Subject'),
            TableColumn::text('result', 'Result')->notSortable()->notSearchable()->badgeColors(['OK' => BadgeColor::Green, 'Failed' => BadgeColor::Red]),
            TableColumn::text('duration', 'Took')->notSortable()->notSearchable(),
            TableColumn::text('details', 'Details')->maxChars(80),
            TableColumn::actions(),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.activity.index');
    }

    protected function dataKey(): ?string
    {
        return 'activity';
    }

    protected function defaultSort(): ?array
    {
        return ['created_at', 'desc'];
    }

    protected function perPage(): ?int
    {
        return 50;
    }

    protected function quickSearch(): bool
    {
        return true;
    }

    public static function row(ActivityLog $l): array
    {
        return [
            'id' => $l->id,
            'created_at' => $l->created_at?->toDateTimeString(),
            'admin_name' => $l->admin?->name ?? 'system',
            'action' => [ColumnAction::linkAction(link: "/activity/{$l->id}", label: $l->action, iconName: null)],
            'subject' => $l->subject,
            'result' => $l->success ? 'OK' : 'Failed',
            'duration' => self::took($l->duration_ms),
            'details' => $l->details,
            'actions' => [(new ColumnAction(link: "/activity/{$l->id}", iconName: LucideIcons::ScrollText))
                ->tooltip($l->output ? 'View log' : 'Details')->toArray()],
        ];
    }

    public static function took(?int $ms): string
    {
        return $ms === null ? '—' : ($ms >= 1000 ? round($ms / 1000, 1) . ' s' : $ms . ' ms');
    }
}
