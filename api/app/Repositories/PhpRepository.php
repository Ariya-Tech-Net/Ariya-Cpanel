<?php

namespace App\Repositories;

use App\Models\Site;
use App\Services\ServerHelper;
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

/** PHP versions on the server, their extensions, and each site's version. */
class PhpRepository
{
    /** What Laravel itself needs (https://laravel.com/docs/deployment#server-requirements) plus the usual extras. */
    public const LARAVEL = ['bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pcre', 'pdo', 'session', 'tokenizer', 'xml',
        'intl', 'gd', 'zip', 'pdo_mysql'];

    public function __construct(private readonly ServerHelper $helper)
    {
    }

    public function status(): array
    {
        return $this->helper->call('php', ['status'], null, 120);
    }

    /** Versions that serve sites now (FPM running). */
    public function serving(): array
    {
        return collect($this->status()['versions'] ?? [])->filter(fn ($v) => $v['fpm'] && $v['active'])->pluck('version')->all();
    }

    public static function missing(array $extensions): array
    {
        return array_values(array_diff(self::LARAVEL, $extensions));
    }

    public function page(): DynamicShow
    {
        $show = DynamicShow::make('PHP versions', 'Each site can run its own PHP version. New versions come with every extension Laravel needs.', LucideIcons::Code);
        try {
            $s = $this->status();
        } catch (\Throwable $e) {
            return $show->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Error', $e->getMessage())]));
        }
        $job = cache('panel.php.job');
        $installed = array_column($s['versions'], 'version');
        $show->actions($job ? [] : [ShowAction::link('Install a version', '/php/create', LucideIcons::Plus, null, TailwindClasses::TextSuccess)]);
        if ($job) {
            $show->section(KeyValueSection::make('Working', LucideIcons::Loader)->addMany([
                ShowField::badge('Now', $job, BadgeColor::Blue),
                ShowField::text('Takes', 'One to three minutes. Refresh this page; Telegram tells you when it is done.'),
            ]));
        }
        $sites = Site::query()->get(['id', 'domain', 'type', 'php_version', 'nginx_config'])->filter->usesPhp();

        return $show->section(TableSection::make('Installed', LucideIcons::Code, 'No PHP on this server.')->columns([
            ShowColumn::make('version', 'Version'), ShowColumn::make('state', 'Sites (PHP-FPM)'), ShowColumn::make('laravel', 'Laravel extensions'),
            ShowColumn::make('extras', 'Extras'), ShowColumn::make('sites', 'Used by'), ShowColumn::actions(),
        ])->rows(array_map(function ($v) use ($job, $sites, $s) {
            $missing = self::missing($v['extensions']);
            $extras = array_values(array_intersect($s['extra'] ?? [], $v['extensions']));
            $used = $sites->filter(fn ($site) => ($site->php_version ?: $s['cli']) === $v['version'])->pluck('domain')->all();
            $other = count($v['used_by']) - count($used);

            return ['id' => $v['version'], 'version' => 'PHP ' . $v['version'] . ($v['default'] ? ' · command-line default' : ''),
                'state' => ! $v['fpm'] ? 'command line only' : ($v['active'] ? 'running' . ($v['user'] ? " as {$v['user']}" : '') : 'stopped'),
                'laravel' => $missing ? 'missing ' . implode(', ', $missing) : 'all present',
                'extras' => $extras ? implode(', ', $extras) : '—',
                'sites' => $used || $other > 0 ? implode(', ', array_slice($used, 0, 3)) . (count($used) > 3 ? ' +' . (count($used) - 3) : '') . ($other > 0 ? ($used ? ', ' : '') . "{$other} other nginx " . ($other === 1 ? 'file' : 'files') : '') : '—',
                'actions' => $job ? [] : array_values(array_filter([
                    ColumnAction::linkAction("/php/{$v['version']}/extension", LucideIcons::Puzzle, 'Add extension'),
                    $missing ? ColumnAction::linkAction(route('admin.php.install', $v['version']), LucideIcons::Wrench, 'Add Laravel extensions', TailwindClasses::TextWarning, null, FormMethods::Post) : null,
                    $v['default'] ? null : ColumnAction::linkAction(route('admin.php.cli', $v['version']), LucideIcons::SquareTerminal, 'Make command-line default', TailwindClasses::TextPrimary, null, FormMethods::Post),
                    $v['default'] || $v['used_by'] ? null : (new ColumnAction(route('admin.php.remove', $v['version']), ColumnAction::deleteButtonClickedEventName, LucideIcons::Trash2, null, TailwindClasses::TextDanger))->tooltip('Remove PHP ' . $v['version'])->toArray(),
                ]))];
        }, $s['versions']))->sortableColumns([]))
            ->section(KeyValueSection::make('Good to know', LucideIcons::Info)->addMany([
                ShowField::text('Command line', 'artisan, composer, cron jobs, queue workers and all.sh use the command-line default (PHP ' . ($s['cli'] ?? '?') . '). A project on another version can call it by name in its scripts, e.g. php8.3 artisan migrate.')->colSpan(2),
                ShowField::text('Not installed yet', implode(', ', array_diff($s['available'] ?? [], $installed)) ?: 'Every available version is installed.')->colSpan(2),
            ]));
    }

    public function installForm(): DynamicForm
    {
        $s = $this->status();
        $left = array_values(array_diff($s['available'] ?? [], array_column($s['versions'], 'version')));

        return DynamicForm::make(route('admin.php.install.new'), '/php')->title('Install a PHP version')->actionButton('Install')->addMany([
            DynamicInput::select('version', 'Version')->staticOptions(array_map(fn ($v) => new SelectInputValue($v, "PHP {$v}"), array_reverse($left)))->required()->colSpan(2)
                ->helper('Installs PHP-FPM and the command line with: ' . implode(', ', ['mysql', 'pgsql', 'sqlite3', 'mbstring', 'xml', 'curl', 'zip', 'bcmath', 'intl', 'gd', 'opcache', 'soap', 'redis'])
                    . '. It runs as the same user, with the same upload and memory limits, as PHP ' . ($s['reference'] ?? 'today') . '. Sites keep their version until you change it.'),
        ]);
    }

    public function extensionForm(string $version): ?DynamicForm
    {
        $v = collect($this->status()['versions'])->firstWhere('version', $version);
        if (! $v) {
            return null;
        }
        $s = $this->status();
        $left = array_values(array_diff($s['extra'] ?? [], $v['extensions']));

        return DynamicForm::make(route('admin.php.extension', $version), '/php')->title("Add an extension to PHP {$version}")->actionButton('Install')->addMany([
            DynamicInput::select('extension', 'Extension')->staticOptions(array_map(fn ($e) => new SelectInputValue($e, $e), $left))->required()->colSpan(2)
                ->helper('Installed from the php' . $version . '-<name> package; PHP ' . $version . ' restarts for a moment.'),
        ]);
    }

    public function siteForm(Site $site): DynamicForm
    {
        $s = $this->status();
        $serving = collect($s['versions'])->filter(fn ($v) => $v['fpm'] && $v['active']);
        $options = [
            ...($site->isCustom() ? [] : [new SelectInputValue('', 'Server default (PHP ' . ($s['cli'] ?? '?') . ')')]),
            ...$serving->map(fn ($v) => new SelectInputValue($v['version'], 'PHP ' . $v['version'] . (self::missing($v['extensions']) ? ' — missing ' . implode(', ', self::missing($v['extensions'])) : '')))->values()->all(),
        ];

        return DynamicForm::make(route('admin.sites.php', $site), "/sites/{$site->id}/show")->title("PHP version · {$site->domain}")->actionButton('Save')->addMany([
            DynamicInput::select('version', 'PHP version')->staticOptions($options)->value($site->php_version ?? '')->optional()->colSpan(2)
                ->helper('nginx switches at once, without downtime. Your deploy scripts and cron jobs keep using the command-line PHP unless they call php' . ($site->php_version ?: 'X.Y') . ' by name.'),
        ]);
    }
}
