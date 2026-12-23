<?php

namespace App\Schemas\Mail;

use App\Models\Mail\Forwarder;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

class ForwarderTable extends ResourceTable
{
    protected function columns(): array
    {
        return [
            TableColumn::text('source', 'Address')->cardTitle(),
            TableColumn::text('destination', 'Forwards to'),
            TableColumn::actions(),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.mail.forwarders.index');
    }

    protected function dataKey(): ?string
    {
        return 'forwarders';
    }

    protected function createUrl(): ?string
    {
        return '/mail/forwarders/create';
    }

    protected function createLabel(): ?string
    {
        return 'Add forwarder';
    }

    protected function defaultSort(): ?array
    {
        return ['source', 'asc'];
    }

    protected function quickSearch(): bool
    {
        return true;
    }

    public static function actions(Forwarder $f): array
    {
        return [
            (new ColumnAction(link: "/mail/forwarders/{$f->id}/edit", iconName: LucideIcons::Pen))->tooltip('Edit')->toArray(),
            (new ColumnAction(link: route('admin.mail.forwarders.destroy', $f->id), emitName: ColumnAction::deleteButtonClickedEventName,
                iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete')->toArray(),
        ];
    }

    public static function row(Forwarder $f): array
    {
        return ['id' => $f->id, 'source' => $f->source, 'destination' => $f->destination, 'actions' => self::actions($f)];
    }
}
