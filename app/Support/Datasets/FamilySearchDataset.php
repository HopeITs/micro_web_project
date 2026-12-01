<?php

namespace App\Support\Datasets;

use App\Models\FamilyMember;
use App\Services\ProjectNumberAllocator;
use App\Support\ArabicSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * X4 W2b part 2: "Family members" (FamilySearch) as a workspace source: every person with the family book, relation, residence state, work
 * and the project of the family's provider; as the desktop's left joins, a person with several family links or projects appears once for
 * each. The rows are people: the city is the person's, and a row may have no project.
 * Aliases: family_members, pe (the person), f (the book), ci (the person's city), rl, ps, a (the provider's application), pr (its project).
 */
final class FamilySearchDataset extends SearchTypeDataset
{
    public function mode(): string
    {
        return 'family';
    }

    public function cityColumn(): string
    {
        return 'pe.city_id';
    }

    public function query(): Builder
    {
        return FamilyMember::query()
            ->join('people as pe', fn ($j) => $j->on('pe.id', '=', 'family_members.person_id')->whereNull('pe.deleted_at'))
            ->join('families as f', fn ($j) => $j->on('f.id', '=', 'family_members.family_id')->whereNull('f.deleted_at'))
            ->join('cities as ci', 'ci.id', '=', 'pe.city_id')
            ->leftJoin('project_applicants as a', fn ($j) => $j->on('a.person_id', '=', DB::raw('COALESCE(family_members.provider_person_id, family_members.person_id)'))->whereNull('a.deleted_at'))
            ->leftJoin('projects as pr', fn ($j) => $j->on('pr.id', '=', 'a.project_id')->whereNull('pr.deleted_at'));
    }

    protected function define(): array
    {
        return [
            new Field('person_number', 'search.columns.person_number', 'number', 'pe.id', filterable: false,
                cell: fn (object $row) => ['text' => (string) $row->col_person_number, 'href' => route('people.show', ['locale' => app()->getLocale(), 'person' => $row->col_person_number]), 'ltr' => true]),
            new Field('family_number', 'search.columns.family_number', 'text', 'f.family_number', sensitive: true, sortable: false, cell: fn () => ['ltr' => true]),
            new Field('person', 'search.columns.person', 'text', 'pe.first_name', sortable: false, sensitive: true,
                searchColumns: ['pe.first_name', 'pe.father_name', 'pe.last_name'], with: ['row_pe_last' => 'pe.last_name'],
                cell: fn (object $row) => ['text' => trim($row->col_person.' '.$row->row_pe_last)]),
            new Field('father', 'search.columns.father', 'text', 'pe.father_name', sortable: false, sensitive: true),
            new Field('mother', 'search.columns.mother', 'text', 'pe.mother_name', sortable: false, sensitive: true),
            $this->lookupField('relation', 'family_members.relation_id', 'relations'),
            new Field('national_number', 'search.columns.national_number', 'text', 'pe.national_number', filterable: false, sortable: false, sensitive: true, cell: fn () => ['ltr' => true], contact: true),
            new Field('sex', 'search.columns.sex', 'enum', 'pe.sex', groupable: true, options: fn () => ['male' => __('search.sex.male'), 'female' => __('search.sex.female')]),
            new Field('birth_date', 'search.columns.birth_date', 'date', 'pe.birth_date', groupable: true),
            $this->lookupField('person_state', 'pe.person_state_id', 'person_states'),
            new Field('works', 'search.columns.works', 'bool', 'family_members.has_work', groupable: true, options: fn () => ['1' => __('search.yes'), '0' => __('search.no')]),
            new Field('work', 'search.columns.work', 'text', 'family_members.work_name'),
            new Field('project_number', 'search.columns.project_number', 'number', 'pr.project_number', with: ['row_pn_code' => 'ci.code', 'row_pn_id' => 'pr.id'],
                cell: fn (object $row) => $row->row_pn_id === null ? ['text' => ''] : [
                    'text' => ProjectNumberAllocator::display((string) $row->row_pn_code, (int) $row->col_project_number),
                    'href' => route('projects.show', ['locale' => app()->getLocale(), 'project' => $row->row_pn_id]), 'ltr' => false, 'class' => 'hc-pnum',
                ]),
            new Field('has_project', 'search.columns.has_project', 'enum', "(CASE WHEN pr.id IS NULL THEN 'no' ELSE 'yes' END)", groupable: true,
                options: fn () => ['yes' => __('search.yes'), 'no' => __('search.no')]),
            new Field('city', 'search.columns.city', 'lookup', 'pe.city_id', groupable: true, options: self::names('cities')),
        ];
    }

    /** A person with several family links or projects appears once for each; these count them once. */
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
        return ['person_number', 'family_number', 'person', 'father', 'relation', 'sex', 'birth_date', 'works', 'project_number'];
    }

    protected function rowSelect(): array
    {
        $id = DB::getDriverName() === 'sqlite' ? "family_members.id || '-' || COALESCE(a.id, 0)" : "CONCAT(family_members.id, '-', COALESCE(a.id, 0))";

        return [DB::raw("{$id} as id")];
    }

    protected function defaultOrder(Builder $query): void
    {
        $query->orderBy('pe.city_id')->orderBy('pe.id');
    }

    public function order(Builder $query, QuerySpec $spec): Builder
    {
        return parent::order($query, $spec)->orderBy('a.id');
    }

    /** As the Search page: every word in a name, the national number, the family number or (digits) the person number. */
    public function search(Builder $query, string $text): Builder
    {
        $words = array_slice(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 5);
        $national = DB::raw($this->contact('pe.national_number'));
        foreach ($words as $word) {
            $query->where(function (Builder $n) use ($word, $national) {
                foreach (['pe.first_name', 'pe.last_name', 'pe.father_name', 'pe.mother_name'] as $column) {
                    ArabicSearch::orWhereLike($n, $column, $word);
                }
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word).'%';
                $n->orWhere($national, 'like', $like)->orWhere('f.family_number', 'like', $like);
                ctype_digit($word) && strlen($word) <= 10 && $n->orWhere('pe.id', (int) $word);
            });
        }

        return $query;
    }
}
