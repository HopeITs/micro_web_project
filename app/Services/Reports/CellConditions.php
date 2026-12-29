<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\Field;
use App\Support\Datasets\QuerySpec;
use Carbon\CarbonImmutable;

/**
 * X17.2.5: the list behind one number of a statistics table: the conditions of the whole table plus the ones of its cell (row value,
 * column value, currency, what the measure counts), written the way a list holds conditions: at most one filter per field, and the
 * AND / OR tree ("where") for what does not fit there (the open end of a range, a year inside a chosen period on a number...).
 *
 * A cell's condition is { field, op, values } as a QuerySpec filter, or { any: [conditions] } when one of several is enough. Nothing is ever
 * dropped or widened: when the list cannot hold the conditions exactly, merge() answers null and the number is shown without a link.
 */
final class CellConditions
{
    /** The conditions of one value of a dimension (ReportQuery::dimensionSql()'s keys: '' = not recorded, "#g:n" a group, "#b:n" a range). */
    public static function forKey(Dataset $dataset, array $dim, string $key): array
    {
        $field = $dim['field'];
        if (preg_match('/\A#g:(\d+)\z/', $key, $m) === 1) {
            $groups = array_values($dim['groups'] ?? []);
            $values = array_map('strval', $groups[(int) $m[1]]['values'] ?? throw new \InvalidArgumentException('unknown group'));
            foreach (array_slice($groups, 0, (int) $m[1]) as $earlier) {
                $values = array_diff($values, array_map('strval', $earlier['values'])); // a value counts in the first group that names it
            }

            return [self::item($field, 'in', array_values($values))];
        }
        if (preg_match('/\A#b:(\d+|out)\z/', $key, $m) === 1) {
            $bands = array_values($dim['bands'] ?? []);
            $band = $m[1] === 'out' ? null : ($bands[(int) $m[1]] ?? throw new \InvalidArgumentException('unknown range'));
            $out = [];
            if ($band === null) {
                $out[] = self::item($field, 'not_empty');
            }
            if (($band['from'] ?? null) !== null) {
                $out[] = self::item($field, 'between', [(string) $band['from'], null]);
            }
            if (($band['to'] ?? null) !== null) {
                $out[] = self::item($field, 'lt', [(string) $band['to']]);
            }
            // A number counts in the first range that holds it: ranges before this one that overlap it are left out.
            foreach ($band === null ? $bands : array_slice($bands, 0, (int) $m[1]) as $earlier) {
                [$from, $to] = [$earlier['from'] ?? null, $earlier['to'] ?? null];
                if ($band !== null && (($to !== null && ($band['from'] ?? null) !== null && $to <= $band['from'])
                    || ($from !== null && ($band['to'] ?? null) !== null && $from >= $band['to']))) {
                    continue;
                }
                $out[] = ['any' => [...($from === null ? [] : [self::item($field, 'lt', [(string) $from])]),
                    ...($to === null ? [] : [self::item($field, 'between', [(string) $to, null])])]];
            }

            return $out;
        }

        $one = ReportDrill::constraint($dataset, $field, $dim['grain'] ?? null, $key);

        return [self::item($field, $one['op'], $one['values'])];
    }

    public static function item(string $field, string $op, array $values = []): array
    {
        return ['field' => $field, 'op' => $op, 'values' => $values];
    }

    /**
     * @param  array<string, array{op: string, values: list<mixed>}>  $filters  the table's filters by field (text and sensitive ones too)
     * @param  list<array>  $cell  the cell's conditions
     * @param  list<string>  $treeFields  the fields the AND / OR tree may test
     * @return array{filters: array<string, array{op: string, values: list<mixed>}>, where: ?array}|null
     */
    public static function merge(Dataset $dataset, array $filters, ?array $where, array $cell, array $treeFields): ?array
    {
        $extra = [];
        foreach ($cell as $condition) {
            if (isset($condition['any'])) {
                $extra[] = ['join' => 'or', 'items' => $condition['any']];

                continue;
            }
            $field = $dataset->field($condition['field']);
            if ($field === null || QuerySpec::filterErrors($dataset, $condition) !== []) {
                return null;
            }
            $own = $filters[$field->key] ?? null;
            $both = $own === null ? $condition : self::both($field, $own, $condition);
            if ($both !== null) {
                $filters[$field->key] = ['op' => $both['op'], 'values' => array_values($both['values'])];
            } else {
                $extra[] = ['join' => 'and', 'items' => [$condition]];
            }
        }
        if ($extra === []) {
            return ['filters' => $filters, 'where' => $where];
        }
        foreach ($extra as $group) {
            if ($group['items'] === [] || array_diff(array_column($group['items'], 'field'), $treeFields) !== []) {
                return null;
            }
        }
        $where = self::narrowed($where, $extra);

        return $where === null || Conditions::errors($dataset, $where) !== [] ? null : ['filters' => $filters, 'where' => $where];
    }

    /** One filter that holds exactly where both hold, or null when no single filter says it. */
    private static function both(Field $field, array $own, array $new): ?array
    {
        $text = fn (array $values) => array_map('strval', $values);
        $ranges = ['between', 'gt', 'lt'];
        if ($own['op'] === $new['op'] && $text($own['values']) === $text($new['values'])) {
            return $own;
        }
        if ($new['op'] === 'not_empty' && in_array($own['op'], ['in', ...$ranges], true)) { // not "contains": it may match a second column
            return $own;
        }
        if ($own['op'] === 'not_empty' && in_array($new['op'], ['in', ...$ranges], true)) {
            return $new;
        }
        if ($new['op'] === 'empty' && $own['op'] === 'not_in') {
            return $new; // "not one of" keeps the rows where nothing is recorded
        }
        if ($new['op'] === 'in' && in_array($own['op'], ['in', 'not_in'], true)) {
            $left = $own['op'] === 'in' ? array_intersect($text($new['values']), $text($own['values'])) : array_diff($text($new['values']), $text($own['values']));

            return $left === [] ? null : ['op' => 'in', 'values' => array_values($left)];
        }
        if ($field->type === 'date' && in_array($own['op'], $ranges, true) && in_array($new['op'], $ranges, true)) {
            [$a, $b] = [self::days($own), self::days($new)];
            $from = max($a[0], $b[0]);
            $to = $a[1] === '' || $b[1] === '' ? $a[1].$b[1] : min($a[1], $b[1]);

            return ['op' => 'between', 'values' => [$from, $to]];
        }

        return null;
    }

    /** @return array{0: string, 1: string} first and last day of a date filter ('' = open) */
    private static function days(array $filter): array
    {
        $values = $filter['values'];

        return match (true) {
            $filter['op'] === 'gt' => [CarbonImmutable::parse($values[0])->addDay()->toDateString(), ''],
            $filter['op'] === 'lt' => ['', CarbonImmutable::parse($values[0])->subDay()->toDateString()],
            count($values) === 1 => QuerySpec::presetRange((string) $values[0]),
            default => [(string) ($values[0] ?? ''), (string) ($values[1] ?? '')],
        };
    }

    /**
     * A tree that holds where $where and every group of $extra hold; null when two levels and their limits cannot say it.
     *
     * @param  list<array{join: string, items: list<array>}>  $extra
     */
    private static function narrowed(?array $where, array $extra): ?array
    {
        $groups = $where['groups'] ?? [];
        $any = fn (array $group) => $group['join'] === 'or' || count($group['items']) === 1;
        if (($where['join'] ?? 'and') === 'or' && count($groups) > 1) {
            $items = array_merge(...array_column($groups, 'items'));
            if (array_filter($groups, $any) === $groups && count($items) <= Conditions::MAX_ITEMS) {
                $groups = [['join' => 'or', 'items' => $items]]; // (a or b) or c = one group of "any"
            } elseif (array_filter($extra, fn ($g) => count($g['items']) > 1) === []) {
                // (a and b) or c, and x = (a and b and x) or (c and x)
                $out = [];
                foreach ($groups as $group) {
                    foreach ($group['join'] === 'or' ? array_map(fn ($item) => [$item], $group['items']) : [$group['items']] as $all) {
                        $out[] = ['join' => 'and', 'items' => [...$all, ...array_merge(...array_column($extra, 'items'))]];
                    }
                }

                return self::fits($out) ? ['join' => 'or', 'groups' => $out] : null;
            } else {
                return null;
            }
        }
        $all = [];
        $out = [];
        foreach ([...$groups, ...$extra] as $group) {
            if ($group['join'] === 'and' || count($group['items']) === 1) {
                array_push($all, ...$group['items']);
            } else {
                $out[] = $group;
            }
        }
        foreach (array_chunk($all, Conditions::MAX_ITEMS) as $items) {
            $out[] = ['join' => 'and', 'items' => $items];
        }

        return self::fits($out) ? ['join' => 'and', 'groups' => $out] : null;
    }

    private static function fits(array $groups): bool
    {
        return count($groups) <= Conditions::MAX_GROUPS && max(array_map(fn ($g) => count($g['items']), $groups)) <= Conditions::MAX_ITEMS;
    }
}
