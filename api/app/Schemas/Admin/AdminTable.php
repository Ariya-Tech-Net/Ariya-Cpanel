<?php

namespace App\Schemas\Admin;

use App\Models\Admin;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

class AdminTable extends ResourceTable
{
    protected function columns(): array
    {
        return [
            TableColumn::text('name', 'Name')->cardTitle(),
            TableColumn::text('email', 'Email'),
            TableColumn::date('last_login_at', 'Last sign-in'),
            TableColumn::actions(),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.admins.index');
    }

    protected function dataKey(): ?string
    {
        return 'admins';
    }

    protected function createUrl(): ?string
    {
        return '/admins/create';
    }

    protected function createLabel(): ?string
    {
        return 'Add admin';
    }

    public static function row(Admin $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'email' => $a->email,
            'last_login_at' => $a->last_login_at?->toDateTimeString(),
            'actions' => [
                (new ColumnAction(link: "/admins/{$a->id}/edit", iconName: LucideIcons::Pen))->tooltip('Edit')->toArray(),
                (new ColumnAction(link: route('admin.admins.destroy', $a), emitName: ColumnAction::deleteButtonClickedEventName,
                    iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete')->toArray(),
            ],
        ];
    }
}
