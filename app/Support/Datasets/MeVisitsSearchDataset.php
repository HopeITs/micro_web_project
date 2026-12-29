<?php

namespace App\Support\Datasets;

use App\Models\MeVisit;
use Illuminate\Database\Eloquent\Builder;

/**
 * X4 W2b part 2: "Monitoring visits (1 to 5)" (MeVisitSearch) as a workspace source: every M&E visit with its project and the visited person,
 * net profit, result and evaluation (the active result range holding the result), and the marks of the first and the last recorded visitor.
 * The Search page's switch "last visit only" is the condition "Last visit of the person = yes".
 * Aliases: me_visits, pe (the visited person), plus the shared project aliases.
 */
final class MeVisitsSearchDataset extends SearchTypeDataset
{
    public function mode(): string
    {
        return 'me-visits';
    }

    /** pe on its id. */
    protected function optionalJoins(): array
    {
        return [...parent::optionalJoins(), 'pe'];
    }

    public function query(): Builder
    {
        return $this->withProject(MeVisit::query(), 'me_visits.project_id')
            ->leftJoin('people as pe', fn ($j) => $j->on('pe.id', '=', 'me_visits.person_id')->whereNull('pe.deleted_at'));
    }

    protected function define(): array
    {
        $range = fn (string $column) => "(SELECT r.{$column} FROM me_result_ranges r WHERE r.is_active = 1 AND me_visits.result >= r.min_value AND me_visits.result <= r.max_value ORDER BY r.sort_order, r.id LIMIT 1)";
        $mark = fn (string $pick) => "(SELECT v.mark FROM me_visit_visitors v WHERE v.me_visit_id = me_visits.id AND v.deleted_at IS NULL ORDER BY v.id {$pick} LIMIT 1)";
        $last = '(CASE WHEN NOT EXISTS (SELECT 1 FROM me_visits m2 WHERE m2.person_id = me_visits.person_id AND m2.deleted_at IS NULL'
            ." AND (m2.visit_number > me_visits.visit_number OR (m2.visit_number = me_visits.visit_number AND m2.id > me_visits.id))) THEN 'yes' ELSE 'no' END)";

        return [
            ...$this->projectFields('project', ['number']),
            new Field('beneficiary', 'search.columns.beneficiary', 'text', 'pe.first_name', sortable: false, sensitive: true,
                searchColumns: ['pe.first_name', 'pe.father_name', 'pe.last_name'], with: ['row_pe_last' => 'pe.last_name', 'row_pe_father' => 'pe.father_name'],
                cell: function (object $row) {
                    $name = trim(($row->col_beneficiary ?? '').' '.($row->row_pe_last ?? ''));
                    $father = (string) ($row->row_pe_father ?? '');

                    return ['text' => $father !== '' && $name !== '' ? $name.' '.__('search.son_of').' '.$father : $name];
                }),
            ...$this->projectFields('project', ['career']),
            new Field('visit_date', 'search.columns.visit_date', 'date', 'me_visits.visit_date', groupable: true),
            new Field('visit_number', 'search.columns.visit_number', 'enum', 'me_visits.visit_number', groupable: true,
                options: fn () => array_combine(array_map('strval', range(1, 5)), array_map('strval', range(1, 5)))),
            new Field('visit_kind', 'search.columns.visit_kind', 'enum', "(CASE WHEN LOWER(me_visits.kind) = 'v' THEN 'v' ELSE 'o' END)", groupable: true,
                options: fn () => ['v' => __('search.me_kind.v'), 'o' => __('search.me_kind.o')]),
            new Field('profit', 'search.columns.profit', 'number', 'me_visits.profit', aggregatable: true),
            new Field('result', 'search.columns.result', 'number', 'me_visits.result', aggregatable: true),
            new Field('evaluation', 'search.columns.evaluation', 'text', "(CASE WHEN me_visits.result IS NULL THEN NULL ELSE {$range('name_ar')} END)",
                with: ['row_eval_en' => "(CASE WHEN me_visits.result IS NULL THEN NULL ELSE {$range('name_en')} END)"],
                cell: fn (object $row) => app()->getLocale() === 'en' && (string) ($row->row_eval_en ?? '') !== '' ? ['text' => (string) $row->row_eval_en] : []),
            new Field('visitor1_mark', 'search.columns.visitor1_mark', 'number', $mark('ASC'), aggregatable: true),
            new Field('visitor2_mark', 'search.columns.visitor2_mark', 'number', $mark('DESC'), aggregatable: true),
            ...$this->projectFields('project', ['donor', 'category', 'subcategory']),
            new Field('last_visit', 'search.columns.last_visit', 'enum', $last, groupable: true, options: fn () => ['yes' => __('search.yes'), 'no' => __('search.no')]),
            ...$this->projectFields('project', ['city', 'state']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['number', 'beneficiary', 'visit_date', 'visit_number', 'visit_kind', 'profit', 'result', 'evaluation', 'city'];
    }

    protected function rowSelect(): array
    {
        return ['me_visits.id as id'];
    }

    protected function searchColumns(): array
    {
        return ['pe.first_name', 'pe.father_name', 'pe.last_name'];
    }
}
