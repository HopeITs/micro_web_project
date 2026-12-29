<?php

namespace App\Support\Datasets;

use App\Models\AssetType;
use App\Models\City;
use App\Models\EducationLevel;
use App\Models\MaritalStatus;
use App\Models\Parish;
use App\Models\Person;
use App\Models\Priest;
use App\Models\ProjectState;
use App\Models\Street;
use App\Services\People\Households;
use App\Services\People\PeopleService;
use App\Services\ProjectNumberAllocator;
use App\Support\ArabicSearch;
use App\Support\CityContext;
use App\Support\ProjectStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * People of the permitted cities with their family book, project count and latest education (the people list).
 * Aliases on the base query: people, c (city), fm/f (the person's own household row — the one they head, else their first — and its
 * book, see Households), pa (project count), le/pe (latest education row).
 * Names, national number, mobile and family book number are sensitive (visible on screen today, so exportable but logged as sensitive).
 */
final class PeopleDataset extends Dataset
{
    public function key(): string
    {
        return 'people';
    }

    public function viewCapabilities(): array
    {
        return ['people.view'];
    }

    public function listRoute(): ?string
    {
        return 'people.index';
    }

    public function listParams(): array
    {
        return ['city' => ['city', true]];
    }

    /** fm, f and pe on their ids; own, pa and le on the person they are grouped by. */
    protected function optionalJoins(): array
    {
        return ['own', 'fm', 'f', 'pa', 'le', 'pe'];
    }

    public function query(): Builder
    {
        $own = DB::table('family_members as x')->whereNull('x.deleted_at')->groupBy('x.person_id')
            ->selectRaw('x.person_id, COALESCE(MIN(CASE WHEN '.Households::keySql('x').' = x.person_id THEN x.id END), MIN(x.id)) as member_id');
        $projects = DB::table('project_applicants')->whereNull('deleted_at')->selectRaw('person_id, COUNT(*) as n')->groupBy('person_id');
        $latestEducation = DB::table('person_educations')->whereNull('deleted_at')->selectRaw('person_id, MAX(id) as education_id')->groupBy('person_id');

        // Person::query() carries CityScope (and the soft-delete scope): the permitted cities apply before any filter.
        return Person::query()
            ->join('cities as c', 'c.id', '=', 'people.city_id')
            ->leftJoinSub($own, 'own', 'own.person_id', '=', 'people.id')->leftJoin('family_members as fm', 'fm.id', '=', 'own.member_id')->leftJoin('families as f', 'f.id', '=', 'fm.family_id')
            ->leftJoinSub($projects, 'pa', 'pa.person_id', '=', 'people.id')
            ->leftJoinSub($latestEducation, 'le', 'le.person_id', '=', 'people.id')->leftJoin('person_educations as pe', 'pe.id', '=', 'le.education_id');
    }

    /** X5.7: the person of the row, for "has / has not" (projects, family members, illnesses, losses). */
    public function relationPerson(): ?string
    {
        return 'people.id';
    }

    public function projectLink(): string
    {
        return 'person';
    }

    /** The applicants of the projects and the members of the households they head. */
    public function narrowToProjects(Builder $query, QueryBuilder $projectIds): void
    {
        $applicants = DB::table('project_applicants as sa')->whereNull('sa.deleted_at')->whereIn('sa.project_id', $projectIds)->select('sa.person_id');
        $members = DB::table('family_members as sm')->whereNull('sm.deleted_at')->whereIn(DB::raw(Households::keySql('sm')), $applicants)->select('sm.person_id');
        $query->where(fn (Builder $any) => $any->whereIn('people.id', $applicants)->orWhereIn('people.id', $members));
    }

    protected function define(): array
    {
        $en = fn () => app()->getLocale() === 'en';
        $lookup = fn (string $model) => fn () => $model::query()->ordered()->get(['id', 'name_ar', 'name_en'])
            ->mapWithKeys(fn ($row) => [$row->id => $row->label()])->all();
        // Numeric expressions carry an integer type so a value typed as text compares as a number on every database.
        $sqlite = DB::getDriverName() === 'sqlite';
        $int = $sqlite ? 'INTEGER' : 'SIGNED';
        $age = $sqlite ? "(julianday('now') - julianday(people.birth_date)) / 365.25" : 'TIMESTAMPDIFF(YEAR, people.birth_date, CURDATE())';
        $year = $sqlite ? "CAST(strftime('%Y', people.birth_date) AS INTEGER)" : 'YEAR(people.birth_date)';
        // Related values as correlated scalar subqueries (one value per person, no GROUP BY); the latest project is the highest project id the person applied to.
        $latest = '(SELECT pr.id FROM project_applicants la JOIN projects pr ON pr.id = la.project_id WHERE la.person_id = people.id AND la.deleted_at IS NULL AND pr.deleted_at IS NULL ORDER BY pr.id DESC LIMIT 1)';
        $latestState = "(SELECT h.project_state_id FROM project_state_history h WHERE h.project_id = {$latest} AND h.is_current = 1 AND h.deleted_at IS NULL LIMIT 1)";
        // The household's members only: households sharing a book number are counted apart.
        $familySize = '(SELECT COUNT(*) FROM family_members fs JOIN people ps ON ps.id = fs.person_id WHERE fs.family_id = fm.family_id AND fs.deleted_at IS NULL AND ps.deleted_at IS NULL AND '
            .Households::keySql('fs').' = '.Households::keySql('fm').')';

        return [
            new Field('name', 'people.name', 'text', 'people.first_name', filterable: false, sensitive: true,
                searchColumns: ['people.first_name', 'people.father_name', 'people.last_name'],
                with: ['row_father_name' => 'people.father_name', 'row_last_name' => 'people.last_name'],
                cell: fn (object $row) => [
                    'text' => PeopleService::fullName((object) ['first_name' => $row->col_name, 'father_name' => $row->row_father_name, 'last_name' => $row->row_last_name]),
                    'href' => route('people.show', ['locale' => app()->getLocale(), 'person' => $row->id]), 'ltr' => false,
                ]),
            new Field('national_number', 'people.fields.national_number', 'text', 'people.national_number', filterable: false, sortable: false, sensitive: true, cell: fn () => ['ltr' => true], contact: true),
            new Field('mobile', 'people.fields.mobile', 'text', 'people.mobile', filterable: false, sortable: false, sensitive: true, searchColumns: ['people.mobile', 'people.mobile_2'], cell: fn () => ['ltr' => true], contact: true),
            // Opens the family page on the person's household.
            new Field('family_number', 'people.family_number', 'text', 'f.family_number', filterable: false, sortable: false, sensitive: true,
                with: ['row_family_id' => 'fm.family_id', 'row_head_id' => Households::keySql('fm')],
                cell: fn (object $row) => ['ltr' => true, 'href' => $row->row_family_id === null ? null : self::familyUrl($row)]),
            new Field('family_role', 'families.role_column', 'text', '(SELECT rl.name_ar FROM relations rl WHERE rl.id = fm.relation_id)', filterable: false, sortable: false,
                with: ['row_family_id' => 'fm.family_id', 'row_head_id' => Households::keySql('fm'),
                    'row_role_en' => '(SELECT rl2.name_en FROM relations rl2 WHERE rl2.id = fm.relation_id)'],
                cell: function (object $row) {
                    if ($row->row_family_id === null) {
                        return [];
                    }
                    $relation = app()->getLocale() === 'en' && $row->row_role_en ? $row->row_role_en : $row->col_family_role;
                    $text = (int) $row->row_head_id === (int) $row->id ? __('families.head') : (string) ($relation ?? __('families.no_relation'));

                    return ['text' => $text, 'export' => $text, 'href' => self::familyUrl($row), 'ltr' => false];
                }),
            new Field('city', 'hc.city', 'lookup', 'people.city_id', groupable: true, options: function () use ($en) {
                $context = app(CityContext::class);
                $query = City::query()->orderBy('id');
                if ($context->active()) {
                    $query->whereIn('id', $context->cityIds());
                }

                return $query->get(['id', 'name_ar', 'name_en'])->mapWithKeys(fn ($c) => [$c->id => $en() ? $c->name_en : $c->name_ar])->all();
            }),
            new Field('sex', 'hc.person_sex', 'enum', 'people.sex', groupable: true,
                options: fn () => ['male' => __('hc.sex_male'), 'female' => __('hc.sex_female')]),
            new Field('age', 'hc.age', 'number', "CAST({$age} AS {$int})"),
            new Field('birth_date', 'hc.birth_date', 'date', 'people.birth_date'),
            new Field('marital_status', 'hc.marital_status', 'lookup', 'people.marital_status_id', groupable: true, options: $lookup(MaritalStatus::class)),
            new Field('education', 'hc.education_level', 'lookup', 'pe.education_level_id', groupable: true, options: $lookup(EducationLevel::class)),
            // X6.3 R1: the person form's "home type" (people.home_ownership_id, a lookup of asset_types).
            new Field('home_ownership', 'people.fields.home_ownership_id', 'lookup', 'people.home_ownership_id', groupable: true, options: $lookup(AssetType::class)),
            new Field('has_projects', 'people.projects_filter', 'enum', "CASE WHEN pa.n IS NULL THEN 'without' ELSE 'with' END", groupable: true,
                options: fn () => ['with' => __('people.with_projects'), 'without' => __('people.without_projects')]),
            new Field('projects_count', 'people.projects', 'number', "CAST(COALESCE(pa.n, 0) AS {$int})", aggregatable: true,
                cell: fn (object $row) => ['text' => (string) (int) $row->col_projects_count, 'export' => (string) (int) $row->col_projects_count,
                    'badge' => (int) $row->col_projects_count > 0, 'tone' => 'brand', 'ltr' => false]),
            new Field('registered', 'hc.registered_on', 'date', 'people.created_at'),
            new Field('birth_year', 'people.birth_year', 'number', $year, filterable: false,
                cell: fn (object $row) => ['text' => (string) ($row->col_birth_year ?? ''), 'export' => $row->col_birth_year === null ? null : (string) $row->col_birth_year, 'ltr' => false]),
            new Field('family_size', 'people.family_size', 'number', $familySize, filterable: false),
            new Field('latest_project', 'people.latest_project', 'number', "(SELECT project_number FROM projects WHERE id = {$latest})", filterable: false,
                with: ['row_city_code' => "(SELECT c2.code FROM projects p2 JOIN cities c2 ON c2.id = p2.city_id WHERE p2.id = {$latest})"],
                cell: fn (object $row) => $row->col_latest_project === null ? [] : [
                    'text' => ProjectNumberAllocator::display((string) $row->row_city_code, (int) $row->col_latest_project), 'ltr' => false, 'class' => 'hc-pnum']),
            new Field('latest_state', 'people.latest_state', 'lookup', $latestState, filterable: false, sortable: false, options: $lookup(ProjectState::class),
                with: ['row_state_en' => "(SELECT st2.name_en FROM project_states st2 WHERE st2.id = {$latestState})"],
                cell: fn (object $row) => $row->col_latest_state === null ? [] : ['badge' => true, 'tone' => ProjectStatus::tone($row->row_state_en), 'icon' => ProjectStatus::icon($row->row_state_en)]),
            // Dec 2026 ("shorter sources list"): the person details the search type "Applications" offered per applicant, here per person.
            // The second mobile follows the national number and mobile rule (contact: people.manage in the person's city).
            new Field('mobile2', 'search.columns.mobile2', 'text', 'people.mobile_2', filterable: false, sortable: false, sensitive: true, cell: fn () => ['ltr' => true], contact: true),
            new Field('mother', 'search.columns.mother', 'text', 'people.mother_name', sortable: false, sensitive: true),
            new Field('parish', 'search.columns.parish', 'lookup', 'people.parish_id', groupable: true, options: $lookup(Parish::class)),
            new Field('priest1', 'search.columns.priest1', 'lookup', 'people.priest_id', groupable: true, options: $lookup(Priest::class)),
            new Field('priest2', 'search.columns.priest2', 'lookup', 'people.second_priest_id', groupable: true, options: $lookup(Priest::class)),
            new Field('home_street', 'search.columns.home_street', 'lookup', 'people.street_id', groupable: true, options: $lookup(Street::class)),
            new Field('registration', 'search.columns.registration', 'text', 'people.registration_place'),
            new Field('military', 'search.columns.military', 'text', 'people.military_service'),
            new Field('military_war', 'search.columns.military_war', 'bool', 'people.military_in_war', groupable: true,
                options: fn () => ['1' => __('search.yes'), '0' => __('search.no')]),
            new Field('discharge_date', 'search.columns.discharge_date', 'date', 'people.military_service_date'),
        ];
    }

    public function personKey(): ?string
    {
        return 'people.id';
    }

    /** The person's own household row (the one they head, else their first), else a household of their own. */
    public function familyKey(): ?string
    {
        $own = DB::getDriverName() === 'sqlite' ? "('p' || people.id)" : "CONCAT('p', people.id)";

        return '(CASE WHEN fm.id IS NULL THEN '.$own.' ELSE '.self::householdOfRowSql('fm').' END)';
    }

    private static function familyUrl(object $row): string
    {
        return route('families.show', ['locale' => app()->getLocale(), 'family' => $row->row_family_id]).'#h-'.(int) $row->row_head_id;
    }

    public function defaultColumns(): array
    {
        return ['name', 'national_number', 'birth_year', 'mobile', 'family_number', 'city', 'projects_count'];
    }

    /** By name, as the list always opened. */
    protected function defaultOrder(Builder $query): void
    {
        $query->orderBy('people.first_name')->orderBy('people.last_name');
    }

    protected function rowSelect(): array
    {
        return ['people.id as id'];
    }

    /**
     * Terms (see SearchTerms) are OR'ed. A term of digits, spaces, "+" and "-" (at least three digits) matches the national number
     * (without its leading zeros), either mobile or the family book number; any other term needs every word in a name part
     * (Arabic letters folded), the English full name or the family book number.
     */
    public function search(Builder $query, string $text): Builder
    {
        $terms = SearchTerms::split($text);
        if ($terms === []) {
            return $query;
        }

        [$national, $mobile, $mobile2] = array_map(fn (string $c) => DB::raw($this->contact($c)), ['people.national_number', 'people.mobile', 'people.mobile_2']);

        return $query->where(function (Builder $any) use ($terms, $national, $mobile, $mobile2) {
            foreach ($terms as $term) {
                $digits = preg_replace('/\D/', '', $term);
                if ($digits !== '' && strlen($digits) >= 3 && preg_match('/^[\d\s+\-]+$/', $term) === 1) {
                    $any->orWhere(fn (Builder $q) => $q->where($national, 'like', '%'.ltrim($digits, '0').'%')
                        ->orWhere($mobile, 'like', '%'.$digits.'%')->orWhere($mobile2, 'like', '%'.$digits.'%')
                        ->orWhere('f.family_number', 'like', '%'.$digits.'%'));

                    continue;
                }
                $any->orWhere(function (Builder $all) use ($term) {
                    foreach (SearchTerms::words($term) as $word) {
                        $like = ArabicSearch::like($word);
                        $all->where(function (Builder $q) use ($word, $like) {
                            foreach (['people.first_name', 'people.father_name', 'people.last_name'] as $column) {
                                ArabicSearch::orWhereLike($q, $column, $word);
                            }
                            $q->orWhere('people.full_name_en', 'like', $like)->orWhere('f.family_number', 'like', $like);
                        });
                    }
                });
            }
        });
    }
}
