<?php

namespace App\Repositories;

use App\Models\DeployHook;
use App\Services\DeployHooks;
use App\Services\DeployScripts;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Form\DynamicForm;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Models\Show\DynamicShow;
use AriyaTech\DynamicUI\Models\Show\Sections\KeyValueSection;
use AriyaTech\DynamicUI\Models\Show\Sections\TableSection;
use AriyaTech\DynamicUI\Models\Show\ShowAction;
use AriyaTech\DynamicUI\Models\Show\ShowColumn;
use AriyaTech\DynamicUI\Models\Show\ShowField;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;

class DeployHookRepository
{
    public function __construct(private readonly DeployScripts $scripts)
    {
    }

    private static function badge(?string $s): BadgeColor
    {
        return ['started' => BadgeColor::Green, 'ok' => BadgeColor::Green, 'queued' => BadgeColor::Amber, 'ignored' => BadgeColor::Gray, 'refused' => BadgeColor::Red][$s] ?? BadgeColor::Gray;
    }

    public function page(): DynamicShow
    {
        $hooks = DeployHook::query()->get()->keyBy('script_id');
        $show = DynamicShow::make('Push to deploy', 'Run a project\'s all.sh when you push to GitHub, or promote it to another panel (UAT → production).', LucideIcons::Webhook);
        try {
            $scripts = $this->scripts->list();
        } catch (\Throwable $e) {
            return $show->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Error', $e->getMessage())]));
        }

        return $show->section(TableSection::make('Projects', LucideIcons::Rocket, 'No all.sh deploy scripts found.')->columns([
            ShowColumn::make('project', 'Project'), ShowColumn::make('branch', 'Branch'),
            ShowColumn::badge('hook', 'Hook', ['On' => BadgeColor::Green, 'Paused' => BadgeColor::Gray, 'Off' => BadgeColor::Gray]),
            ShowColumn::make('last', 'Last event'), ShowColumn::make('promote', 'Promotes to'), ShowColumn::actions(),
        ])->rows(array_map(function ($s) use ($hooks) {
            $h = $hooks[$s['id']] ?? null;

            return ['id' => $s['id'], 'project' => $s['project'], 'branch' => $h?->branch ?? '—', 'hook' => ! $h ? 'Off' : ($h->enabled ? 'On' : 'Paused'),
                'last' => $h?->last_at ? $h->last_at->diffForHumans() . ' · ' . $h->last_event . ' · ' . $h->last_status : '—',
                'promote' => $h?->promote_url ? parse_url($h->promote_url, PHP_URL_HOST) : '—',
                'actions' => $h ? array_values(array_filter([
                    ColumnAction::linkAction("/deploy-hooks/{$h->id}", LucideIcons::Eye),
                    $h->promote_url ? ColumnAction::linkAction(route('admin.hooks.promote', $h), LucideIcons::ArrowUpFromLine, null, TailwindClasses::TextSuccess, null, FormMethods::Post) : null,
                ])) : [ColumnAction::linkAction(route('admin.hooks.store') . '?script=' . $s['id'], LucideIcons::Plus, null, TailwindClasses::TextSuccess, null, FormMethods::Post)],
            ];
        }, $scripts))->sortableColumns([]));
    }

    /**
     * The repository's webhook settings page, from the repo as repos() gives it
     * ("host/group/project"; a host-less "group/project" is taken as gitlab.com).
     * GitHub: /settings/hooks; GitLab (also self-hosted): /-/hooks.
     */
    public static function webhooksUrl(string $repo): ?string
    {
        $parts = explode('/', trim($repo, '/'));
        if (count($parts) < 2 || ! preg_match('#^[A-Za-z0-9._~/-]+$#', $repo)) {
            return null;
        }
        $host = str_contains($parts[0], '.') ? strtolower(array_shift($parts)) : 'gitlab.com';
        if (count($parts) < 2) {
            return null;
        }
        $path = implode('/', $parts);

        return $host === 'github.com' ? "https://github.com/{$path}/settings/hooks" : "https://{$host}/{$path}/-/hooks";
    }

    public function show(DeployHook $h): DynamicShow
    {
        $repos = app(DeployHooks::class)->repos($h);
        $names = implode(', ', array_map(fn ($r) => $r['repo'], $repos));

        return DynamicShow::make($h->project, 'Push to deploy · ' . implode(' or ', DeployHooks::branches($h)), LucideIcons::Webhook)
            ->actions(array_values(array_filter([
                ShowAction::link('Edit', "/deploy-hooks/{$h->id}/edit", LucideIcons::Pen),
                ShowAction::link('Deploy now', route('admin.hooks.run', $h), LucideIcons::Rocket, FormMethods::Post, TailwindClasses::TextSuccess),
                $h->promote_url ? ShowAction::link('Promote to ' . parse_url($h->promote_url, PHP_URL_HOST), route('admin.hooks.promote', $h), LucideIcons::ArrowUpFromLine, FormMethods::Post, TailwindClasses::TextSuccess) : null,
                ...array_map(fn ($r) => ($url = self::webhooksUrl($r['repo']))
                    ? ShowAction::link((str_contains($url, '://github.com/') ? 'GitHub' : 'GitLab') . ' webhooks' . (count($repos) > 1 ? ' · ' . ($r['folder'] === '.' ? $h->project : $r['folder']) : ''),
                        $url, str_contains($url, '://github.com/') ? LucideIcons::Github : LucideIcons::Gitlab)
                    : null, $repos),
                ShowAction::link('New secret', route('admin.hooks.secret', $h), LucideIcons::KeyRound, FormMethods::Post, TailwindClasses::TextWarning),
                ShowAction::link('Remove hook', route('admin.hooks.destroy', $h), LucideIcons::Trash2, FormMethods::Delete, TailwindClasses::TextDanger),
                ShowAction::link('All projects', '/deploy-hooks', LucideIcons::ArrowLeft),
            ])))
            ->section(KeyValueSection::make('Webhook', LucideIcons::Webhook)->addMany([
                ShowField::text('URL', $h->url())->colSpan(2),
                ShowField::text('Secret', $h->secret)->colSpan(2),
                ShowField::text('GitLab', 'The project → Settings → Webhooks → Add new webhook. URL: the URL above. Secret token: the Secret above. Trigger: Push events (optionally "Wildcard pattern" ' . implode(', ', DeployHooks::branches($h)) . '). Keep SSL verification on, then Add webhook. ' . (count($repos) > 1 ? "Do it in each repository this all.sh deploys ({$names}), with the same URL and secret." : ($repos ? "Repository: {$names}." : '')) . ' Careful: GitLab\'s Test → Push events button sends a real push, so it deploys.')->colSpan(2),
                ShowField::text('GitHub', 'The repository → Settings → Webhooks → Add webhook. Payload URL and Secret from above, Content type application/json, "Just the push event". GitHub sends a ping: the last event turns to "ping · ok".')->colSpan(2),
            ]))
            ->section(KeyValueSection::make('Last event', LucideIcons::Activity)->addMany([
                ShowField::text('When', $h->last_at ? $h->last_at->format('D j M H:i:s') . ' (' . $h->last_at->diffForHumans() . ')' : 'Nothing received yet'),
                ShowField::badge('Result', ($h->last_event ?? '—') . ' · ' . ($h->last_status ?? '—') . ($h->pending ? ' (waiting for another build)' : ''), self::badge($h->last_status)),
                ShowField::text('Details', $h->last_message ?? '—'),
                ShowField::text('Commit', $h->last_commit ? substr($h->last_commit, 0, 12) : '—'),
                ShowField::text('Deploy log', 'Deploy scripts → ' . $h->project),
            ]))
            ->section(KeyValueSection::make('Code on this server', LucideIcons::GitBranch)->addMany($repos
                ? array_map(fn ($r) => ShowField::text($r['folder'] === '.' ? $h->project : $r['folder'], $r['repo'] . ' · ' . ($r['branch'] ?: '?') . ' · ' . ($r['commit'] ? substr($r['commit'], 0, 12) : 'no commit')), $repos)
                : [ShowField::text('Git', 'No git checkout in this folder or its sub-folders.')]))
            ->section(KeyValueSection::make('Promotion', LucideIcons::ArrowUpFromLine)->addMany([
                ShowField::text('Target', $h->promote_url ?: 'None. To promote UAT → production: on the production panel, turn on this project\'s hook and copy its Payload URL and Secret; then here, Edit → Promote to.'),
                ShowField::text('What it does', 'Promote sends the other panel a signed request; it runs its own all.sh for this project (which pulls its branch). Nothing is copied from this server.'),
            ]));
    }

    public function form(DeployHook $h): DynamicForm
    {
        return DynamicForm::make(route('admin.hooks.update', $h), "/deploy-hooks/{$h->id}")->method(FormMethods::Put)->title('Edit ' . $h->project)->actionButton('Save')->addMany([
            DynamicInput::text('branch', 'Branches')->value($h->branch)->required()->helper('Only pushes to these branches deploy. Several: main,master'),
            DynamicInput::boolean('enabled', 'Deploy on push')->value($h->enabled)->optional(),
            DynamicInput::text('promote_url', 'Promote to: hook URL on the other panel')->value($h->promote_url)->optional()->colSpan(2)
                ->helper('e.g. https://api-cpanel.example.com/api/hooks/deploy/… (the Payload URL on that panel\'s hook page)'),
            DynamicInput::password('promote_secret', 'Promote to: that hook\'s secret')->optional()->colSpan(2)->helper($h->promote_secret ? 'Saved. Leave empty to keep it.' : 'The Secret shown on that panel\'s hook page.'),
        ]);
    }
}
