<?php

namespace App\Repositories;

use App\Models\Project;
use App\Models\Site;
use App\Services\Activity;
use App\Services\DeployScripts;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Form\DynamicForm;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Models\Form\SelectInputValue;
use AriyaTech\DynamicUI\Models\Show\DynamicShow;
use AriyaTech\DynamicUI\Models\Show\Sections\KeyValueSection;
use AriyaTech\DynamicUI\Models\Show\Sections\TableSection;
use AriyaTech\DynamicUI\Models\Show\ShowAction;
use AriyaTech\DynamicUI\Models\Show\ShowColumn;
use AriyaTech\DynamicUI\Models\Show\ShowField;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use Illuminate\Support\Facades\DB;

/**
 * Projects group a product's sites — pay4me: api.pay4me… (the Laravel API) and
 * pay4me… (the Nuxt front) — with the project's deploy scripts (all.sh in its
 * folder or its api/, nuxt/ … folders), so the whole product is managed from one page.
 */
class ProjectRepository
{
    public function __construct(
        private readonly SiteRepository $sites,
        private readonly DeployScripts $scripts,
    ) {
    }

    /** The project's all.sh scripts: in its folder, or the ones its sites map to. */
    public function scripts(Project $project): array
    {
        $found = [];
        $folder = rtrim((string) $project->folder, '/');
        if ($folder !== '') {
            foreach ($this->scripts->list() as $s) {
                if (str_starts_with($s['dir'] . '/', $folder . '/')) {
                    $found[$s['id']] = $s;
                }
            }
        }
        foreach ($project->sites as $site) {
            if ($s = $this->sites->deployScript($site)) {
                $found[$s['id']] = $s;
            }
        }
        $list = array_values($found);
        usort($list, fn ($a, $b) => strcmp($a['project'], $b['project']));

        return $list;
    }

    /** @param array{name: string, folder?: ?string, notes?: ?string, site_ids?: array} $data */
    public function save(?Project $project, array $data): Project
    {
        return DB::transaction(function () use ($project, $data) {
            $project ??= new Project;
            $isNew = ! $project->exists;
            $project->fill(['name' => $data['name'], 'folder' => $data['folder'] ?? null, 'notes' => $data['notes'] ?? null])->save();

            $ids = array_map('intval', $data['site_ids'] ?? []);
            Site::query()->where('project_id', $project->id)->whereNotIn('id', $ids)->update(['project_id' => null]);
            Site::query()->whereIn('id', $ids)->update(['project_id' => $project->id]);

            Activity::log($isNew ? 'project.create' : 'project.update', $project->name, true,
                count($ids) . ' site(s): ' . (Site::query()->whereIn('id', $ids)->orderBy('domain')->pluck('domain')->implode(', ') ?: 'none'));

            return $project;
        });
    }

    public function destroy(Project $project): int
    {
        $count = $project->sites()->count();
        $project->sites()->update(['project_id' => null]); // the sites stay, without a project
        $project->delete();
        Activity::log('project.delete', $project->name, true, "{$count} site(s) left without a project");

        return $count;
    }

    /**
     * One project per server folder that has an all.sh (pay4me for pay4me/api/all.sh
     * and pay4me/nuxt/all.sh), and each site without a project put in the project
     * whose script serves it. Existing projects and choices are kept.
     *
     * @return array{created: int, grouped: int}
     */
    public function detect(): array
    {
        $created = 0;
        $grouped = [];
        $byFolder = [];
        foreach ($this->scripts->list() as $s) {
            [$name, $folder] = $this->projectOf($s);
            if (isset($byFolder[$folder])) {
                continue;
            }
            // The folder is the key: a renamed project keeps its folder and is found again.
            $project = Project::query()->where('folder', $folder)->first()
                ?? Project::query()->where('name', $name)->whereNull('folder')->first();
            if ($project) {
                $project->folder ??= $folder;
                $project->save();
            } else {
                $project = Project::query()->create(['name' => $this->freeName($name, $folder), 'folder' => $folder]);
                $created++;
            }
            $byFolder[$folder] = $project;
        }
        foreach (Site::query()->whereNull('project_id')->orderBy('domain')->get() as $site) {
            $s = $this->sites->deployScript($site);
            if ($s && ($project = $byFolder[$this->projectOf($s)[1]] ?? null)) {
                $site->update(['project_id' => $project->id]);
                $grouped[] = "{$site->domain} → {$project->name}";
            }
        }
        Activity::log('project.detect', null, true, "{$created} project(s) created\n" . implode("\n", $grouped));

        return ['created' => $created, 'grouped' => count($grouped)];
    }

    /** The folder's name, or — when another project already has it — the name with its parent folder. */
    private function freeName(string $name, string $folder): string
    {
        $candidates = [$name, basename(dirname($folder)) . '-' . $name];
        foreach ($candidates as $candidate) {
            if (! Project::query()->where('name', $candidate)->exists()) {
                return $candidate;
            }
        }
        for ($i = 2; Project::query()->where('name', "{$name}-{$i}")->exists(); $i++);

        return "{$name}-{$i}";
    }

    /** "pay4me/api" → ["pay4me", "/var/www/sites/pay4me"]; "otlub" → ["otlub", "/var/www/sites/otlub"]. */
    /** A folder's own all.sh runs its parts itself (one-post/all.sh → api/all.sh, nuxt/all.sh): don't run those twice. */
    public static function withoutCovered(array $list): array
    {
        $tops = array_column(array_filter($list, fn ($s) => ! str_contains($s['project'], '/')), 'dir');

        return array_values(array_filter($list, fn ($s) => ! collect($tops)->contains(fn ($d) => $d !== $s['dir'] && str_starts_with($s['dir'] . '/', $d . '/'))));
    }

    private function projectOf(array $script): array
    {
        $nested = str_contains($script['project'], '/');

        return [explode('/', $script['project'])[0], $nested ? dirname($script['dir']) : $script['dir']];
    }

    public function deploy(Project $project, ?int $adminId): int
    {
        $list = self::withoutCovered($this->scripts($project));
        $ids = array_column($list, 'id');
        abort_if(! $ids, 422, "{$project->name} has no all.sh. Set the project's folder, or put an all.sh in it.");
        $this->scripts->start($ids, $adminId);
        Activity::log('project.deploy', $project->name, true, implode("\n", array_column($list, 'path')));

        return count($ids);
    }

    // ---- screens --------------------------------------------------------------------

    public function indexPage(): DynamicShow
    {
        $projects = Project::query()->with('sites')->orderBy('name')->get();
        $loose = Site::query()->whereNull('project_id')->count();
        $running = $this->scripts->state()['running'];

        $rows = $projects->map(function (Project $p) use ($running) {
            $scripts = $this->scripts($p);

            return [
                'id' => $p->id,
                'name' => [ColumnAction::linkAction(link: "/projects/{$p->id}/show", label: $p->name, iconName: null)],
                'sites' => $p->sites->pluck('domain')->implode(', ') ?: '—',
                'count' => $p->sites->count(),
                'scripts' => $scripts ? implode(', ', array_column($scripts, 'project')) : '—',
                'folder' => $p->folder ?: '—',
                'actions' => array_values(array_filter([
                    $scripts && ! $running ? (new ColumnAction(link: route('admin.projects.deploy', $p), iconName: LucideIcons::Rocket,
                        tailwindClasses: TailwindClasses::TextSuccess))->method(FormMethods::Post)->tooltip('Run the project\'s all.sh (' . count($scripts) . ')')->toArray() : null,
                    (new ColumnAction(link: "/sites/create?project={$p->id}", iconName: LucideIcons::Plus))->tooltip('Add a site to this project')->toArray(),
                    (new ColumnAction(link: "/projects/{$p->id}/edit", iconName: LucideIcons::Pen))->tooltip('Edit')->toArray(),
                    (new ColumnAction(link: route('admin.projects.destroy', $p), emitName: ColumnAction::deleteButtonClickedEventName,
                        iconName: LucideIcons::Trash2, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Delete the project (its sites stay)')->toArray(),
                ])),
            ];
        })->all();

        return DynamicShow::make('Projects',
            'A project groups a product\'s sites and deploy scripts — e.g. pay4me: its api and nuxt sites. '
            . ($loose ? "{$loose} site(s) are not in a project yet." : 'Every site is in a project.'), LucideIcons::FolderKanban)
            ->actions([
                ShowAction::link('Add project', '/projects/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess),
                ShowAction::link('Detect from server folders', route('admin.projects.detect'), LucideIcons::ScanSearch, FormMethods::Post),
            ])
            ->section(TableSection::make('Projects', LucideIcons::FolderKanban,
                'No projects yet. Click "Detect from server folders" to make one per project folder (pay4me, otlub…) and group the sites, or add one by hand.')
                ->columns([
                    ShowColumn::actions('name', 'Project'),
                    ShowColumn::make('count', 'Sites'),
                    ShowColumn::make('sites', 'Domains'),
                    ShowColumn::make('scripts', 'Deploy scripts'),
                    ShowColumn::make('folder', 'Folder'),
                    ShowColumn::actions(),
                ])
                ->rows($rows)
                ->sortableColumns([]));
    }

    public function show(Project $project): DynamicShow
    {
        $project->load('sites');
        $scripts = $this->scripts($project);
        $state = $this->scripts->state();

        $siteRows = $project->sites->map(function (Site $s) {
            $script = $this->sites->deployScript($s);

            return [
                'id' => $s->id,
                'domain' => [ColumnAction::linkAction(link: "/sites/{$s->id}/show", label: $s->domain, iconName: null)],
                'part' => $script ? (str_contains($script['project'], '/') ? basename($script['dir']) : 'all') : '—',
                'target' => ucfirst($s->type) . ' — ' . $s->target(),
                'ssl' => $s->ssl ? 'Secure' : 'No SSL',
                'status' => $s->enabled ? 'Live' : 'Disabled',
                'actions' => array_values(array_filter([
                    (new ColumnAction(link: ($s->ssl ? 'https://' : 'http://') . $s->domain, iconName: LucideIcons::ExternalLink))->tooltip('Open site')->toArray(),
                    $s->git_url && ! $s->isCustom() ? (new ColumnAction(link: route('admin.sites.git', $s), iconName: LucideIcons::GitBranch, tailwindClasses: TailwindClasses::TextSuccess))
                        ->method(FormMethods::Post)->tooltip($s->git_commit ? 'Pull latest' : 'Clone repository')->toArray() : null,
                    (new ColumnAction(link: "/sites/{$s->id}/edit", iconName: LucideIcons::Pen))->tooltip('Edit site')->toArray(),
                ])),
            ];
        })->all();

        return DynamicShow::make($project->name, 'Project — ' . $project->sites->count() . ' site(s)', LucideIcons::FolderKanban)
            ->actions(array_values(array_filter([
                ShowAction::link('Edit', "/projects/{$project->id}/edit", LucideIcons::Pen),
                ShowAction::link('Add site', "/sites/create?project={$project->id}", LucideIcons::Plus, null, TailwindClasses::TextSuccess),
                $scripts && ! $state['running'] ? ShowAction::link('Run all.sh (' . count($scripts) . ')', route('admin.projects.deploy', $project),
                    LucideIcons::Rocket, FormMethods::Post, TailwindClasses::TextSuccess) : null,
                ShowAction::link('Refresh', "/projects/{$project->id}/show", LucideIcons::RefreshCw),
            ])))
            ->section(KeyValueSection::make('Project', LucideIcons::FolderKanban)->addMany(array_filter([
                ShowField::text('Name', $project->name),
                ShowField::text('Folder', $project->folder ?: 'Not set — the deploy scripts come from its sites'),
                ShowField::badge('Sites', (string) $project->sites->count(), BadgeColor::Blue),
                ShowField::badge('Deploy scripts', $scripts ? (string) count($scripts) : 'None', $scripts ? BadgeColor::Blue : BadgeColor::Gray),
                $project->notes ? ShowField::text('Notes', $project->notes)->colSpan(2) : null,
            ])))
            ->section(TableSection::make('Sites', LucideIcons::Globe, 'No sites yet — use Add site, or pick existing ones in Edit.')
                ->columns([
                    ShowColumn::actions('domain', 'Domain'),
                    ShowColumn::make('part', 'Part'),
                    ShowColumn::make('target', 'Serves'),
                    ShowColumn::badge('ssl', 'SSL', ['Secure' => BadgeColor::Green, 'No SSL' => BadgeColor::Gray]),
                    ShowColumn::badge('status', 'Status', ['Live' => BadgeColor::Green, 'Disabled' => BadgeColor::Red]),
                    ShowColumn::actions(),
                ])
                ->rows($siteRows)
                ->sortableColumns([]))
            ->section(TableSection::make($state['running'] && in_array($state['current'], array_column($scripts, 'id'), true)
                    ? 'Deploy scripts — running now' : 'Deploy scripts', LucideIcons::Rocket,
                'No all.sh for this project. Set its folder (e.g. /var/www/sites/' . $project->name . '), or put an all.sh in it or its api/, nuxt/ … folders.')
                ->columns([
                    ShowColumn::make('project', 'Script'),
                    ShowColumn::badge('status', 'Last run', ServerRepository::SCRIPT_COLORS),
                    ShowColumn::make('last', 'When'),
                    ShowColumn::make('took', 'Took'),
                    ShowColumn::make('path', 'Path'),
                    ShowColumn::actions(),
                ])
                ->rows(app(ServerRepository::class)->scriptRows($scripts, $state))
                ->sortableColumns([]));
    }

    public function form(?Project $project = null): DynamicForm
    {
        $sites = Site::query()->with('project')->orderBy('domain')->get()->map(fn (Site $s) => new SelectInputValue((string) $s->id,
            $s->domain . ($s->project && $s->project_id !== $project?->id ? " (now in {$s->project->name})" : '')))->all();

        $form = DynamicForm::make($project ? route('admin.projects.update', $project) : route('admin.projects.store'), '/projects')
            ->method($project ? FormMethods::Put : FormMethods::Post)
            ->title($project ? 'Edit ' . $project->name : 'Add a project')
            ->actionButton($project ? 'Save' : 'Create project');
        if ($project) {
            $form->deleteAction(route('admin.projects.destroy', $project), 'Delete project (its sites stay)', '/projects');
        }

        return $form->addMany([
                DynamicInput::text('name', 'Name')->value($project?->name)->required()->placeholder('e.g. pay4me'),
                DynamicInput::text('folder', 'Folder on the server')->value($project?->folder)->optional()->placeholder('e.g. /var/www/sites/pay4me')
                    ->helper('Optional. The all.sh in this folder (or in its api/, nuxt/ … folders) become the project\'s deploy scripts.'),
                DynamicInput::multiSelect('site_ids', 'Sites')->staticOptions($sites)
                    ->value($project ? $project->sites()->pluck('id')->map(fn ($id) => (string) $id)->all() : [])->optional()->colSpan(2)
                    ->helper('E.g. api.pay4me… and pay4me… — a site picked here leaves its old project.'),
                DynamicInput::textarea('notes', 'Notes')->value($project?->notes)->optional()->colSpan(2),
            ]);
    }
}
