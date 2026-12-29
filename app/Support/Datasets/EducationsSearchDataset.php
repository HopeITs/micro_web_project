<?php

namespace App\Support\Datasets;

use App\Models\FamilyMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * X4 W2b part 2: "Educations" (EducationSearch) as a workspace source: every family member with relation and education, under the project
 * of the family's provider. The education is the member's own family row or, for the provider's own row, the provider's person_educations
 * rows (a provider with several rows appears once for each).
 * Aliases: family_members, pe, a (the provider's application), ed, rl, el (level), es (specialty), et (degree), plus the project aliases.
 */
final class EducationsSearchDataset extends SearchTypeDataset
{
    public function mode(): string
    {
        return 'educations';
    }

    /** All on their ids; not ed (a person may hold several certificates). */
    protected function optionalJoins(): array
    {
        return [...parent::optionalJoins(), 'rl', 'el', 'es', 'et'];
    }

    public function query(): Builder
    {
        $query = FamilyMember::query()
            ->join('people as pe', fn ($j) => $j->on('pe.id', '=', 'family_members.person_id')->whereNull('pe.deleted_at'))
            ->join('project_applicants as a', fn ($j) => $j->on('a.person_id', '=', DB::raw('COALESCE(family_members.provider_person_id, family_members.person_id)'))->whereNull('a.deleted_at'))
            ->leftJoin('person_educations as ed', fn ($j) => $j->on('ed.person_id', '=', 'family_members.person_id')->whereNull('ed.deleted_at')
                ->whereRaw('(family_members.provider_person_id IS NULL OR family_members.provider_person_id = family_members.person_id)'))
            ->leftJoin('relations as rl', 'rl.id', '=', 'family_members.relation_id')
            ->leftJoin('education_levels as el', 'el.id', '=', DB::raw('COALESCE(family_members.education_level_id, ed.education_level_id)'))
            ->leftJoin('education_specialties as es', 'es.id', '=', DB::raw('COALESCE(family_members.education_specialty_id, ed.education_specialty_id)'))
            ->leftJoin('education_types as et', 'et.id', '=', 'es.education_type_id');

        return $this->withProject($query, self::applicationProject());
    }

    protected function define(): array
    {
        return [
            ...$this->projectFields('project', ['number']),
            new Field('person', 'search.columns.person', 'text', 'pe.first_name', sortable: false, sensitive: true,
                searchColumns: ['pe.first_name', 'pe.father_name', 'pe.last_name'], with: ['row_pe_last' => 'pe.last_name', 'row_pe_id' => 'pe.id'],
                cell: fn (object $row) => ['text' => trim($row->col_person.' '.$row->row_pe_last), 'href' => route('people.show', ['locale' => app()->getLocale(), 'person' => $row->row_pe_id])]),
            $this->lookupField('relation', 'family_members.relation_id', 'relations'),
            new Field('sex', 'hc.person_sex', 'enum', 'pe.sex', groupable: true, options: fn () => ['male' => __('hc.sex_male'), 'female' => __('hc.sex_female')]),
            $this->lookupField('education_level', 'el.id', 'education_levels'),
            $this->lookupField('degree', 'et.id', 'education_types'),
            $this->lookupField('specialization', 'es.id', 'education_specialties'),
            ...$this->projectFields('project', ['city', 'state', 'career', 'category', 'subcategory', 'donor']),
        ];
    }

    /** A member appears once per education row and application; these count them once. */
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
        return ['number', 'person', 'relation', 'sex', 'education_level', 'degree', 'specialization', 'city'];
    }

    protected function rowSelect(): array
    {
        $id = DB::getDriverName() === 'sqlite'
            ? "family_members.id || '-' || COALESCE(ed.id, 0) || '-' || a.id"
            : "CONCAT(family_members.id, '-', COALESCE(ed.id, 0), '-', a.id)";

        return [DB::raw("{$id} as id")];
    }

    public function order(Builder $query, QuerySpec $spec): Builder
    {
        return parent::order($query, $spec)->orderBy('ed.id')->orderBy('a.id');
    }

    protected function searchColumns(): array
    {
        return ['pe.first_name', 'pe.father_name', 'pe.last_name'];
    }
}
