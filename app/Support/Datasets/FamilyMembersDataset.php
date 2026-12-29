<?php

namespace App\Support\Datasets;

use App\Models\City;
use App\Models\EducationLevel;
use App\Models\EducationType;
use App\Models\FamilyMember;
use App\Models\PersonState;
use App\Models\Relation;
use App\Models\WorkType;
use App\Services\People\Households;
use App\Services\People\PeopleService;
use App\Support\ArabicSearch;
use App\Support\CityContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * X4 W2: every family member, one row each, with their household (family book number and head) — the source of "all families" in the
 * data workspace and its full export. A household is the desktop's family: the rows of one book that share a provider (see Households).
 * Aliases on the base query: family_members, p (the member), f (the book), c (city), hp (the household head, when known).
 * Names, national number, mobile and book number are sensitive (exportable as on the people list, and logged as sensitive).
 */
final class FamilyMembersDataset extends Dataset
{
    public function key(): string
    {
        return 'family_members';
    }

    public function viewCapabilities(): array
    {
        return ['people.view'];
    }

    public function listRoute(): ?string
    {
        return 'families.index';
    }

    /** hp on its id. */
    protected function optionalJoins(): array
    {
        return ['hp'];
    }

    public function query(): Builder
    {
        // FamilyMember::query() carries CityScope and the soft-delete scope: the permitted cities apply before any filter.
        return FamilyMember::query()
            ->join('people as p', fn ($j) => $j->on('p.id', '=', 'family_members.person_id')->whereNull('p.deleted_at'))
            ->join('families as f', fn ($j) => $j->on('f.id', '=', 'family_members.family_id')->whereNull('f.deleted_at'))
            ->join('cities as c', 'c.id', '=', 'family_members.city_id')
            ->leftJoin('people as hp', 'hp.id', '=', DB::raw(Households::keySql('family_members')));
    }

    /** X5.7: the person of the row, for "has / has not" (projects, family members, illnesses, losses). */
    public function relationPerson(): ?string
    {
        return 'family_members.person_id';
    }

    public function projectLink(): string
    {
        return 'person';
    }

    /** The households headed by an applicant of the projects. */
    public function narrowToProjects(Builder $query, QueryBuilder $projectIds): void
    {
        $applicants = DB::table('project_applicants as sa')->whereNull('sa.deleted_at')->whereIn('sa.project_id', $projectIds)->select('sa.person_id');
        $query->whereIn(DB::raw(Households::keySql('family_members')), $applicants);
    }

    protected function define(): array
    {
        $en = fn () => app()->getLocale() === 'en';
        $lookup = fn (string $model) => fn () => $model::query()->ordered()->get(['id', 'name_ar', 'name_en'])
            ->mapWithKeys(fn ($row) => [$row->id => $row->label()])->all();
        $sqlite = DB::getDriverName() === 'sqlite';
        $int = $sqlite ? 'INTEGER' : 'SIGNED';
        $age = $sqlite ? "(julianday('now') - julianday(p.birth_date)) / 365.25" : 'TIMESTAMPDIFF(YEAR, p.birth_date, CURDATE())';
        $head = Households::keySql('family_members');
        $isBeneficiary = 'EXISTS (SELECT 1 FROM project_applicants ba WHERE ba.person_id = family_members.person_id AND ba.deleted_at IS NULL)';
        $householdProjects = "(SELECT COUNT(DISTINCT hpa.project_id) FROM project_applicants hpa WHERE hpa.person_id = {$head} AND hpa.deleted_at IS NULL)";
        $householdSize = '(SELECT COUNT(*) FROM family_members hs JOIN people hsp ON hsp.id = hs.person_id WHERE hs.family_id = family_members.family_id '
            .'AND hs.deleted_at IS NULL AND hsp.deleted_at IS NULL AND '.Households::keySql('hs')." = {$head})";
        $name = fn (string $alias, string $key) => new Field($key, $key === 'member' ? 'families.member' : 'families.head', 'text', "{$alias}.first_name", filterable: false, sensitive: true,
            searchColumns: ["{$alias}.first_name", "{$alias}.father_name", "{$alias}.last_name"],
            with: ["row_{$key}_father" => "{$alias}.father_name", "row_{$key}_last" => "{$alias}.last_name", "row_{$key}_id" => "{$alias}.id"],
            cell: function (object $row) use ($key) {
                $id = $row->{"row_{$key}_id"};
                if ($id === null) {
                    return ['text' => __('families.no_head'), 'export' => ''];
                }
                $text = PeopleService::fullName((object) ['first_name' => $row->{"col_{$key}"}, 'father_name' => $row->{"row_{$key}_father"}, 'last_name' => $row->{"row_{$key}_last"}]);

                return ['text' => $text, 'export' => $text, 'href' => route('people.show', ['locale' => app()->getLocale(), 'person' => $id]), 'ltr' => false];
            });

        return [
            new Field('family_number', 'people.family_number', 'text', 'f.family_number', sensitive: true,
                with: ['row_family_id' => 'family_members.family_id', 'row_head_key' => $head],
                cell: fn (object $row) => ['ltr' => true, 'href' => route('families.show', ['locale' => app()->getLocale(), 'family' => $row->row_family_id]).'#h-'.(int) $row->row_head_key]),
            $name('hp', 'head'),
            $name('p', 'member'),
            new Field('relation', 'families.role_column', 'lookup', 'family_members.relation_id', groupable: true, options: $lookup(Relation::class)),
            new Field('city', 'hc.city', 'lookup', 'family_members.city_id', groupable: true, options: function () use ($en) {
                $context = app(CityContext::class);
                $query = City::query()->orderBy('id');
                if ($context->active()) {
                    $query->whereIn('id', $context->cityIds());
                }

                return $query->get(['id', 'name_ar', 'name_en'])->mapWithKeys(fn ($c) => [$c->id => $en() ? $c->name_en : $c->name_ar])->all();
            }),
            new Field('sex', 'hc.person_sex', 'enum', 'p.sex', groupable: true, options: fn () => ['male' => __('hc.sex_male'), 'female' => __('hc.sex_female')]),
            new Field('birth_date', 'hc.birth_date', 'date', 'p.birth_date'),
            new Field('age', 'hc.age', 'number', "CAST({$age} AS {$int})", aggregatable: true),
            new Field('education', 'hc.education_level', 'lookup', 'family_members.education_level_id', groupable: true, options: $lookup(EducationLevel::class)),
            // X6.3: the type of the member's education (the specialty of their household row, else of their latest education record).
            new Field('education_type', 'report_builder.field_education_type', 'lookup',
                'COALESCE((SELECT fts.education_type_id FROM education_specialties fts WHERE fts.id = family_members.education_specialty_id),'
                .' (SELECT fes.education_type_id FROM person_educations fte JOIN education_specialties fes ON fes.id = fte.education_specialty_id'
                .' WHERE fte.person_id = family_members.person_id AND fte.deleted_at IS NULL ORDER BY fte.id DESC LIMIT 1),'
                // X6.3: no type and the level "Not Educated" (by its English key): the row "not educated" (value 0).
                ." (SELECT 0 FROM education_levels fnl WHERE LOWER(fnl.name_en) = 'not educated' AND fnl.id = COALESCE(family_members.education_level_id,"
                .' (SELECT fnp.education_level_id FROM person_educations fnp WHERE fnp.person_id = family_members.person_id AND fnp.deleted_at IS NULL ORDER BY fnp.id DESC LIMIT 1))))',
                groupable: true, options: fn () => $lookup(EducationType::class)() + [0 => __('report_builder.not_educated')]),
            // X6.3: the member's own current work (their latest work record marked current), by its type; never another person's.
            new Field('work_type', 'report_builder.field_work_type', 'lookup',
                '(SELECT fw.work_type_id FROM person_work_experiences fw WHERE fw.person_id = family_members.person_id AND fw.deleted_at IS NULL'
                ." AND LOWER(fw.status) = 'yes' ORDER BY fw.id DESC LIMIT 1)", groupable: true, options: $lookup(WorkType::class)),
            // X6.3: where the member lives (people.person_state_id, the residence state: resident, travelling, ...), the desktop's
            // "lives with the family" of each member.
            new Field('residence', 'report_builder.field_residence', 'lookup', 'p.person_state_id', groupable: true, options: $lookup(PersonState::class)),
            new Field('works', 'families.works', 'bool', 'family_members.has_work', groupable: true,
                options: fn () => ['1' => __('hc.yes'), '0' => __('hc.no')]),
            new Field('is_beneficiary', 'families.is_beneficiary', 'enum', "CASE WHEN {$isBeneficiary} THEN 'yes' ELSE 'no' END", groupable: true,
                options: fn () => ['yes' => __('hc.yes'), 'no' => __('hc.no')]),
            new Field('household_size', 'people.family_size', 'number', $householdSize, aggregatable: true),
            new Field('household_projects', 'families.household_projects', 'number', $householdProjects, aggregatable: true),
            new Field('national_number', 'people.fields.national_number', 'text', 'p.national_number', filterable: false, sortable: false, sensitive: true, cell: fn () => ['ltr' => true], contact: true),
            new Field('mobile', 'people.fields.mobile', 'text', 'p.mobile', filterable: false, sortable: false, sensitive: true, cell: fn () => ['ltr' => true], contact: true),
            // Dec 2026 ("shorter sources list"): what the search type "Family members" (FamilySearchDataset) offered and this source lacked.
            // Its provider's project and "has a project" are household_projects here (one row per member, not one per project).
            new Field('person_number', 'search.columns.person_number', 'number', 'family_members.person_id', filterable: false,
                cell: fn (object $row) => ['text' => (string) $row->col_person_number, 'href' => route('people.show', ['locale' => app()->getLocale(), 'person' => $row->col_person_number]), 'ltr' => true]),
            new Field('father', 'search.columns.father', 'text', 'p.father_name', sortable: false, sensitive: true),
            new Field('mother', 'search.columns.mother', 'text', 'p.mother_name', sortable: false, sensitive: true),
            new Field('work', 'search.columns.work', 'text', 'family_members.work_name'),
        ];
    }

    public function personKey(): ?string
    {
        return 'family_members.person_id';
    }

    public function familyKey(): ?string
    {
        return self::householdOfRowSql('family_members');
    }

    public function defaultColumns(): array
    {
        return ['family_number', 'head', 'member', 'relation', 'sex', 'age', 'city', 'is_beneficiary'];
    }

    /** By book, then household, then the head first. */
    protected function defaultOrder(Builder $query): void
    {
        $query->orderBy('f.family_number')->orderByRaw(Households::keySql('family_members'))
            ->orderByRaw('CASE WHEN family_members.person_id = '.Households::keySql('family_members').' THEN 0 ELSE 1 END');
    }

    protected function rowSelect(): array
    {
        return ['family_members.id as id'];
    }

    /** A term of digits matches the book number or the national number; any other term needs every word in the member's or the head's name. */
    public function search(Builder $query, string $text): Builder
    {
        $terms = SearchTerms::split($text);
        if ($terms === []) {
            return $query;
        }

        $national = DB::raw($this->contact('p.national_number'));

        return $query->where(function (Builder $any) use ($terms, $national) {
            foreach ($terms as $term) {
                $digits = preg_replace('/\D/', '', $term);
                if ($digits !== '' && strlen($digits) >= 3 && preg_match('/^[\d\s+\-]+$/', $term) === 1) {
                    $any->orWhere(fn (Builder $q) => $q->where('f.family_number', 'like', '%'.$digits.'%')->orWhere($national, 'like', '%'.ltrim($digits, '0').'%'));

                    continue;
                }
                $any->orWhere(function (Builder $all) use ($term) {
                    foreach (SearchTerms::words($term) as $word) {
                        $all->where(function (Builder $q) use ($word) {
                            foreach (['p.first_name', 'p.father_name', 'p.last_name', 'hp.first_name', 'hp.last_name'] as $column) {
                                ArabicSearch::orWhereLike($q, $column, $word);
                            }
                            $q->orWhere('f.family_number', 'like', ArabicSearch::like($word));
                        });
                    }
                });
            }
        });
    }
}
