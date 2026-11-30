<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Datasets\Dataset;
use App\Support\Datasets\ProjectsDataset;
use App\Support\Datasets\QuerySpec;
use Illuminate\Database\Eloquent\Builder;

/**
 * X5.6 "All data": the optional filters shared by every chosen group. The city narrows each group's own rows. The others
 * (application stage, state, donor, project type, request years, funding years) describe PROJECTS; each group keeps the rows that
 * belong to a matching project (Dataset::narrowToProjects). They are the projects source's own fields and rules, so "All data" and
 * the projects list can never disagree. A group that is not tied to a project (profession meetings) follows the city only.
 *
 * The values are lookup ids and years, so they may live in the address; anything unknown is dropped.
 */
final class SharedFilters
{
    /** filter => the projects field it filters (null: the group's own city column) */
    public const LISTS = ['city' => null, 'stage' => 'stage', 'state' => 'state', 'donor' => 'donor', 'project_type' => 'project_type'];

    /** filter => [projects date field, side] */
    public const YEARS = [
        'request_from' => ['request_date', 'from'], 'request_to' => ['request_date', 'to'],
        'fund_from' => ['fund_date', 'from'], 'fund_to' => ['fund_date', 'to'],
    ];

    public const MIN_YEAR = 1990;

    public const MAX_YEAR = 2100;

    /** @return array<string, array<string, string>> filter => value => label, of the list filters */
    public static function options(): array
    {
        $projects = new ProjectsDataset;
        $out = [];
        foreach (self::LISTS as $filter => $field) {
            $out[$filter] = $projects->field($field ?? 'city')->options();
        }

        return $out;
    }

    /**
     * Only known filters with known values; the two years of a range in order.
     *
     * @return array<string, list<string>|int> only the filters that are set
     */
    public static function clean(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $options = null;
        $out = [];
        foreach (array_keys(self::LISTS) as $filter) {
            $values = is_array($input[$filter] ?? null) ? $input[$filter] : [];
            if ($values === []) {
                continue;
            }
            $options ??= self::options();
            $values = array_values(array_unique(array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $values),
                fn (string $v) => $v !== '' && array_key_exists($v, $options[$filter]))));
            if ($values !== []) {
                $out[$filter] = $values;
            }
        }
        foreach (array_keys(self::YEARS) as $filter) {
            $year = $input[$filter] ?? null;
            if (is_scalar($year) && preg_match('/\A\d{4}\z/', trim((string) $year)) === 1) {
                $year = (int) $year;
                if ($year >= self::MIN_YEAR && $year <= self::MAX_YEAR) {
                    $out[$filter] = $year;
                }
            }
        }
        foreach ([['request_from', 'request_to'], ['fund_from', 'fund_to']] as [$from, $to]) {
            if (isset($out[$from], $out[$to]) && $out[$from] > $out[$to]) {
                [$out[$from], $out[$to]] = [$out[$to], $out[$from]];
            }
        }

        return $out;
    }

    /** The conditions on projects (everything but the city), as the projects source filters them. */
    public static function projectSpec(array $filters): QuerySpec
    {
        $spec = [];
        foreach (self::LISTS as $filter => $field) {
            if ($field !== null && isset($filters[$filter])) {
                $spec[] = ['field' => $field, 'op' => 'in', 'values' => $filters[$filter]];
            }
        }
        $ranges = [];
        foreach (self::YEARS as $filter => [$field, $side]) {
            if (isset($filters[$filter])) {
                $ranges[$field] ??= ['from' => '', 'to' => ''];
                $ranges[$field][$side] = $filters[$filter].($side === 'from' ? '-01-01' : '-12-31');
            }
        }
        foreach ($ranges as $field => $range) {
            $spec[] = ['field' => $field, 'op' => 'between', 'values' => [$range['from'], $range['to']]];
        }

        return new QuerySpec($spec);
    }

    /** Narrows a group's query (already on its permitted cities) by the cleaned filters. */
    public static function apply(Builder $query, Dataset $dataset, array $filters): Builder
    {
        if (isset($filters['city'])) {
            $query->whereIn($dataset->cityColumn(), array_map('intval', $filters['city']));
        }
        $spec = self::projectSpec($filters);
        if ($spec->filters !== [] && $dataset->projectLink() !== 'none') {
            $projects = new ProjectsDataset;
            $dataset->narrowToProjects($query, $spec->apply($projects->query(), $projects, [], false)->select('projects.id')->toBase());
        }

        return $query;
    }
}
