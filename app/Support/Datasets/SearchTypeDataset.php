<?php

namespace App\Support\Datasets;

use App\Models\City;
use App\Services\ProjectNumberAllocator;
use App\Services\Reports\ProjectReportFilters;
use App\Services\Reports\Search\SearchMode;
use App\Services\Reports\Search\SearchModes;
use App\Support\ArabicSearch;
use App\Support\CityContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * X4 W2b part 2: one of the desktop's 22 search types ("Search by", SearchModes) as a workspace source, so its rows can be filtered on
 * any field, grouped, crossed, charted and explained like every other source. Each search type builds its cells in PHP (lines()); here
 * every cell is a SQL field instead, giving the same rows (SearchTypeParityTest checks the counts and the computed values).
 *
 * Shared by every search type: the same cities (the type's own capabilities, all of them in a city), only projects with a state in
 * force (the desktop's `Current_State = 1`), and the common project fields on these aliases:
 *   {pj} the project (`pr`, or the base table `projects`), ci (city), cs (state in force), st (its state),
 *   bp (the project's beneficiary: its first applicant with the beneficiary role, else its first applicant).
 */
abstract class SearchTypeDataset extends Dataset
{
    /** The alias of the project on the base query. */
    protected string $pj = 'pr';

    /** The search type (SearchModes key) this source mirrors. */
    abstract public function mode(): string;

    public function key(): string
    {
        return 'search_'.str_replace('-', '_', $this->mode());
    }

    public function label(): string
    {
        return __('search.modes.'.$this->mode());
    }

    public function searchMode(): SearchMode
    {
        return SearchModes::make($this->mode());
    }

    /** The select group of the search page (applications, people, money, field). */
    public function group(): string
    {
        return $this->searchMode()->group();
    }

    public function viewCapabilities(): array
    {
        return $this->searchMode()->capabilities();
    }

    /** The Search page's export rule for the type (reports.export, plus finance.export for loans). */
    public function exportCapabilities(): array
    {
        return $this->searchMode()->exportCapabilities();
    }

    public function cityColumn(): string
    {
        return $this->pj.'.city_id';
    }

    /** Joins the project with its city, its state in force and its beneficiary; `$on` holds the project id (null: the base is projects). */
    protected function withProject(Builder $query, ?string $on): Builder
    {
        $current = DB::table('project_state_history')->where('is_current', true)->whereNull('deleted_at')->groupBy('project_id')
            ->select('project_id', DB::raw('MAX(id) as history_id'));
        $role = ProjectReportFilters::BENEFICIARY_ROLE;
        $applicant = DB::table('project_applicants as pa')->join('people as pp', 'pp.id', '=', 'pa.person_id')->whereNull('pa.deleted_at')->whereNull('pp.deleted_at')
            ->select('pa.project_id')->selectRaw("COALESCE(MIN(CASE WHEN pa.role = '{$role}' THEN pa.id END), MIN(pa.id)) as applicant_id")->groupBy('pa.project_id');
        $pj = $this->pj;
        if ($on !== null) {
            $query->join("projects as {$pj}", fn ($j) => $j->on("{$pj}.id", '=', $on)->whereNull("{$pj}.deleted_at"));
        }

        return $query->join('cities as ci', 'ci.id', '=', "{$pj}.city_id")
            ->joinSub($current, 'cur', 'cur.project_id', '=', "{$pj}.id")
            ->join('project_state_history as cs', 'cs.id', '=', 'cur.history_id')
            ->join('project_states as st', 'st.id', '=', 'cs.project_state_id')
            ->leftJoinSub($applicant, 'bap', 'bap.project_id', '=', "{$pj}.id")
            ->leftJoin('project_applicants as ba', 'ba.id', '=', 'bap.applicant_id')
            ->leftJoin('people as bp', 'bp.id', '=', 'ba.person_id');
    }

    /** @return list<int> the cities where the signed-in account holds people.view (memoised per request) */
    protected static function peopleCities(): array
    {
        $account = auth()->user();
        if (! $account instanceof \App\Models\WebAccount) {
            return [];
        }

        return app()->bound('search-type.people-cities.'.$account->id) ? app('search-type.people-cities.'.$account->id) : tap(
            app(\App\Services\AccountAccess::class)->cities($account, 'people.view')->pluck('id')->map(fn ($id) => (int) $id)->all(),
            fn ($ids) => app()->instance('search-type.people-cities.'.$account->id, $ids),
        );
    }

    /** Every applicant of the row's project, the beneficiary first, as the Search page lists them (shown and exported; not filtered or grouped). */
    protected function applicantsField(string $key): Field
    {
        $role = ProjectReportFilters::BENEFICIARY_ROLE;

        return new Field($key, 'search.columns.'.$key, 'text', 'NULL', filterable: false, sortable: false, sensitive: true,
            with: ['row_all_project' => $this->pj.'.id'],
            cell: fn (object $row) => ['text' => DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')
                ->where('a.project_id', $row->row_all_project)->whereNull('a.deleted_at')->whereNull('pe.deleted_at')
                ->orderByRaw('CASE WHEN a.role = ? THEN 0 ELSE 1 END', [$role])->orderBy('a.id')
                ->get(['pe.first_name', 'pe.last_name', 'pe.father_name'])
                ->map(function ($p) {
                    $name = trim(($p->first_name ?? '').' '.($p->last_name ?? ''));

                    return (string) $p->father_name !== '' ? $name.' '.__('search.son_of').' '.$p->father_name : $name;
                })->implode(', ')]);
    }

    /** value => name, in the current language, of a lookup table. */
    protected static function names(string $table): \Closure
    {
        return fn () => DB::table($table)->orderBy('id')->get(['id', 'name_ar', 'name_en'])
            ->mapWithKeys(fn ($r) => [$r->id => app()->getLocale() === 'en' && (string) $r->name_en !== '' ? $r->name_en : $r->name_ar])->all();
    }

    protected function lookupField(string $key, string $sql, string $table, string $label = ''): Field
    {
        return new Field($key, $label !== '' ? $label : 'search.columns.'.$key, 'lookup', $sql, groupable: true, options: self::names($table));
    }

    /**
     * The project number (linked to the page of the row's link kind), the beneficiary, the city, the state in force and the project's
     * career and categories, plus its donor and type.
     *
     * @param  list<string>  $only  the keys wanted, in order (empty: all)
     * @return list<Field>
     */
    protected function projectFields(string $link = 'project', array $only = []): array
    {
        $pj = $this->pj;
        $route = SearchMode::LINKS[$link][0];
        $param = SearchMode::LINKS[$link][2];
        $en = fn () => app()->getLocale() === 'en';
        $fields = [
            'number' => new Field('number', 'search.columns.number', 'number', "{$pj}.project_number", with: ['row_city_code' => 'ci.code', 'row_project_id' => "{$pj}.id"],
                cell: fn (object $row) => [
                    'text' => ProjectNumberAllocator::display((string) $row->row_city_code, (int) $row->col_number),
                    'href' => route($route, ['locale' => app()->getLocale(), $param => $row->row_project_id]), 'ltr' => false, 'class' => 'hc-pnum',
                ]),
            'beneficiary' => new Field('beneficiary', 'search.columns.beneficiary', 'text', 'bp.first_name', sortable: false, sensitive: true,
                searchColumns: ['bp.first_name', 'bp.father_name', 'bp.last_name'], with: ['row_bp_last' => 'bp.last_name'],
                cell: fn (object $row) => ['text' => trim(($row->col_beneficiary ?? '').' '.($row->row_bp_last ?? ''))]),
            // Every applicant, the beneficiary first, as "name son/daughter of father" (the Search page's "beneficiaries"); worked out per row.
            'beneficiaries' => $this->applicantsField('beneficiaries'),
            'father' => new Field('father', 'search.columns.father', 'text', 'bp.father_name', sortable: false, sensitive: true),
            // As on the Search page, the mobile is blank where the reader does not hold people.view in the row's city.
            'mobile' => new Field('mobile', 'search.columns.mobile', 'text', 'bp.mobile', filterable: false, sortable: false, sensitive: true, with: ['row_mobile_city' => "{$pj}.city_id"],
                cell: fn (object $row) => in_array((int) $row->row_mobile_city, self::peopleCities(), true) ? ['ltr' => true] : ['text' => '', 'export' => null]),
            'city' => new Field('city', 'search.columns.city', 'lookup', "{$pj}.city_id", groupable: true, options: function () use ($en) {
                $context = app(CityContext::class);
                $query = City::query()->orderBy('id');
                $context->active() && $query->whereIn('id', $context->cityIds());

                return $query->get(['id', 'name_ar', 'name_en'])->mapWithKeys(fn ($c) => [$c->id => $en() ? $c->name_en : $c->name_ar])->all();
            }),
            'state' => $this->lookupField('state', 'cs.project_state_id', 'project_states'),
            'career' => $this->lookupField('career', "{$pj}.career_id", 'careers'),
            'category' => $this->lookupField('category', "{$pj}.project_category_id", 'project_categories'),
            'subcategory' => $this->lookupField('subcategory', "{$pj}.project_subcategory_id", 'project_subcategories'),
            'donor' => $this->lookupField('donor', "{$pj}.donor_id", 'donors'),
            'group' => $this->lookupField('group', "{$pj}.donor_group_id", 'donor_groups'),
            'project_type' => $this->lookupField('project_type', "{$pj}.project_type_id", 'project_types', 'hc.project_type'),
            'request_date' => new Field('request_date', 'hc.request_date', 'date', "{$pj}.request_date", groupable: true),
        ];
        if ($only === []) {
            return array_values($fields);
        }

        return array_values(array_map(fn ($k) => $fields[$k], $only));
    }

    /** The search page's order: by project number, then city. */
    protected function defaultOrder(Builder $query): void
    {
        $query->orderBy($this->pj.'.project_number')->orderBy($this->pj.'.city_id');
    }

    /** A term of digits matches the project number; any other term needs every word in the beneficiary's name. */
    public function search(Builder $query, string $text): Builder
    {
        $terms = SearchTerms::split($text);
        if ($terms === []) {
            return $query;
        }
        $pj = $this->pj;

        return $query->where(function (Builder $any) use ($terms, $pj) {
            foreach ($terms as $term) {
                $digits = preg_replace('/\D/', '', $term);
                if ($digits !== '' && preg_match('/^[A-Za-z]{0,3}[\s\-]?\d+$/', $term) === 1) {
                    $any->orWhere("{$pj}.project_number", (int) $digits);

                    continue;
                }
                $any->orWhere(function (Builder $all) use ($term) {
                    foreach (SearchTerms::words($term) as $word) {
                        $all->where(function (Builder $q) use ($word) {
                            foreach ($this->searchColumns() as $column) {
                                ArabicSearch::orWhereLike($q, $column, $word);
                            }
                        });
                    }
                });
            }
        });
    }

    /** @return list<string> the columns a word of free text is looked for in */
    protected function searchColumns(): array
    {
        return ['bp.first_name', 'bp.father_name', 'bp.last_name'];
    }
}
