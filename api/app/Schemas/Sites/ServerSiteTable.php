<?php

namespace App\Schemas\Sites;

use AriyaTech\DynamicUI\Models\Table\TableColumn;
use AriyaTech\DynamicUI\Schemas\ResourceTable;

/** Vhosts nginx serves that the panel did not create — read-only. */
class ServerSiteTable extends ResourceTable
{
    protected function columns(): array
    {
        return [
            TableColumn::text('hosts', 'Hostnames')->cardTitle(),
            TableColumn::text('target', 'Serves'),
            TableColumn::boolean('ssl', 'HTTPS'),
            TableColumn::text('certificate', 'Certificate'),
            TableColumn::text('file', 'nginx file'),
        ];
    }

    protected function dataUrl(): ?string
    {
        return route('admin.server-sites.index');
    }

    protected function dataKey(): ?string
    {
        return 'sites';
    }

    protected function defaultSort(): ?array
    {
        return ['hosts', 'asc'];
    }

    protected function perPage(): ?int
    {
        return 50;
    }

    protected function quickSearch(): bool
    {
        return true;
    }
}
