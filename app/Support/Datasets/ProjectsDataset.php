<?php

namespace App\Support\Datasets;

use App\Models\AssetType;
use App\Models\Career;
use App\Models\City;
use App\Models\Donor;
use App\Models\DonorGroup;
use App\Models\EducationLevel;
use App\Models\EducationType;
use App\Models\FundType;
use App\Models\MaritalStatus;
use App\Models\Parish;
use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\ProjectState;
use App\Models\ProjectSubcategory;
use App\Models\ProjectSubtype;
use App\Models\ProjectType;
use App\Models\Street;
use App\Services\People\Households;
use App\Services\ProjectNumberAllocator;
use App\Services\Reports\ProjectReportFilters;
use App\Services\Reports\Search\ApplicationSearch;
use App\Services\Reports\StatisticsService;
use App\Support\ArabicSearch;
use App\Support\CityContext;
use App\Support\ProjectStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Projects of the permitted cities with their first applicant and current state (the projects list, F3).
 * Aliases on the base query: projects, c (city), p (first applicant person), cs (current state row), st (state).
 */
final class ProjectsDataset extends Dataset
{
    public function key(): string
    {
        return 'projects';
    }

    public function viewCapabilities(): array
    {
        return ['projects.view'];
    }

    public function listRoute(): ?string
    {
        return 'projects.index';
    }

    public function listParams(): array
    {
        return ['city' => ['city', true]];
    }

    /** p and st on their ids, ap on the project it is grouped by; not cs (two current states of a project would be two rows). */
    protected function optionalJoins(): array
    {
        return ['ap', 'p', 'st'];
    }

    public function query(): Builder
    {
        $current = DB::table('project_state_history')->select('project_id', 'project_state_id', 'changed_on')->where('is_current', true)->whereNull('deleted_at');
        $applicant = DB::table('project_applicants as pa')->join('people as pp', 'pp.id', '=', 'pa.person_id')
            ->whereNull('pa.deleted_at')->select('pa.project_id', DB::raw('MIN(pp.id) as person_id'))->groupBy('pa.project_id');

        // Project::query() carries CityScope: the permitted cities are applied before any filter.
        return Project::query()
            ->join('cities as c', 'c.id', '=', 'projects.city_id')
            ->leftJoinSub($applicant, 'ap', 'ap.project_id', '=', 'projects.id')
            ->leftJoin('people as p', 'p.id', '=', 'ap.person_id')
            ->leftJoinSub($current, 'cs', 'cs.project_id', '=', 'projects.id')
            ->leftJoin('project_states as st', 'st.id', '=', 'cs.project_state_id');
    }

    protected function define(): array
    {
        $en = fn () => app()->getLocale() === 'en';
        $lookup = fn (string $model) => fn () => $model::query()->ordered()->get(['id', 'name_ar', 'name_en'])
            ->mapWithKeys(fn ($row) => [$row->id => $row->label()])->all();

        // Related values as correlated scalar subqueries: one value per project row, no GROUP BY on the outer query
        // (valid under MariaDB ONLY_FULL_GROUP_BY), usable in a select, a where and an order by.
        $loanAmount = '(SELECT SUM(l.amount) FROM loans l WHERE l.project_id = projects.id AND l.deleted_at IS NULL)';
        $overdue = '(SELECT COUNT(*) FROM loan_installments li JOIN loans lo ON lo.id = li.loan_id WHERE lo.project_id = projects.id'
            .' AND lo.deleted_at IS NULL AND li.deleted_at IS NULL AND li.adjustment IS NULL AND li.is_paid = 0 AND li.due_on < CURRENT_DATE)';

        return [
            new Field('number', 'hc.number', 'number', 'projects.project_number', groupable: false,
                with: ['row_city_code' => 'c.code'],
                cell: fn (object $row) => [
                    'text' => ProjectNumberAllocator::display((string) $row->row_city_code, (int) $row->col_number),
                    'href' => route('projects.show', ['locale' => app()->getLocale(), 'project' => $row->id]), 'ltr' => false, 'class' => 'hc-pnum',
                ]),
            new Field('beneficiary', 'hc.beneficiary', 'text', 'p.first_name', sortable: false, sensitive: true,
                searchColumns: ['p.first_name', 'p.father_name', 'p.last_name'],
                with: ['row_father_name' => 'p.father_name', 'row_last_name' => 'p.last_name'],
                cell: fn (object $row) => ['text' => trim(preg_replace('/\s+/u', ' ', $row->col_beneficiary.' '.$row->row_father_name.' '.$row->row_last_name))]),
            new Field('national_number', 'hc.national_number', 'text', 'p.national_number', sortable: false, sensitive: true, contact: true),
            new Field('name', 'hc.project', 'text', 'projects.name'),
            new Field('city', 'hc.city', 'lookup', 'projects.city_id', groupable: true, options: function () use ($en) {
                $context = app(CityContext::class);
                $query = City::query()->orderBy('id');
                if ($context->active()) {
                    $query->whereIn('id', $context->cityIds());
                }

                return $query->get(['id', 'name_ar', 'name_en'])->mapWithKeys(fn ($c) => [$c->id => $en() ? $c->name_en : $c->name_ar])->all();
            }),
            new Field('stage', 'hc.stage', 'enum', 'projects.application_stage', groupable: true,
                options: fn () => ['preliminary' => __('hc.stage_preliminary'), 'full' => __('hc.stage_full')],
                cell: fn (object $row) => $row->col_stage === null ? [] : ['badge' => true, 'tone' => $row->col_stage === 'full' ? 'brand' : null]),
            new Field('state', 'hc.state', 'lookup', 'cs.project_state_id', groupable: true, options: $lookup(ProjectState::class),
                with: ['row_state_en' => 'st.name_en'],
                cell: fn (object $row) => $row->col_state === null ? [] : ['badge' => true, 'tone' => ProjectStatus::tone($row->row_state_en), 'icon' => ProjectStatus::icon($row->row_state_en), 'state_en' => $row->row_state_en]),
            new Field('state_changed_on', 'hc.state_changed_on', 'date', 'cs.changed_on'),
            new Field('request_date', 'hc.request_date', 'date', 'projects.request_date', groupable: true),
            new Field('requested_amount', 'hc.requested', 'money', 'projects.requested_amount', aggregatable: true),
            new Field('project_type', 'hc.project_type', 'lookup', 'projects.project_type_id', groupable: true, options: $lookup(ProjectType::class)),
            new Field('fund_type', 'hc.fund_type', 'lookup', 'projects.fund_type_id', groupable: true, options: $lookup(FundType::class)),
            new Field('donor', 'hc.donor', 'lookup', 'projects.donor_id', groupable: true, options: $lookup(Donor::class)),
            new Field('sex', 'hc.beneficiary_sex', 'enum', 'p.sex', groupable: true,
                options: fn () => ['male' => __('hc.sex_male'), 'female' => __('hc.sex_female')]),
            new Field('mobile', 'hc.beneficiary_mobile', 'text', 'p.mobile', sortable: false, sensitive: true, cell: fn () => ['ltr' => true], contact: true),
            new Field('loan_amount', 'hc.loan_amount', 'money', $loanAmount, aggregatable: true),
            // X4 W2: the project's beneficiaries (owner and partners). Summed over projects it counts a person once per project; the reach
            // strip counts each person once (ReachCounter).
            new Field('beneficiaries', 'hc.stat_beneficiaries', 'number', '(SELECT COUNT(*) FROM project_applicants bx WHERE bx.project_id = projects.id AND bx.deleted_at IS NULL)', aggregatable: true),
            new Field('loan_usd', 'search.columns.loan_usd', 'number',
                '(SELECT SUM('.ProjectReportFilters::usdSql('lx').') FROM loans lx WHERE lx.project_id = projects.id AND lx.deleted_at IS NULL AND NOT (lx.currency IN (\'SYP\', \'SP\') AND COALESCE(lx.exchange_rate, 0) <= 1))', aggregatable: true),
            new Field('overdue_installments', 'hc.overdue_installments', 'number', $overdue, money: true),
            ...$this->statisticsAxes($lookup),
            ...$this->applicationFields($lookup),
        ];
    }

    /**
     * Dec 2026 ("shorter sources list"): what the search type "Applications" (ApplicationsSearchDataset, one row per project, applicant
     * and loan) offered and this list lacked, at one row per project. The project's own fields as they are; the loan figures read the
     * project's FIRST loan (as the statistics axes), so a project with one loan has exactly the search type's value:
     *   waiting months = whole months from the request to the loan; sustainability = years (days ÷ 365.25, two decimals) from the loan to
     *   the state date (cancelled, closed) or to today (financed, finished), else none; state changes = rows of the state history.
     * The applicant's age at the request is owner_years; the person details are on the people source.
     *
     * @return list<Field>
     */
    private function applicationFields(\Closure $lookup): array
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $loan = '(SELECT MIN(lw.id) FROM loans lw WHERE lw.project_id = projects.id AND lw.deleted_at IS NULL)';
        $taken = "(SELECT lt.taken_on FROM loans lt WHERE lt.id = {$loan})";
        $closed = "'".implode("', '", ApplicationSearch::CLOSED)."'";
        $funded = "'".implode("', '", ApplicationSearch::FUNDED)."'";
        $end = "(CASE WHEN st.name_en IN ({$closed}) THEN cs.changed_on WHEN st.name_en IN ({$funded}) THEN CURRENT_DATE END)";
        $days = $sqlite ? "(julianday({$end}) - julianday({$taken}))" : "DATEDIFF({$end}, {$taken})";

        return [
            new Field('career', 'search.columns.career', 'lookup', 'projects.career_id', groupable: true, options: $lookup(Career::class)),
            new Field('speciality', 'search.columns.speciality', 'text', 'projects.speciality'),
            new Field('donor_group', 'search.f.donor_group', 'lookup', 'projects.donor_group_id', groupable: true, options: $lookup(DonorGroup::class)),
            new Field('project_street', 'search.columns.project_street', 'lookup', 'projects.street_id', groupable: true, options: $lookup(Street::class)),
            new Field('project_place', 'search.columns.project_place', 'text', 'projects.place_address'),
            new Field('state_count', 'search.columns.state_count', 'number',
                '(SELECT COUNT(*) FROM project_state_history sh WHERE sh.project_id = projects.id AND sh.deleted_at IS NULL)', aggregatable: true),
            new Field('waiting_months', 'search.columns.waiting_months', 'number',
                "(CASE WHEN projects.request_date IS NOT NULL AND {$taken} IS NOT NULL THEN ".self::wholeMonthsSql('projects.request_date', $taken).' END)', aggregatable: true),
            new Field('sustainability_years', 'data.field_sustainability_years', 'number',
                "(CASE WHEN {$taken} IS NOT NULL AND {$end} IS NOT NULL THEN ROUND({$days} / 365.25, 2) END)", aggregatable: true),
        ];
    }

    /**
     * X4 W2b: the desktop's statistics axes (StatisticsService, M4.17 C) as fields, so the workspace groups, filters and crosses them with
     * exactly the same rules. Each SQL here mirrors StatisticsService::bucket():
     *   - owner axes (parish, sex, marital status, age) read the project's OWNER: its first applicant with the beneficiary role;
     *   - loan axes (fund year, amount in USD, sustainability) read the project's FIRST loan; a project without one has no value;
     *   - age is in whole years between birth and request date, placed in the age_ranges list; amounts become USD at the loan's own rate;
     *   - sustainability is the loan's years until the closing date (canceled, closed) or until today (financed, finished).
     * A value the statistics page calls "not recorded" is NULL here and shows as "not set".
     *
     * @return list<Field>
     */
    private function statisticsAxes(\Closure $lookup): array
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $owner = self::ownerSql();
        $ownerValue = fn (string $column) => "(SELECT ow.{$column} FROM people ow WHERE ow.id = {$owner} AND ow.deleted_at IS NULL)";
        $years = $sqlite
            ? "(CAST(strftime('%Y', projects.request_date) AS INTEGER) - CAST(strftime('%Y', ow.birth_date) AS INTEGER) - (strftime('%m-%d', projects.request_date) < strftime('%m-%d', ow.birth_date)))"
            : 'TIMESTAMPDIFF(YEAR, ow.birth_date, projects.request_date)';
        $ageRange = "(SELECT (SELECT ar.id FROM age_ranges ar WHERE {$years} >= ar.min_age AND {$years} < ar.max_age ORDER BY ar.min_age LIMIT 1)"
            ." FROM people ow WHERE ow.id = {$owner} AND ow.deleted_at IS NULL AND ow.birth_date IS NOT NULL AND projects.request_date IS NOT NULL)";

        $loan = '(SELECT MIN(lf.id) FROM loans lf WHERE lf.project_id = projects.id AND lf.deleted_at IS NULL)';
        $usd = "CASE WHEN lu.currency = 'USD' THEN ROUND(lu.amount, 2) WHEN lu.currency IN ('SYP', 'SP') AND lu.exchange_rate > 0 THEN ROUND(lu.amount / lu.exchange_rate, 2) END";
        $amountBands = "(SELECT CASE WHEN ({$usd}) IS NULL THEN 'norate' WHEN ({$usd}) <= 0 THEN 'zero'"
            ." WHEN ({$usd}) <= 1000 THEN 'a0' WHEN ({$usd}) <= 2000 THEN 'a1' WHEN ({$usd}) <= 3000 THEN 'a2' WHEN ({$usd}) <= 4000 THEN 'a3'"
            ." WHEN ({$usd}) <= 5000 THEN 'a4' WHEN ({$usd}) <= 6000 THEN 'a5' ELSE 'over' END FROM loans lu WHERE lu.id = {$loan})";
        $end = "CASE WHEN st.name_en IN ('Canceled', 'Cancelled', 'Closed') THEN cs.changed_on WHEN st.name_en IN ('Financed', 'Finished') THEN CURRENT_DATE END";
        $days = $sqlite ? "(julianday(date({$end})) - julianday(date(ls.taken_on)))" : "DATEDIFF({$end}, ls.taken_on)";
        $yrs = "ROUND({$days} / 365.25, 2)";
        $sustainability = "(SELECT CASE WHEN ({$end}) IS NULL THEN NULL WHEN {$yrs} >= 0 AND {$yrs} < 1 THEN 'y0' WHEN {$yrs} >= 1 AND {$yrs} < 2 THEN 'y1'"
            ." WHEN {$yrs} >= 2 AND {$yrs} < 3 THEN 'y2' WHEN {$yrs} >= 3 AND {$yrs} < 4 THEN 'y3' WHEN {$yrs} >= 4 AND {$yrs} < 5 THEN 'y4' ELSE 'ymore' END"
            ." FROM loans ls WHERE ls.id = {$loan} AND ls.taken_on IS NOT NULL)";
        $partnership = 'CASE WHEN COALESCE(projects.partnership, 0) < 1 THEN 1 ELSE projects.partnership END';
        $partnership = $sqlite ? "CAST({$partnership} AS TEXT)" : $partnership; // its values are the option keys, compared as text
        $funded = "CASE WHEN st.name_en IN ('".implode("', '", StatisticsService::FUNDED)."') THEN 'funded' ELSE 'not_funded' END";

        return [
            new Field('funded', 'statistics.series.funded', 'enum', $funded, groupable: true,
                options: fn () => ['funded' => __('statistics.series.funded'), 'not_funded' => __('data.not_funded')]),
            new Field('subtype', 'statistics.axes.subtype', 'lookup', 'projects.project_subtype_id', groupable: true, options: $lookup(ProjectSubtype::class)),
            new Field('category', 'statistics.axes.category', 'lookup', 'projects.project_category_id', groupable: true, options: $lookup(ProjectCategory::class)),
            new Field('subcategory', 'statistics.axes.subcategory', 'lookup', 'projects.project_subcategory_id', groupable: true, options: $lookup(ProjectSubcategory::class)),
            new Field('partnership', 'statistics.axes.partnership', 'enum', $partnership, groupable: true,
                options: fn () => collect(range(1, 10))->mapWithKeys(fn ($n) => [(string) $n => $n === 1 ? __('statistics.individual') : __('statistics.partners', ['count' => $n])])->all()),
            new Field('owner_parish', 'statistics.axes.parish', 'lookup', $ownerValue('parish_id'), groupable: true, options: $lookup(Parish::class)),
            new Field('owner_sex', 'data.owner_sex', 'enum', $ownerValue('sex'), groupable: true,
                options: fn () => ['male' => __('hc.sex_male'), 'female' => __('hc.sex_female')]),
            new Field('owner_marital', 'statistics.axes.marital', 'lookup', $ownerValue('marital_status_id'), groupable: true, options: $lookup(MaritalStatus::class)),
            new Field('owner_age', 'statistics.axes.age', 'lookup', $ageRange, groupable: true,
                options: fn () => DB::table('age_ranges')->orderBy('min_age')->get(['id', 'name_ar', 'name_en'])
                    ->mapWithKeys(fn ($r) => [$r->id => app()->isLocale('en') && $r->name_en ? $r->name_en : $r->name_ar])->all()),
            // X6.3 R3a: the owner's age in whole years at the request date (the same rule as owner_age), for a report's own age bands.
            new Field('owner_years', 'report_builder.field_owner_years', 'number',
                "(SELECT CAST({$years} AS ".($sqlite ? 'INTEGER' : 'SIGNED').") FROM people ow WHERE ow.id = {$owner} AND ow.deleted_at IS NULL"
                .' AND ow.birth_date IS NOT NULL AND projects.request_date IS NOT NULL)'),
            // X6.3 R1: the owner's education (their own household row, else their latest education record, as the family page reads it),
            // whether they work (the application's "do you work", project_applicants.has_work of the owner's row) and their home type
            // (people.home_ownership_id, the person form's "home type", a lookup of asset_types).
            new Field('owner_education', 'report_builder.field_owner_education', 'lookup',
                "COALESCE((SELECT ofm.education_level_id FROM family_members ofm WHERE ofm.person_id = {$owner} AND ofm.deleted_at IS NULL AND "
                .Households::keySql('ofm').' = ofm.person_id ORDER BY ofm.id LIMIT 1),'
                ." (SELECT oe.education_level_id FROM person_educations oe WHERE oe.person_id = {$owner} AND oe.deleted_at IS NULL ORDER BY oe.id DESC LIMIT 1))",
                groupable: true, options: $lookup(EducationLevel::class)),
            // X6.3: the type of the owner's education (secondary, institute, university, ...): the specialty of their own household row,
            // else of their latest education record, as the desktop's education search reads it.
            new Field('owner_education_type', 'report_builder.field_owner_education_type', 'lookup',
                'COALESCE((SELECT ots.education_type_id FROM family_members otm JOIN education_specialties ots ON ots.id = otm.education_specialty_id'
                ." WHERE otm.person_id = {$owner} AND otm.deleted_at IS NULL AND ".Households::keySql('otm').' = otm.person_id ORDER BY otm.id LIMIT 1),'
                .' (SELECT oes.education_type_id FROM person_educations ote JOIN education_specialties oes ON oes.id = ote.education_specialty_id'
                ." WHERE ote.person_id = {$owner} AND ote.deleted_at IS NULL ORDER BY ote.id DESC LIMIT 1))",
                groupable: true, options: $lookup(EducationType::class)),
            new Field('owner_works', 'report_builder.field_owner_works', 'bool',
                '(SELECT ohw.has_work FROM project_applicants ohw WHERE ohw.id = '.self::ownerApplicantSql().')', groupable: true),
            new Field('owner_home', 'report_builder.field_owner_home', 'lookup', $ownerValue('home_ownership_id'), groupable: true,
                options: $lookup(AssetType::class)),
            new Field('fund_date', 'statistics.axes.fund_year', 'date', "(SELECT ly.taken_on FROM loans ly WHERE ly.id = {$loan})", groupable: true),
            new Field('fund_amount', 'statistics.axes.fund_amount', 'enum', $amountBands, groupable: true, options: fn () => [
                'norate' => __('statistics.no_rate'), 'zero' => __('statistics.zero_or_less'),
                'a0' => '1 - 1000', 'a1' => '1001 - 2000', 'a2' => '2001 - 3000', 'a3' => '3001 - 4000', 'a4' => '4001 - 5000', 'a5' => '5001 - 6000',
                'over' => __('statistics.over', ['value' => 6000]),
            ]),
            new Field('sustainability', 'statistics.axes.sustainability', 'enum', $sustainability, groupable: true, options: fn () => [
                'y0' => __('statistics.under', ['value' => 1]), 'y1' => '1 - 2', 'y2' => '2 - 3', 'y3' => '3 - 4', 'y4' => '4 - 5', 'ymore' => __('statistics.over', ['value' => 5]),
            ]),
        ];
    }

    /** The project's owner application row: its first applicant with the beneficiary role (StatisticsService's owner). */
    private static function ownerApplicantSql(): string
    {
        $role = ProjectReportFilters::BENEFICIARY_ROLE; // a constant of ours

        return "(SELECT MIN(ob.id) FROM project_applicants ob WHERE ob.project_id = projects.id AND ob.deleted_at IS NULL AND ob.role = '{$role}')";
    }

    /** The project's owner person id. */
    private static function ownerSql(): string
    {
        return '(SELECT oa.person_id FROM project_applicants oa WHERE oa.id = '.self::ownerApplicantSql().')';
    }

    /** X6.3: the owner's age in whole years today (the report date), for age bands with the basis "report". */
    public function reportDateSql(string $key): ?string
    {
        if ($key !== 'owner_years') {
            return null;
        }
        $sqlite = DB::getDriverName() === 'sqlite';
        $years = $sqlite
            ? "(CAST(strftime('%Y', 'now') AS INTEGER) - CAST(strftime('%Y', ow.birth_date) AS INTEGER) - (strftime('%m-%d', 'now') < strftime('%m-%d', ow.birth_date)))"
            : 'TIMESTAMPDIFF(YEAR, ow.birth_date, CURDATE())';

        return "(SELECT CAST({$years} AS ".($sqlite ? 'INTEGER' : 'SIGNED').') FROM people ow WHERE ow.id = '.self::ownerSql().' AND ow.deleted_at IS NULL AND ow.birth_date IS NOT NULL)';
    }

    /** The owner, else (no applicant with the beneficiary role) the first applicant: a project counts its beneficiary once. */
    public function personKey(): ?string
    {
        return 'COALESCE('.self::ownerSql().', p.id)';
    }

    public function familyKey(): ?string
    {
        return self::householdOfPersonSql((string) $this->personKey());
    }

    public function defaultColumns(): array
    {
        return ['number', 'beneficiary', 'name', 'city', 'stage', 'state', 'request_date', 'requested_amount'];
    }

    /** Newest requests first, as the list always opened. */
    protected function defaultOrder(Builder $query): void
    {
        $query->orderByDesc('projects.request_date')->orderBy('c.code')->orderByDesc('projects.project_number');
    }

    protected function rowSelect(): array
    {
        return ['projects.id as id'];
    }

    public function cityColumn(): string
    {
        return 'projects.city_id';
    }

    public function projectColumn(): ?string
    {
        return 'projects.id';
    }

    /**
     * Terms (see SearchTerms) are OR'ed. A term that is a project number (DAM-1001, DAM 1001 or 1001) matches
     * that number (in that city when the code is given) or, when bare, a national number written exactly so;
     * a long run of digits is a national number; any other term needs every word in the project's name, the
     * beneficiary's name (Arabic letters folded) or the national number.
     */
    public function search(Builder $query, string $text): Builder
    {
        $terms = SearchTerms::split($text);
        if ($terms === []) {
            return $query;
        }

        $bare = [];
        $coded = [];
        $nationals = [];
        $texts = [];
        foreach ($terms as $term) {
            $number = ctype_digit($term) && strlen($term) > 10 ? null : ProjectNumberAllocator::parse($term);
            if ($number !== null) {
                [$code, $value] = $number;
                if ($code === null) {
                    $bare[] = $value;
                    $nationals[] = $term;
                } else {
                    $coded[$code][] = $value;
                }
            } elseif (ctype_digit($term)) {
                $nationals[] = $term;
            } else {
                $texts[] = $term;
            }
        }

        $number_column = DB::raw($this->contact('p.national_number'));

        return $query->where(function (Builder $any) use ($bare, $coded, $nationals, $texts, $number_column) {
            if ($bare !== []) {
                $any->orWhereIn('projects.project_number', array_values(array_unique($bare)));
            }
            foreach ($coded as $code => $numbers) {
                $any->orWhere(fn (Builder $q) => $q->where('c.code', $code)->whereIn('projects.project_number', array_values(array_unique($numbers))));
            }
            foreach ($nationals as $national) {
                $any->orWhere($number_column, strlen($national) > 10 ? 'like' : '=', strlen($national) > 10 ? ArabicSearch::like($national) : $national);
            }
            foreach ($texts as $term) {
                $any->orWhere(function (Builder $all) use ($term, $number_column) {
                    foreach (SearchTerms::words($term) as $word) {
                        $all->where(function (Builder $q) use ($word, $number_column) {
                            foreach (['projects.name', 'p.first_name', 'p.father_name', 'p.last_name'] as $column) {
                                ArabicSearch::orWhereLike($q, $column, $word);
                            }
                            $q->orWhere($number_column, 'like', ArabicSearch::like($word));
                        });
                    }
                });
            }
        });
    }
}
