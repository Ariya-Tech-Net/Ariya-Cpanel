<?php

namespace App\Schemas\Sites;

use App\Models\Project;
use App\Models\Site;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Models\Form\SelectInputValue;
use AriyaTech\DynamicUI\Schemas\ResourceForm;

class SiteForm extends ResourceForm
{
    /** Which project the site belongs to (a new site: the one it was added from). */
    private function projectField(?Site $model): DynamicInput
    {
        $options = [new SelectInputValue('', '— No project —'), ...Project::query()->orderBy('name')->get()
            ->map(fn (Project $p) => new SelectInputValue((string) $p->id, $p->name))->all()];
        $value = $model ? $model->project_id : (request()->integer('project') ?: null);

        return DynamicInput::select('project_id', 'Project')->staticOptions($options)
            ->value($value ? (string) $value : '')->optional()
            ->helper('Groups the site with the project\'s other sites (e.g. pay4me → its api and nuxt sites). Manage projects under Domains → Projects.');
    }

    protected function fields(mixed $model): array
    {
        /** @var Site|null $model */
        if ($model?->isCustom()) {
            return [
                DynamicInput::text('domain', 'Domain')->value($model->domain)->disabled()
                    ->helper('Imported from sites-enabled/' . $model->imported_from . '. Its server_name lines must keep this name.'),
                $this->projectField($model),
                DynamicInput::textarea('nginx_config', 'nginx config')->value($model->nginx_config)->required()->colSpan(2)
                    ->helper('Saved only if `nginx -t` accepts it; otherwise the previous config stays. '
                        . 'Logs must stay in /var/log/nginx, includes under /etc/nginx or /etc/letsencrypt.'),
                DynamicInput::boolean('enabled', 'Site enabled')->value($model->enabled)->optional(),
                DynamicInput::boolean('monitor', 'Monitor uptime')->value($model->monitor ?? true)->optional()
                    ->helper('Checked every minute; Telegram alerts when it goes down and comes back.'),
                DynamicInput::textarea('notes', 'Notes')->value($model->notes)->optional(),
            ];
        }

        $fields = [
            DynamicInput::text('domain', 'Domain')->value($model?->domain)->required()
                ->placeholder('example.com')->disabled($model !== null)
                ->helper($model ? 'The domain cannot be changed — delete and re-create the site instead.' : 'Without http:// — e.g. shop.example.com'),
            $this->projectField($model),
            DynamicInput::tags('aliases', 'Aliases')->value($model?->aliases ?? [])->optional()
                ->helper('Other names served by this site, e.g. www.example.com'),
            DynamicInput::select('type', 'Site type')->staticOptions([
                new SelectInputValue('static', 'Static files (HTML, built front-end)'),
                new SelectInputValue('php', 'PHP (Laravel, WordPress…)'),
                new SelectInputValue('proxy', 'Reverse proxy to a local port (Node, Nuxt…)'),
            ])->value($model?->type ?? 'static')->required(),
            DynamicInput::text('proxy_port', 'Proxy port')->value($model?->proxy_port ? (string) $model->proxy_port : null)->placeholder('e.g. 3000')->optional()
                ->helper('Only for a reverse proxy: the app listens on 127.0.0.1:<port>'),
            DynamicInput::boolean('spa', 'Single-page app (send unknown paths to index.html)')->value($model?->spa ?? false)->optional(),
            DynamicInput::number('max_body_mb', 'Max upload size (MB)')->value($model?->max_body_mb ?? 64)->required(),
            DynamicInput::boolean('force_https', 'Redirect HTTP to HTTPS when SSL is on')->value($model?->force_https ?? true)->optional(),
            DynamicInput::boolean('enabled', 'Site enabled')->value($model?->enabled ?? true)->optional(),
            DynamicInput::text('web_dir', 'Web folder inside public_html')->value($model?->web_dir)->placeholder('e.g. public, dist')->optional()
                ->helper('Leave empty to serve public_html itself. Laravel: public — a built front end: dist.'),
        ];

        if ($model === null || $model->git_url || ! $model->isCustom()) {
            $fields[] = DynamicInput::text('git_url', 'Clone from Git (optional)')->optional()
                ->placeholder($model?->gitUrlMasked() ?? 'https://github.com/owner/repo.git')
                ->helper($model?->git_url
                    ? 'Saved: ' . $model->gitUrlMasked() . '. Leave empty to keep it; type a new URL to change where Pull fetches from.'
                    : 'Cloned into public_html when the site is created; Pull latest on the site page updates it. '
                    . 'Private repository: https://<user>:<token>@github.com/owner/repo.git (stored encrypted), or a git@ URL the server\'s SSH key can read.');
            $fields[] = DynamicInput::text('git_branch', 'Branch')->value($model?->git_branch)->placeholder('default branch')->optional();
        }

        if ($model === null) {
            $fields[] = DynamicInput::boolean('create_dns', 'Create the DNS A record in Cloudflare')->value(true)->optional();
            $fields[] = DynamicInput::boolean('issue_ssl', "Issue a free Let's Encrypt certificate")->value(true)->optional()
                ->helper('Needs the domain to point at this server already — the A record above does that.');
            if (config('panel.mail')) {
                $fields[] = DynamicInput::boolean('create_mail_domain', 'Also enable email for this domain')->value(false)->optional();
            }
        }

        $fields[] = DynamicInput::boolean('monitor', 'Monitor uptime')->value($model?->monitor ?? true)->optional()
            ->helper('Checked every minute; Telegram alerts when it goes down and comes back.');
        $fields[] = DynamicInput::textarea('notes', 'Notes')->value($model?->notes)->optional();

        return $fields;
    }

    protected function submitUrl(mixed $model): string
    {
        return $model ? route('admin.sites.update', $model) : route('admin.sites.store');
    }

    protected function method(mixed $model): FormMethods
    {
        return $model ? FormMethods::Put : FormMethods::Post;
    }

    protected function redirectTo(mixed $model): string|array|null
    {
        return '/sites';
    }

    protected function createTitle(): ?string
    {
        return 'Add a site';
    }

    protected function editTitle(mixed $model): ?string
    {
        return 'Edit ' . $model->domain;
    }

    protected function actionLabel(mixed $model): ?string
    {
        return $model ? 'Save' : 'Create site';
    }

    protected function deleteUrl(mixed $model): ?string
    {
        return route('admin.sites.destroy', $model);
    }
}
