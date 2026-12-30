<?php

declare(strict_types=1);

namespace App\Support\TableTools;

use App\Support\Datasets\QuerySpec;
use Illuminate\Database\Query\Builder;

/**
 * X17.7: the ticked rows of a list that keeps its own query, as one more filter of its Excel file: `picked` => ['ids' => row ids, 'all' => bool].
 * With `all` the whole filtered list is meant and `ids` are the rows taken out of it. It only ever narrows: the query keeps its own cities,
 * rights and filters, so an id from elsewhere finds nothing. A pick that cannot be read gives no rows, never the whole list.
 */
final class PickedRows
{
    public const KEY = 'picked';

    /** @return array{ids: list<string>, all: bool}|null null when nothing is ticked */
    public static function of(array $filters): ?array
    {
        $picked = $filters[self::KEY] ?? null;
        if ($picked === null) {
            return null;
        }
        $ids = is_array($picked) && is_array($picked['ids'] ?? null) ? array_values(array_unique(array_map(fn ($id) => is_scalar($id) ? (string) $id : '', $picked['ids']))) : null;
        $broken = $ids === null || count($ids) > QuerySpec::MAX_VALUES || array_filter($ids, fn (string $id) => preg_match('/\A[0-9][0-9-]{0,60}\z/', $id) !== 1) !== [];

        return $broken ? ['ids' => [], 'all' => false] : ['ids' => $ids, 'all' => ($picked['all'] ?? false) === true];
    }

    public static function narrow(Builder $query, string $column, array $filters): Builder
    {
        $picked = self::of($filters);
        if ($picked === null) {
            return $query;
        }
        $ids = array_map('intval', $picked['ids']);

        return $picked['all'] ? $query->whereNotIn($column, $ids) : $query->whereIn($column, $ids);
    }

    /** For rows that are not one record of a table: is this one meant? */
    public static function has(array $filters, int|string $id): bool
    {
        $picked = self::of($filters);

        return $picked === null || in_array((string) $id, $picked['ids'], true) !== $picked['all'];
    }
}
