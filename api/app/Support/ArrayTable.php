<?php

namespace App\Support;

use AriyaTech\DynamicUI\Models\Table\DynamicTable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * The §4 filter request applied to rows that are not in a database — certificates
 * from certbot, DNS records from Cloudflare, the mail queue. Same parameters as
 * TableFilter (filters, search, sort_column, sort_direction, per_page,
 * current_page), same paginated envelope, so the frontend cannot tell the
 * difference.
 */
class ArrayTable
{
    public static function paginate(iterable $rows, DynamicTable $table, Request $request): LengthAwarePaginator
    {
        $rows = Collection::make($rows);
        $columns = collect($table->toArray()['columns'] ?? [])->pluck('search_key')->filter()->all();

        $filters = $request->input('filters', []);
        if (is_string($filters)) {
            $filters = json_decode($filters, true) ?: [];
        }

        foreach ((array) $filters as $filter) {
            $filter = (array) $filter;
            $column = $filter['column'] ?? null;
            $value = $filter['value'] ?? null;
            if (! $column || ! in_array($column, $columns, true) || $value === null || $value === '') {
                continue;
            }
            $method = $filter['method'] ?? 'contains';
            $needle = mb_strtolower((string) $value);
            $rows = $rows->filter(function ($row) use ($column, $method, $needle) {
                $hay = mb_strtolower(self::text(data_get($row, $column)));

                return match ($method) {
                    'equals' => $hay === $needle,
                    'starts_with' => str_starts_with($hay, $needle),
                    'ends_with' => str_ends_with($hay, $needle),
                    'higher_or_equal_than' => (float) $hay >= (float) $needle,
                    'lower_or_equal_than' => (float) $hay <= (float) $needle,
                    default => str_contains($hay, $needle),
                };
            });
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(fn ($row) => collect($columns)
                ->contains(fn ($c) => str_contains(mb_strtolower(self::text(data_get($row, $c))), $needle)));
        }

        $sort = $request->input('sort_column');
        if ($sort && in_array($sort, $columns, true)) {
            $rows = $rows->sortBy(fn ($row) => self::text(data_get($row, $sort)), SORT_NATURAL | SORT_FLAG_CASE,
                strtolower((string) $request->input('sort_direction')) === 'desc');
        }

        $perPage = (int) $request->input('per_page', 20);
        $perPage = $perPage < 1 ? max(1, $rows->count()) : min($perPage, 1000);
        $page = max(1, (int) $request->input('current_page', 1));

        return new LengthAwarePaginator(
            $rows->values()->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['pageName' => 'current_page'],
        );
    }

    private static function text(mixed $value): string
    {
        if (is_array($value)) {
            // An action cell: its label is the visible text.
            return (string) ($value[0]['label'] ?? implode(' ', array_filter($value, 'is_scalar')));
        }

        return is_bool($value) ? ($value ? '1' : '0') : (string) $value;
    }
}
