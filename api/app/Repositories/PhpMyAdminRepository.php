<?php

namespace App\Repositories;

use App\Services\HelperException;
use App\Services\PhpMyAdmin;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Show\DynamicShow;
use AriyaTech\DynamicUI\Models\Show\Sections\KeyValueSection;
use AriyaTech\DynamicUI\Models\Show\Sections\TableSection;
use AriyaTech\DynamicUI\Models\Show\ShowAction;
use AriyaTech\DynamicUI\Models\Show\ShowColumn;
use AriyaTech\DynamicUI\Models\Show\ShowField;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;

/** Domains → phpMyAdmin: install it once, then pma.<domain> for any domain. */
class PhpMyAdminRepository
{
    public function __construct(private readonly PhpMyAdmin $pma)
    {
    }

    public function page(): DynamicShow
    {
        $show = DynamicShow::make('phpMyAdmin', 'Manage MySQL databases in the browser on pma.<domain>, with HTTPS and a password gate in front of the MySQL sign-in.', LucideIcons::Database);
        try {
            $s = $this->pma->status();
        } catch (HelperException $e) {
            return $show->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Server helper', $e->getMessage())]));
        }
        $state = $this->pma->state();
        $rows = $this->pma->domains();
        $missing = collect($rows)->whereNull('state')->pluck('domain')->values()->all();

        $password = $this->pma->password();
        $show->actions(array_filter([
            ! $s['installed'] && ! ($state['running'] ?? false) ? ShowAction::link('Install phpMyAdmin', route('admin.pma.install'), LucideIcons::Download, FormMethods::Post, TailwindClasses::TextSuccess) : null,
            $s['installed'] && $missing && ! ($state['running'] ?? false) ? ShowAction::link('Add pma.<domain> for all (' . count($missing) . ')', route('admin.pma.sites') . '?all=1', LucideIcons::Plus, FormMethods::Post, TailwindClasses::TextSuccess) : null,
            $s['installed'] ? ShowAction::link('New gate password', route('admin.pma.gate'), LucideIcons::KeyRound, FormMethods::Post) : null,
            $password ? ShowAction::link('I saved it', route('admin.pma.dismiss'), LucideIcons::Check, FormMethods::Post) : null,
        ]));

        $fields = [
            ShowField::badge('phpMyAdmin', $s['installed'] ? 'Installed' . ($s['version'] ? ' · ' . $s['version'] : '') : 'Not installed', $s['installed'] ? BadgeColor::Green : BadgeColor::Amber),
            ShowField::text('Folder', $s['root'] ? $s['root'] . ($s['own'] ? ' (installed by the panel)' : ' (installed by hand, reused)') : 'Install downloads the official release and checks its SHA-256.'),
            ShowField::text('Password gate', $s['gate'] ? 'User "pma" — the browser asks for it before phpMyAdmin opens. Then sign in with a MySQL user.' : 'Made with the first install.'),
            ShowField::text('Signing in', 'Use a database\'s own MySQL user (from the project\'s .env). Signing in as MySQL root is turned off in a panel install.'),
        ];
        if ($password) {
            $fields[] = ShowField::html('Gate password (shown until you dismiss it)', '<code class="text-base">pma</code> / <code class="text-base">' . e($password) . '</code>'
                . '<div class="mt-1 text-xs text-gray-500">Save it in your password manager, then press "I saved it". "New gate password" makes another one.</div>')->colSpan(2);
        }
        $show->section(KeyValueSection::make('Status', LucideIcons::Database)->addMany($fields));

        if (($state['running'] ?? false) || ($state['lines'] ?? [])) {
            $show->section(KeyValueSection::make(($state['running'] ?? false) ? 'Working… (refresh to follow)' : 'Last run', LucideIcons::Terminal)->addMany([
                ShowField::html('Log', '<pre class="m-0 max-h-80 overflow-auto whitespace-pre-wrap text-xs leading-relaxed">' . e(implode("\n", $state['lines'] ?? []) ?: 'Starting…') . '</pre>')->colSpan(2),
            ]));
        }

        return $show->section(TableSection::make('Domains', LucideIcons::Globe, 'No domains yet.')->columns([
            ShowColumn::make('domain', 'Domain'),
            ShowColumn::make('host', 'phpMyAdmin address'),
            ShowColumn::badge('status', 'Status', ['Ready' => BadgeColor::Green, 'Hand-made site' => BadgeColor::Blue, 'Not added' => BadgeColor::Gray]),
            ShowColumn::actions(),
        ])->rows(array_map(fn ($r) => [
            'id' => $r['domain'],
            'domain' => $r['domain'],
            'host' => $r['host'],
            'status' => match ($r['state']) { 'panel' => 'Ready', 'hand-made' => 'Hand-made site', default => 'Not added' },
            'actions' => array_values(array_filter([
                $r['state'] ? ColumnAction::linkAction('https://' . $r['host'], LucideIcons::ExternalLink, null, TailwindClasses::TextPrimary) : null,
                ! $r['state'] && $s['installed'] && ! ($state['running'] ?? false)
                    ? ColumnAction::linkAction(route('admin.pma.sites') . '?domain=' . urlencode($r['domain']), LucideIcons::Plus, null, TailwindClasses::TextSuccess, null, FormMethods::Post) : null,
                $r['site'] ? ColumnAction::linkAction('/sites/' . $r['site'] . '/show', LucideIcons::Eye) : null,
            ])),
        ], $rows))->sortableColumns([]));
    }
}
