<?php

namespace App\Schemas\Sites;

use App\Models\Site;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Form\SelectInputValue;
use AriyaTech\DynamicUI\Models\Table\AllowedValuesSelectInput;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

class SiteTable extends ResourceTable
{
    protected function columns(): array
    {
        $types = AllowedValuesSelectInput::static(array_map(
            fn ($t) => new SelectInputValue($t, ucfirst($t)), Site::TYPES));

        $projects = AllowedValuesSelectInput::static(\App\Models\Project::query()->orderBy('name')->get()
            ->map(fn ($p) => new SelectInputValue((string) $p->id, $p->name))->all());

        return [
            TableColumn::text('domain', 'Domain')->hasAction()->cardTitle(),
            TableColumn::select('project_id', $projects, 'Project')->displayKey('project'),
            TableColumn::select('type', $types, 'Type')->badgeColors([
                'static' => BadgeColor::Blue, 'php' => BadgeColor::Violet, 'proxy' => BadgeColor::Amber, 'custom' => BadgeColor::Gray,
            ]),
            TableColumn::text('target', 'Serves')->notSortable()->notSearchable(),
            TableColumn::text('ssl_label', 'SSL')->notSortable()->notSearchable()->badgeColors([
                'Secure' => BadgeColor::Green, 'No SSL' => BadgeColor::Gray,
            ]),
            TableColumn::text('status', 'Status')->notSortable()->notSearchable()->badgeColors([
                'Live' => BadgeColor::Green, 'Disabled' => BadgeColor::Red,
            ]),
            TableColumn::date('created_at', 'Created'),
            TableColumn::actions(),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.sites.index');
    }

    protected function dataKey(): ?string
    {
        return 'sites';
    }

    protected function createUrl(): ?string
    {
        return '/sites/create';
    }

    protected function createLabel(): ?string
    {
        return 'Add site';
    }

    protected function defaultSort(): ?array
    {
        return ['domain', 'asc'];
    }

    protected function quickSearch(): bool
    {
        return true;
    }

    /** One row as the index endpoint sends it. */
    public static function row(Site $site): array
    {
        return [
            'id' => $site->id,
            'domain' => [ColumnAction::linkAction(link: "/sites/{$site->id}/show", label: $site->domain, iconName: null)],
            'project_id' => $site->project_id ? (string) $site->project_id : null,
            'project' => $site->project?->name,
            'type' => $site->type,
            'target' => $site->target(),
            'ssl_label' => $site->ssl ? 'Secure' : 'No SSL',
            'status' => $site->enabled ? 'Live' : 'Disabled',
            'created_at' => $site->created_at?->toDateString(),
            'actions' => [
                (new ColumnAction(link: "https://{$site->domain}", iconName: LucideIcons::ExternalLink))->tooltip('Open site')->toArray(),
                (new ColumnAction(link: "/sites/{$site->id}/edit", iconName: LucideIcons::Pen))->tooltip('Edit')->toArray(),
                ...($site->ssl || $site->isCustom() ? [] : [(new ColumnAction(link: route('admin.sites.ssl', $site), iconName: LucideIcons::Lock, tailwindClasses: TailwindClasses::TextSuccess))
                    ->method(FormMethods::Post)->tooltip('Issue SSL certificate')->toArray()]),
                (new ColumnAction(link: route('admin.sites.destroy', $site), emitName: ColumnAction::deleteButtonClickedEventName,
                    iconName: $site->isCustom() ? LucideIcons::Undo2 : LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))
                    ->tooltip($site->isCustom() ? 'Stop managing (give the config back)' : 'Delete')->toArray(),
            ],
        ];
    }
}
