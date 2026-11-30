<?php

namespace App\Support\Datasets;

use App\Models\Project;
use App\Services\Reports\Search\ApplicationSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * X4 W2b part 2: "Applications" (ApplicationSearch) as a workspace source: one row per project and applicant (beneficiary, partner) and
 * loan, with the project, its state in force, the loan and the person's details. The figures ApplicationSearch works out in PHP are SQL:
 *   waiting months = whole months from the request to the loan; age at request = whole years from birth to the request;
 *   sustainability = years (days ÷ 365.25, two decimals) from the loan to the state date (cancelled, closed) or to today (financed,
 *   finished), else none; state changes = the rows of the project's state history.
 * Aliases: projects (the base table), a (applicant), pe (the person), l (loan), plus the shared project aliases.
 */
final class ApplicationsSearchDataset extends SearchTypeDataset
{
    protected string $pj = 'projects';

    public function mode(): string
    {
        return 'applications';
    }

    public function currencyField(): ?string
    {
        return 'currency';
    }

    public function query(): Builder
    {
        return $this->withProject(Project::query(), null)
            ->leftJoin('project_applicants as a', fn ($j) => $j->on('a.project_id', '=', 'projects.id')->whereNull('a.deleted_at'))
            ->leftJoin('people as pe', fn ($j) => $j->on('pe.id', '=', 'a.person_id')->whereNull('pe.deleted_at'))
            ->leftJoin('loans as l', fn ($j) => $j->on('l.project_id', '=', 'projects.id')->whereNull('l.deleted_at'));
    }

    protected function define(): array
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $closed = "'".implode("', '", ApplicationSearch::CLOSED)."'";
        $funded = "'".implode("', '", ApplicationSearch::FUNDED)."'";
        $end = "(CASE WHEN st.name_en IN ({$closed}) THEN cs.changed_on WHEN st.name_en IN ({$funded}) THEN CURRENT_DATE END)";
        $days = $sqlite ? "(julianday({$end}) - julianday(l.taken_on))" : "DATEDIFF({$end}, l.taken_on)";
        $text = fn (string $key, string $sql, bool $sensitive = false) => new Field($key, 'search.columns.'.$key, 'text', $sql, sensitive: $sensitive, sortable: ! $sensitive);
        $date = fn (string $key, string $sql) => new Field($key, 'search.columns.'.$key, 'date', $sql, groupable: true);
        $number = fn (string $key, string $sql) => new Field($key, 'search.columns.'.$key, 'number', $sql, aggregatable: true);

        return [
            ...$this->projectFields('project', ['number']),
            new Field('beneficiary', 'search.columns.beneficiary', 'text', 'pe.first_name', sortable: false, sensitive: true,
                searchColumns: ['pe.first_name', 'pe.father_name', 'pe.last_name'], with: ['row_pe_last' => 'pe.last_name', 'row_pe_id' => 'pe.id'],
                cell: fn (object $row) => ['text' => trim(($row->col_beneficiary ?? '').' '.($row->row_pe_last ?? ''))]
                    + ($row->row_pe_id === null ? [] : ['href' => route('people.show', ['locale' => app()->getLocale(), 'person' => $row->row_pe_id])])),
            $text('beneficiary_en', 'pe.full_name_en', true),
            $text('father', 'pe.father_name', true),
            $text('mother', 'pe.mother_name', true),
            ...$this->projectFields('project', ['career']),
            $text('description', 'projects.name'),
            $text('speciality', 'projects.speciality'),
            ...$this->projectFields('project', ['category', 'subcategory']),
            $this->lookupField('project_type', 'projects.project_type_id', 'project_types'),
            $this->lookupField('subtype', 'projects.project_subtype_id', 'project_subtypes'),
            $this->lookupField('fund_type', 'projects.fund_type_id', 'fund_types'),
            $date('request_date', 'projects.request_date'),
            ...$this->projectFields('project', ['state']),
            $date('state_date', 'cs.changed_on'),
            $number('state_count', '(SELECT COUNT(*) FROM project_state_history sh WHERE sh.project_id = projects.id AND sh.deleted_at IS NULL)'),
            $date('fund_date', 'l.taken_on'),
            new Field('fund_amount', 'search.columns.fund_amount', 'money', 'l.amount', aggregatable: true),
            new Field('currency', 'search.columns.currency', 'enum', 'l.currency', groupable: true, options: fn () => ['SYP' => 'SYP', 'SP' => 'SP', 'USD' => 'USD']),
            ...$this->projectFields('project', ['donor', 'group']),
            $number('waiting_months', '(CASE WHEN projects.request_date IS NOT NULL AND l.taken_on IS NOT NULL THEN '.$this->months('projects.request_date', 'l.taken_on').' END)'),
            $number('sustainability', "(CASE WHEN l.taken_on IS NOT NULL AND {$end} IS NOT NULL THEN ROUND({$days} / 365.25, 2) END)"),
            $date('birth_date', 'pe.birth_date'),
            $number('age_at_request', '(CASE WHEN pe.birth_date IS NOT NULL AND projects.request_date IS NOT NULL THEN '.$this->years('pe.birth_date', 'projects.request_date').' END)'),
            $this->lookupField('parish', 'pe.parish_id', 'parishes'),
            $this->lookupField('priest1', 'pe.priest_id', 'priests'),
            $this->lookupField('priest2', 'pe.second_priest_id', 'priests'),
            $this->lookupField('home_street', 'pe.street_id', 'streets'),
            $text('address', 'pe.home_address', true),
            $text('registration', 'pe.registration_place'),
            new Field('national_number', 'search.columns.national_number', 'text', 'pe.national_number', filterable: false, sortable: false, sensitive: true, cell: fn () => ['ltr' => true], contact: true),
            new Field('mobile', 'search.columns.mobile', 'text', 'pe.mobile', filterable: false, sortable: false, sensitive: true, cell: fn () => ['ltr' => true], contact: true),
            new Field('mobile2', 'search.columns.mobile2', 'text', 'pe.mobile_2', filterable: false, sortable: false, sensitive: true, cell: fn () => ['ltr' => true], contact: true),
            $number('family_size', 'pe.family_size'),
            $number('at_home', 'pe.household_size'),
            $text('military', 'pe.military_service'),
            $date('discharge_date', 'pe.military_service_date'),
            $text('military_note', 'pe.military_service_note'),
            new Field('military_war', 'search.columns.military_war', 'bool', 'pe.military_in_war', groupable: true, options: fn () => ['1' => __('search.yes'), '0' => __('search.no')]),
            new Field('sex', 'search.columns.sex', 'enum', 'pe.sex', groupable: true, options: fn () => ['male' => __('search.sex.male'), 'female' => __('search.sex.female')]),
            $this->lookupField('marital', 'pe.marital_status_id', 'marital_statuses'),
            $this->lookupField('project_street', 'projects.street_id', 'streets'),
            $text('project_place', 'projects.place_address'),
            new Field('role', 'search.columns.role', 'enum', 'a.role', groupable: true, options: fn () => DB::table('project_applicants')->whereNotNull('role')->distinct()->orderBy('role')->pluck('role', 'role')->all()),
            new Field('stage', 'search.columns.stage', 'enum', "COALESCE(projects.application_stage, 'full')", groupable: true,
                options: fn () => ['preliminary' => __('search.stage.preliminary'), 'full' => __('search.stage.full')]),
            ...$this->projectFields('project', ['city']),
        ];
    }

    /** Whole months from $from to $to (dates), cut toward zero as Carbon's diffInMonths. */
    private function months(string $from, string $to): string
    {
        if (DB::getDriverName() !== 'sqlite') {
            return "TIMESTAMPDIFF(MONTH, {$from}, {$to})";
        }
        $m = "((CAST(strftime('%Y', {$to}) AS INTEGER) - CAST(strftime('%Y', {$from}) AS INTEGER)) * 12 + CAST(strftime('%m', {$to}) AS INTEGER) - CAST(strftime('%m', {$from}) AS INTEGER))";
        $d = fn (string $x) => "strftime('%d', {$x})";

        return "(CASE WHEN {$m} > 0 AND {$d($to)} < {$d($from)} THEN {$m} - 1 WHEN {$m} < 0 AND {$d($to)} > {$d($from)} THEN {$m} + 1 ELSE {$m} END)";
    }

    /** Whole years from $from to $to (dates), cut toward zero as Carbon's diffInYears. */
    private function years(string $from, string $to): string
    {
        if (DB::getDriverName() !== 'sqlite') {
            return "TIMESTAMPDIFF(YEAR, {$from}, {$to})";
        }
        $y = "(CAST(strftime('%Y', {$to}) AS INTEGER) - CAST(strftime('%Y', {$from}) AS INTEGER))";
        $md = fn (string $x) => "strftime('%m-%d', {$x})";

        return "(CASE WHEN {$y} > 0 AND {$md($to)} < {$md($from)} THEN {$y} - 1 WHEN {$y} < 0 AND {$md($to)} > {$md($from)} THEN {$y} + 1 ELSE {$y} END)";
    }

    public function defaultColumns(): array
    {
        return ['number', 'beneficiary', 'role', 'career', 'state', 'request_date', 'fund_date', 'fund_amount', 'currency'];
    }

    /** One row per project, applicant and loan: the row id names all three. */
    protected function rowSelect(): array
    {
        $id = DB::getDriverName() === 'sqlite'
            ? "projects.id || '-' || COALESCE(a.id, 0) || '-' || COALESCE(l.id, 0)"
            : "CONCAT(projects.id, '-', COALESCE(a.id, 0), '-', COALESCE(l.id, 0))";

        return [DB::raw("{$id} as id")];
    }

    public function order(Builder $query, QuerySpec $spec): Builder
    {
        return parent::order($query, $spec)->orderBy('a.id')->orderBy('l.id');
    }

    protected function searchColumns(): array
    {
        return ['pe.first_name', 'pe.father_name', 'pe.last_name', 'pe.full_name_en'];
    }
}
