<?php

declare(strict_types=1);

namespace App\Support\Datasets;

use Illuminate\Database\Eloquent\Builder;

/**
 * X5.7: data conditions with AND / OR and "has / has not", as plain data inside a ReportSpec (`where` of the data or of one measure):
 *
 *   {"join": "and", "groups": [
 *       {"join": "or", "items": [{"field": "state", "op": "in", "values": [3, 5]}, {"field": "request_date", "op": "between", "values": ["2024-01-01", null]}]},
 *       {"join": "and", "items": [{"relation": "loan", "op": "has_not"}]}
 *   ]}
 *
 * Two levels only: the items of a group are joined by the group's join, the groups by the top join. A field item is a QuerySpec filter
 * (equals / is one of = "in", not = "not_in", a range = "between", "gt", "lt", empty, not empty) on a filterable field that is never
 * sensitive or a national / mobile number; a relation item is one of the dataset's relations() (EXISTS / NOT EXISTS on SQL the dataset
 * wrote itself), and may ask for the related record's own value and whose record it is: {"relation": "loss", "op": "has", "values": [3], "who":
 * "family"} (values: option ids, or [from, to] for a number; who: 'applicant' when left out). errors() is as strict as QuerySpec::validate(); apply() only adds a nested WHERE to a query that already started from
 * the dataset's city-scoped base, through the query builder and bound values.
 */
final class Conditions
{
    public const JOINS = ['and', 'or'];

    /** The operators the condition builder offers ("contains" on free text is not one of them). */
    public const OPS = ['in', 'not_in', 'between', 'gt', 'lt', 'empty', 'not_empty'];

    public const RELATION_OPS = ['has', 'has_not'];

    /** Whose records a relation of a project reads: its applicant and partners, or a member of their families. */
    public const WHO = ['applicant', 'family'];

    public const MAX_GROUPS = 10;

    public const MAX_ITEMS = 10;

    /** @return list<string> every problem of a condition tree for the dataset (prefixed with $at); empty when it is valid */
    public static function errors(Dataset $dataset, mixed $tree, string $at = 'where'): array
    {
        if (! is_array($tree) || array_diff(array_map('strval', array_keys($tree)), ['join', 'groups']) !== []) {
            return ["{$at}: join and groups are needed"];
        }
        if (! in_array($tree['join'] ?? null, self::JOINS, true)) {
            return ["{$at}.join: \"and\" or \"or\""];
        }
        $groups = $tree['groups'] ?? null;
        if (! is_array($groups) || ! array_is_list($groups) || $groups === [] || count($groups) > self::MAX_GROUPS) {
            return ["{$at}.groups: 1 to ".self::MAX_GROUPS.' groups are needed'];
        }
        $errors = [];
        $relations = $dataset->relations();
        foreach ($groups as $g => $group) {
            if (! is_array($group) || array_diff(array_map('strval', array_keys($group)), ['join', 'items']) !== []
                || ! in_array($group['join'] ?? null, self::JOINS, true)) {
                $errors[] = "{$at}.groups.{$g}: a join (\"and\" or \"or\") and items are needed";

                continue;
            }
            $items = $group['items'] ?? null;
            if (! is_array($items) || ! array_is_list($items) || $items === [] || count($items) > self::MAX_ITEMS) {
                $errors[] = "{$at}.groups.{$g}.items: 1 to ".self::MAX_ITEMS.' conditions are needed';

                continue;
            }
            foreach ($items as $i => $item) {
                $path = "{$at}.groups.{$g}.items.{$i}";
                if (! is_array($item)) {
                    $errors[] = "{$path}: an object is needed";

                    continue;
                }
                if (array_key_exists('relation', $item)) {
                    if (array_diff(array_map('strval', array_keys($item)), ['relation', 'op', 'values', 'who']) !== []) {
                        $errors[] = "{$path}: a relation takes only relation, op, values and who";
                    } elseif (! is_string($item['relation']) || ! isset($relations[$item['relation']])) {
                        $errors[] = "{$path}: unknown relation [".(is_scalar($item['relation']) ? $item['relation'] : '?').']';
                    } elseif (! in_array($item['op'] ?? null, self::RELATION_OPS, true)) {
                        $errors[] = "{$path}: a relation is \"has\" or \"has_not\"";
                    } else {
                        foreach (self::relationErrors($relations[$item['relation']], $item) as $error) {
                            $errors[] = "{$path}: {$error}";
                        }
                    }

                    continue;
                }
                if (array_diff(array_map('strval', array_keys($item)), ['field', 'op', 'values']) !== []) {
                    $errors[] = "{$path}: field, op and values only";

                    continue;
                }
                $field = $dataset->field(is_string($item['field'] ?? null) ? $item['field'] : '');
                if ($field !== null && ($field->sensitive || $field->contact)) {
                    $errors[] = "{$path}: field [{$field->key}] cannot be a condition";

                    continue;
                }
                if (! in_array($item['op'] ?? null, self::OPS, true)) {
                    $errors[] = "{$path}: unknown operator [".(is_scalar($item['op'] ?? null) ? $item['op'] : '?').']';

                    continue;
                }
                foreach (QuerySpec::filterErrors($dataset, ['field' => $item['field'] ?? '', 'op' => $item['op'], 'values' => $item['values'] ?? []]) as $error) {
                    $errors[] = "{$path}: {$error}";
                }
            }
        }

        return $errors;
    }

    /** @return list<string> */
    private static function relationErrors(array $relation, array $item): array
    {
        if (array_key_exists('who', $item) && (! $relation['who'] || ! in_array($item['who'], self::WHO, true))) {
            return ['who does not apply to this relation'];
        }
        $values = $item['values'] ?? [];
        if ($values === []) {
            return $relation['required'] ? ['a value is needed'] : [];
        }

        return $relation['value'] === null ? ['this relation takes no values']
            : QuerySpec::valueErrors($relation['value'], $relation['value']->hasOptions() ? 'in' : 'between', $values);
    }

    /**
     * A relation item from a form's draft (subject "@relation", op, values, from, to, who): option values as chosen, a number as [from, to].
     * Not checked here (errors()).
     */
    public static function relationItem(Dataset $dataset, array $draft): array
    {
        $key = substr((string) ($draft['subject'] ?? ''), 1);
        $relation = $dataset->relations()[$key] ?? null;
        $bound = fn (string $side) => trim((string) ($draft[$side] ?? '')) === '' ? null : trim((string) $draft[$side]);
        $values = match (true) {
            ($relation['value'] ?? null) === null => [],
            $relation['value']->hasOptions() => array_values((array) ($draft['values'] ?? [])),
            default => $bound('from') === null && $bound('to') === null ? [] : [$bound('from'), $bound('to')],
        };

        return ['relation' => $key, 'op' => (string) ($draft['op'] ?? ''), ...($values === [] ? [] : ['values' => $values]),
            ...(($relation['who'] ?? false) && ($draft['who'] ?? '') === 'family' ? ['who' => 'family'] : [])];
    }

    /** @return array{0: string, 1: list<int|float|string>} the EXISTS of a (validated) relation item and its bound values */
    private static function relationSql(array $relation, array $item): array
    {
        $and = '';
        $bindings = [];
        $values = array_values($item['values'] ?? []);
        if ($values !== [] && $relation['value']->hasOptions()) {
            $and = " AND {$relation['value']->sql} IN (".implode(', ', array_fill(0, count($values), '?')).')';
            $bindings = array_map(fn ($v) => ctype_digit((string) $v) ? (int) $v : $v, $values);
        } elseif ($values !== []) {
            foreach (['>=', '<='] as $i => $operator) {
                if ($values[$i] !== null && $values[$i] !== '') {
                    $and .= " AND {$relation['value']->sql} {$operator} ?";
                    $bindings[] = $values[$i] + 0;
                }
            }
        }

        return [($item['op'] === 'has_not' ? 'NOT ' : '').'EXISTS ('.$relation['sql']($and, $item['who'] ?? self::WHO[0]).')', $bindings];
    }

    /** Adds the (already validated) tree to the query as one nested WHERE. */
    public static function apply(Builder $query, Dataset $dataset, array $tree): void
    {
        $relations = $dataset->relations();
        $query->where(function (Builder $all) use ($tree, $dataset, $relations) {
            foreach ($tree['groups'] as $group) {
                $all->where(function (Builder $one) use ($group, $dataset, $relations) {
                    foreach ($group['items'] as $item) {
                        $one->where(function (Builder $q) use ($item, $dataset, $relations) {
                            if (isset($item['relation'])) {
                                $q->whereRaw(...self::relationSql($relations[$item['relation']], $item));
                            } else {
                                QuerySpec::applyFilter($q, $dataset->field($item['field']), $item['op'], array_values((array) ($item['values'] ?? [])));
                            }
                        }, boolean: $group['join']);
                    }
                }, boolean: $tree['join']);
            }
        });
    }

    /** @return list<array{field: string, op: string, values: list<mixed>}> the field conditions of a tree (no relations) */
    public static function filters(?array $tree): array
    {
        $out = [];
        foreach ((array) ($tree['groups'] ?? []) as $group) {
            foreach ((array) ($group['items'] ?? []) as $item) {
                if (is_array($item) && ! array_key_exists('relation', $item)) {
                    $out[] = ['field' => (string) ($item['field'] ?? ''), 'op' => (string) ($item['op'] ?? ''), 'values' => (array) ($item['values'] ?? [])];
                }
            }
        }

        return $out;
    }

    /** @return list<mixed> every value a tree holds (of its fields and its relations) */
    public static function values(?array $tree): array
    {
        $out = [];
        foreach ((array) ($tree['groups'] ?? []) as $group) {
            foreach ((array) ($group['items'] ?? []) as $item) {
                array_push($out, ...array_values((array) ($item['values'] ?? [])));
            }
        }

        return $out;
    }

    /** @return list<string> the relation keys a tree uses */
    public static function relations(?array $tree): array
    {
        $out = [];
        foreach ((array) ($tree['groups'] ?? []) as $group) {
            foreach ((array) ($group['items'] ?? []) as $item) {
                if (is_array($item) && is_string($item['relation'] ?? null)) {
                    $out[] = $item['relation'];
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> the per-city capabilities that read the records a tree's relations test */
    public static function capabilities(Dataset $dataset, ?array $tree): array
    {
        $relations = $dataset->relations();

        return array_values(array_unique(array_merge(...array_map(fn (string $key) => $relations[$key]['capabilities'] ?? [], self::relations($tree)))));
    }

    /** A flat list of filters (all of them must hold) as one tree; null when there are none. */
    public static function fromFilters(array $filters): ?array
    {
        return $filters === [] ? null : ['join' => 'and', 'groups' => [['join' => 'and', 'items' => array_values($filters)]]];
    }
}
