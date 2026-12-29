<?php

declare(strict_types=1);

namespace App\Support\Datasets;

/**
 * The "ready questions" of the Explore page (task X2): per dataset, a few presets that are each just a spec plus a view
 * (list, pivot or chart). They come from the 15 axes of the desktop statistics (state, fund type, project type, donor, sex,
 * marital status, education, request year ...) and from the most used of the 22 search types (overdue instalments, applications
 * in the full stage, people without projects ...). Only field keys and lookup values appear here, never names or numbers; every
 * preset is checked against its dataset before it is applied (ExploreScenarioTest checks all of them).
 *
 * Labels are `explore.q.<dataset>.<key>` in lang/{ar,en}/explore.php.
 */
final class ExplorePresets
{
    public const VIEWS = ['list', 'pivot', 'chart'];

    /**
     * The ready questions of a source, without those that read a paid, left or overdue field the signed-in account may not see (MoneyAccess).
     *
     * @return list<array{key: string, view: string, rows: string, rowGrain: string, columns: string, columnGrain: string, measure: string, measureField: string, chart: string, filters: list<array{field: string, op: string, values: list<string>}>}>
     */
    public static function for(string $dataset): array
    {
        $hidden = DatasetRegistry::find($dataset)?->hiddenKeys() ?? [];

        return array_values(array_filter(self::all($dataset),
            fn (array $q) => array_intersect([$q['rows'], $q['columns'], $q['measureField'], ...array_column($q['filters'], 'field')], $hidden) === []));
    }

    /** @return list<array<string, mixed>> */
    private static function all(string $dataset): array
    {
        $q = fn (string $key, string $view, string $rows = '', string $columns = '', string $chart = 'bar', string $measure = 'count', string $measureField = '', array $filters = [], string $rowGrain = '', string $columnGrain = '') => [
            'key' => $key, 'view' => $view, 'rows' => $rows, 'rowGrain' => $rowGrain, 'columns' => $columns, 'columnGrain' => $columnGrain,
            'measure' => $measure, 'measureField' => $measureField, 'chart' => $chart, 'filters' => $filters,
        ];

        return match ($dataset) {
            'projects' => [
                $q('by_state', 'chart', 'state'),
                $q('state_by_city', 'pivot', 'state', 'city'),
                $q('beneficiaries_by_city', 'pivot', 'city', measure: 'sum', measureField: 'beneficiaries'),
                $q('by_fund_type', 'chart', 'fund_type', chart: 'pie'),
                $q('by_project_type', 'chart', 'project_type'),
                $q('by_donor', 'chart', 'donor'),
                $q('by_sex', 'chart', 'sex', chart: 'pie'),
                $q('by_stage', 'pivot', 'stage', 'state'),
                $q('by_year', 'chart', 'request_date', chart: 'line', rowGrain: 'year'),
                $q('full_stage', 'list', filters: [['field' => 'stage', 'op' => 'in', 'values' => ['full']]]),
                $q('overdue', 'list', filters: [['field' => 'overdue_installments', 'op' => 'gt', 'values' => ['0']]]),
                $q('this_year', 'list', filters: [['field' => 'request_date', 'op' => 'between', 'values' => ['this_year']]]),
            ],
            'people' => [
                $q('by_sex', 'chart', 'sex', chart: 'pie'),
                $q('by_marital', 'chart', 'marital_status'),
                $q('by_education', 'chart', 'education'),
                $q('by_city', 'chart', 'city'),
                $q('sex_by_city', 'pivot', 'city', 'sex'),
                $q('with_projects', 'pivot', 'has_projects', 'city'),
                $q('without_projects', 'list', filters: [['field' => 'has_projects', 'op' => 'in', 'values' => ['without']]]),
            ],
            // X4 W2: every family member with their household.
            'family_members' => [
                $q('by_relation', 'chart', 'relation'),
                $q('sex_by_city', 'pivot', 'city', 'sex'),
                $q('by_education', 'chart', 'education'),
                $q('beneficiaries_by_city', 'pivot', 'city', 'is_beneficiary'),
                $q('working', 'list', filters: [['field' => 'works', 'op' => 'in', 'values' => ['1']]]),
            ],
            'installments' => [
                $q('status_by_currency', 'pivot', 'status', measure: 'sum', measureField: 'amount'),
                $q('due_by_month', 'chart', 'due_on', chart: 'line', measure: 'sum', measureField: 'amount', rowGrain: 'month'),
                $q('by_donor', 'chart', 'donor', measure: 'sum', measureField: 'amount'),
                $q('by_state', 'pivot', 'state', 'status'),
                $q('by_city', 'chart', 'city', measure: 'sum', measureField: 'amount'),
                $q('overdue', 'list', filters: [['field' => 'status', 'op' => 'in', 'values' => ['overdue']]]),
                $q('this_month', 'list', filters: [['field' => 'due_on', 'op' => 'between', 'values' => ['this_month']]]),
                // W4 (Smart search, «المحفوظة»): the finance views the former analysis tab of «القروض والأقساط» was opened for.
                $q('overdue_by_city', 'pivot', 'city', measure: 'sum', measureField: 'amount', filters: [['field' => 'status', 'op' => 'in', 'values' => ['overdue']]]),
                $q('collected_by_month', 'chart', 'received_on', chart: 'line', measure: 'sum', measureField: 'paid_amount', filters: [['field' => 'status', 'op' => 'in', 'values' => ['paid']]], rowGrain: 'month'),
            ],
            'search_loans' => [
                $q('by_city_year', 'pivot', 'city', 'loan_date', columnGrain: 'year'),
                $q('amount_by_city', 'pivot', 'city', measure: 'sum', measureField: 'amount'),
            ],
            // X16 M4: the ready reports of the visits section.
            'search_visit_dates' => [
                $q('by_city', 'chart', 'city'),
                $q('opening_by_month', 'chart', 'opening_visit', chart: 'line', rowGrain: 'month'),
                $q('visits_by_city', 'pivot', 'city', measure: 'sum', measureField: 'me_visits'),
                $q('waiting_opening', 'list', filters: [['field' => 'opening_visit', 'op' => 'empty', 'values' => []]]),
            ],
            'search_me_visits' => [
                $q('by_month', 'chart', 'visit_date', chart: 'line', rowGrain: 'month'),
                $q('number_by_city', 'pivot', 'city', 'visit_number'),
                $q('by_kind', 'chart', 'visit_kind', chart: 'pie'),
                $q('last_visits', 'list', filters: [['field' => 'last_visit', 'op' => 'in', 'values' => ['yes']]]),
            ],
            default => [],
        };
    }

    /**
     * X4 W2b: the desktop's 15 statistics axes (StatisticsService::AXES) as ready questions on projects, each a pivot of the axis's field.
     * Axes that the desktop showed as "all and funded" are split by the `funded` field (its total is "all"); the loan axes count only
     * projects with a loan (the others fall in "not set"). Keys are `axis_<axis>`; labels are the statistics page's own axis names.
     *
     * @return list<array<string, mixed>>
     */
    public static function axes(string $dataset): array
    {
        if ($dataset !== 'projects') {
            return [];
        }
        $out = [];
        foreach (self::AXIS_FIELDS as $axis => [$field, $grain, $funded]) {
            $out[] = [
                'key' => 'axis_'.$axis, 'view' => 'pivot', 'rows' => $field, 'rowGrain' => $grain, 'columns' => $funded ? 'funded' : '', 'columnGrain' => '',
                'measure' => 'count', 'measureField' => '', 'chart' => 'bar', 'filters' => [], 'axis' => $axis,
            ];
        }

        return $out;
    }

    /** statistics axis => [projects field, date grain, split by funded] */
    public const AXIS_FIELDS = [
        'status' => ['state', '', false], 'fund_type' => ['fund_type', '', true], 'project_type' => ['project_type', '', true],
        'subtype' => ['subtype', '', true], 'category' => ['category', '', true], 'subcategory' => ['subcategory', '', true],
        'partnership' => ['partnership', '', true], 'parish' => ['owner_parish', '', true], 'sex' => ['owner_sex', '', true],
        'marital' => ['owner_marital', '', true], 'age' => ['owner_age', '', true], 'donor' => ['donor', '', false],
        'fund_year' => ['fund_date', 'year', false], 'fund_amount' => ['fund_amount', '', false], 'sustainability' => ['sustainability', '', false],
    ];

    /** @return array<string, mixed>|null */
    public static function find(string $dataset, string $key): ?array
    {
        foreach ([...self::for($dataset), ...self::axes($dataset)] as $preset) {
            if ($preset['key'] === $key) {
                return $preset;
            }
        }

        return null;
    }
}
