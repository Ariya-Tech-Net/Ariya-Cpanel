<?php

namespace App\Repositories;

use App\Services\Backups;
use App\Services\HelperException;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/** Backups: schedule, off-site copy, what is backed up, the archives, and restore. */
class BackupRepository
{
    public function __construct(private readonly Backups $backups)
    {
    }

    public function page(): DynamicShow
    {
        $b = $this->backups;
        $state = $b->state();
        $show = DynamicShow::make('Backups', 'Every project\'s databases, .env files and uploads, made each night and kept '
            . $b->keepDays() . ' days on this server' . ($b->remote() ? ', with a copy off-site' : '') . '.', LucideIcons::DatabaseBackup);
        $show->actions(array_filter([
            ! $state['running'] ? ShowAction::link('Back up now', route('admin.backups.run'), LucideIcons::DatabaseBackup, FormMethods::Post, TailwindClasses::TextSuccess) : null,
            ! cache('panel.verify.job') ? ShowAction::link('Test restore', route('admin.backups.verify'), LucideIcons::FlaskConical, FormMethods::Post) : null,
            ShowAction::link('Backup settings', '/backups/settings', LucideIcons::Settings),
        ]));

        try {
            $local = $b->local();
            $targets = $b->targets();
        } catch (HelperException $e) {
            return $show->section(KeyValueSection::make('Problem', LucideIcons::TriangleAlert)->addMany([ShowField::text('Server helper', $e->getMessage())]));
        }
        $remoteError = null;
        try {
            $remote = $b->remoteFiles();
        } catch (\Throwable $e) {
            $remote = [];
            $remoteError = $e->getMessage();
        }
        $last = $b->history(1)->first(fn ($r) => $r->trigger !== 'restore');

        $show->section(KeyValueSection::make('Status', LucideIcons::DatabaseBackup)->addMany(array_filter([
            ShowField::badge('Nightly backup', $b->enabled() ? 'Every night at ' . $b->time() : 'Off', $b->enabled() ? BadgeColor::Green : BadgeColor::Amber),
            $last ? ShowField::badge('Last run', ucfirst($last->status) . ' · ' . Carbon::parse($last->started_at)->diffForHumans() . ' · ' . Number::fileSize((int) $last->bytes, 1),
                match ($last->status) { 'ok' => BadgeColor::Green, 'partial' => BadgeColor::Amber, 'running' => BadgeColor::Blue, default => BadgeColor::Red })
                : ShowField::text('Last run', 'Not yet — press "Back up now" to make the first one.'),
            ShowField::text('Kept here', $b->keepDays() . ' days · ' . count($local['files']) . ' files · ' . Number::fileSize(array_sum(array_column($local['files'], 'bytes')), 1)
                . ($local['free'] !== null ? ' · ' . Number::fileSize($local['free'], 1) . ' free on the disk' : '')),
            $b->remote()
                ? ($remoteError ? ShowField::badge('Off-site copy', 'Cannot reach the storage: ' . mb_substr($remoteError, 0, 160), BadgeColor::Red)
                    : ShowField::badge('Off-site copy', parse_url((string) app(\App\Services\Settings::class)->get('s3_endpoint'), PHP_URL_HOST) . ' · ' . app(\App\Services\Settings::class)->get('s3_bucket')
                        . '/' . $b->prefix() . ' · ' . count($remote) . ' files, kept ' . $b->remoteKeepDays() . ' days', BadgeColor::Green))
                : ShowField::badge('Off-site copy', 'Not set up — a disk failure would take the backups with it. Add Cloudflare R2 or S3 in Backup settings.', BadgeColor::Amber),
        ])));

        if ($state['running'] || $state['log']) {
            $show->section(KeyValueSection::make($state['running'] ? 'Running now… (refresh to follow)' : 'Last run log', LucideIcons::Terminal)->addMany([
                ShowField::html('Log', '<pre class="m-0 max-h-80 overflow-auto whitespace-pre-wrap text-xs leading-relaxed">'
                    . e(implode("\n", array_slice($state['log'], -60)) ?: 'Starting…') . '</pre>')->colSpan(2),
            ]));
        }

        $show->section(TableSection::make('What is backed up', LucideIcons::ListChecks, 'No project folders with a database or uploads were found.')->columns([
            ShowColumn::make('project', 'Project'),
            ShowColumn::make('databases', 'Databases'),
            ShowColumn::make('files', 'Files'),
            ShowColumn::actions(),
        ])->rows(array_map(fn ($t) => [
            'id' => $t['name'],
            'project' => $t['name'],
            'databases' => implode(', ', $t['databases']) . (($t['missing_databases'] ?? []) ? ' ⚠ missing: ' . implode(', ', $t['missing_databases']) : '') ?: '—',
            'files' => implode(', ', $t['files']) ?: '—',
            'actions' => [ColumnAction::linkAction(route('admin.backups.run') . '?target=' . urlencode($t['name']), LucideIcons::DatabaseBackup, null,
                TailwindClasses::TextSuccess, null, FormMethods::Post)],
        ], $targets))->sortableColumns([]));

        // Archives: local and off-site merged, one row per file, newest first.
        $rows = [];
        foreach ($local['files'] as $f) {
            $rows[$f['file']] = $f + ['where' => 'here'];
        }
        foreach ($remote as $f) {
            $rows[$f['file']] = isset($rows[$f['file']]) ? ['where' => 'here + off-site'] + $rows[$f['file']] : $f + ['where' => 'off-site'];
        }
        krsort($rows);
        $tests = cache('backup.verify', []);
        $show->section(TableSection::make('Archives', LucideIcons::Archive, 'No backups yet.')->columns([
            ShowColumn::make('when', 'Made'),
            ShowColumn::make('project', 'Project'),
            ShowColumn::make('kind', 'Contents'),
            ShowColumn::make('size', 'Size'),
            ShowColumn::badge('where', 'Where', ['here' => BadgeColor::Gray, 'off-site' => BadgeColor::Blue, 'here + off-site' => BadgeColor::Green]),
            ShowColumn::actions(),
        ])->rows(array_values(array_map(fn ($f) => [
            'id' => $f['file'],
            'when' => $f['at'] ? Carbon::instance($f['at'])->format('D j M, H:i') : $f['stamp'],
            'project' => $f['target'] ?? $f['name'],
            'kind' => $f['kind'] === 'database' ? 'Database ' . $f['database'] : ($f['kind'] === 'files' ? 'Files (.env, uploads, public_html)' : 'Other'),
            'size' => Number::fileSize($f['bytes'], 1),
            'where' => $f['where'],
            'actions' => $f['kind'] !== 'other' ? array_values(array_filter([
                $f['where'] !== 'off-site' ? ColumnAction::linkAction(route('admin.backups.verify') . '?file=' . urlencode($f['file']), LucideIcons::FlaskConical,
                    ($t = $tests[$f['file']] ?? null) ? ($t['ok'] ? 'Tested OK — test again' : 'Test FAILED — test again') : 'Test restore (throwaway copy)', $t ? ($t['ok'] ? TailwindClasses::TextSuccess : TailwindClasses::TextDanger) : null, null, FormMethods::Post) : null,
                (new ColumnAction('/backups/restore?file=' . urlencode($f['file']), iconName: LucideIcons::ArchiveRestore,
                tailwindClasses: TailwindClasses::TextWarning))->tooltip('Restore…')->toArray()])) : [],
        ], array_slice($rows, 0, 300, true))))->sortableColumns([]));

        $tested = collect($tests)->sortByDesc('at')->take(12);
        if ($tested->isNotEmpty() || cache('panel.verify.job')) {
            $show->section(TableSection::make('Restore tests' . (cache('panel.verify.job') ? ' — running now (refresh to follow)' : ''), LucideIcons::FlaskConical)->columns([
                ShowColumn::make('file', 'Archive'), ShowColumn::badge('result', 'Result', ['OK' => BadgeColor::Green, 'Failed' => BadgeColor::Red]), ShowColumn::make('note', 'What was checked'), ShowColumn::make('when', 'Tested'),
            ])->rows($tested->map(fn ($t, $file) => ['id' => $file, 'file' => $file, 'result' => $t['ok'] ? 'OK' : 'Failed', 'note' => $t['note'],
                'when' => Carbon::parse($t['at'])->diffForHumans()])->values()->all())->sortableColumns([]));
        }

        $history = $b->history(15);
        if ($history->isNotEmpty()) {
            $show->section(TableSection::make('Recent runs', LucideIcons::History)->columns([
                ShowColumn::make('when', 'Started'),
                ShowColumn::make('trigger', 'Why'),
                ShowColumn::badge('status', 'Result', ['Ok' => BadgeColor::Green, 'Partial' => BadgeColor::Amber, 'Running' => BadgeColor::Blue, 'Failed' => BadgeColor::Red]),
                ShowColumn::make('size', 'Size'),
                ShowColumn::make('notes', 'Notes'),
            ])->rows($history->map(fn ($r) => [
                'id' => $r->id,
                'when' => Carbon::parse($r->started_at)->format('D j M, H:i'),
                'trigger' => match ($r->trigger) { 'nightly' => 'Nightly', 'manual' => 'Back up now', 'telegram' => 'Telegram', 'before-restore' => 'Safety copy before a restore', 'restore' => 'Restore', default => $r->trigger }
                    . ($r->target ? ' — ' . $r->target : ''),
                'status' => ucfirst($r->status),
                'size' => $r->trigger === 'restore' ? '—' : Number::fileSize((int) $r->bytes, 1),
                'notes' => mb_substr(implode(' · ', json_decode((string) $r->errors, true) ?: []), 0, 300) ?: ($r->uploaded ? "{$r->uploaded} copied off-site" : ''),
            ])->all())->sortableColumns([]));
        }

        return $show;
    }

    public function restorePage(string $file): ?DynamicShow
    {
        $f = $this->backups->describe($file, 0, true);
        if ($f['kind'] === 'other' || ! $f['target'] || ! preg_match('#^\d{4}-\d{2}-\d{2}_\d{4}/[A-Za-z0-9][A-Za-z0-9._-]+$#', $file)) {
            return null;
        }
        $what = $f['kind'] === 'database'
            ? 'Replaces the tables of database <b>' . e($f['database']) . '</b> with their state on ' . e($f['at']?->format('D j M Y, H:i') ?? $f['stamp'])
                . '. Rows added since then are lost. Tables the backup does not have are left alone.'
            : 'Writes the backed-up files back into the project folder <b>' . e($f['target']) . '</b> (.env files, uploads, public_html), '
                . 'over the files there now. Files added since then are kept.';

        return DynamicShow::make('Restore ' . $f['name'], null, LucideIcons::ArchiveRestore)
            ->actions([
                ShowAction::link('Restore now', route('admin.backups.restore') . '?file=' . urlencode($file), LucideIcons::ArchiveRestore, FormMethods::Post, TailwindClasses::TextDanger),
                ShowAction::link('Cancel', '/backups', LucideIcons::X),
            ])
            ->section(KeyValueSection::make('What happens', LucideIcons::TriangleAlert)->addMany([
                ShowField::text('Archive', $file),
                ShowField::html('Effect', $what)->colSpan(2),
                ShowField::html('Safety copy', 'First, a fresh backup of <b>' . e($f['target']) . '</b> is made, so you can undo this restore from the Archives list.')->colSpan(2),
                ShowField::text('Telegram', 'Linked admins get a message when it finishes.'),
            ]));
    }

    public function settingsForm(): DynamicForm
    {
        $s = app(\App\Services\Settings::class);
        $b = $this->backups;

        return DynamicForm::make(route('admin.backups.settings'), '/backups')
            ->method(FormMethods::Put)
            ->title('Backup settings')
            ->actionButton('Save')
            ->addMany([
                DynamicInput::boolean('backup_enabled', 'Back up every night')->value($b->enabled())->optional(),
                DynamicInput::text('backup_time', 'At (server time, HH:MM)')->value($b->time())->required()
                    ->helper('Pick a quiet hour. Server time is ' . now()->format('H:i T') . '.'),
                DynamicInput::number('backup_keep_days', 'Keep on this server (days)')->value($b->keepDays())->required(),
                DynamicInput::text('s3_endpoint', 'Off-site storage endpoint')->value($s->get('s3_endpoint'))->optional()
                    ->helper('Cloudflare R2: https://<account id>.r2.cloudflarestorage.com · AWS: https://s3.<region>.amazonaws.com · Backblaze B2: https://s3.<region>.backblazeb2.com'),
                DynamicInput::text('s3_bucket', 'Bucket')->value($s->get('s3_bucket'))->optional(),
                DynamicInput::text('s3_region', 'Region')->value($s->get('s3_region') ?: 'auto')->optional()->helper('"auto" for R2; the bucket\'s region for AWS and B2.'),
                DynamicInput::text('s3_prefix', 'Folder in the bucket')->value($s->get('s3_prefix'))->optional()->helper('Default: ' . $b->prefix() . ' — lets several servers share one bucket.'),
                DynamicInput::password('s3_key', 'Access key ID')->optional()->helper($s->get('s3_key') ? 'Saved (encrypted). Leave empty to keep it.' : 'R2: My Profile → R2 → Manage API tokens → Object Read & Write, limited to the bucket.'),
                DynamicInput::password('s3_secret', 'Secret access key')->optional()->helper($s->get('s3_secret') ? 'Saved (encrypted). Leave empty to keep it.' : null),
                DynamicInput::number('s3_keep_days', 'Keep off-site (days)')->value($b->remoteKeepDays())->required(),
                DynamicInput::boolean('s3_remove', 'Stop copying off-site (forget the storage keys)')->value(false)->optional(),
            ]);
    }
}
