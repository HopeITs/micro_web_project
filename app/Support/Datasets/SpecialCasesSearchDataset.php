<?php

namespace App\Support\Datasets;

use App\Models\SpecialCase;
use Illuminate\Database\Eloquent\Builder;

/** X4 W2b part 2: "Special cases" (SpecialCaseSearch) as a workspace source, one row per case; aliases w (the recorder's account). */
final class SpecialCasesSearchDataset extends SearchTypeDataset
{
    public function mode(): string
    {
        return 'special-cases';
    }

    /** w on its id. */
    protected function optionalJoins(): array
    {
        return [...parent::optionalJoins(), 'w'];
    }

    public function query(): Builder
    {
        return $this->withProject(SpecialCase::query(), 'special_cases.project_id')
            ->leftJoin('web_accounts as w', 'w.id', '=', 'special_cases.account_id');
    }

    protected function define(): array
    {
        return [
            ...$this->projectFields('special-cases', ['number', 'beneficiary', 'father', 'career', 'category', 'subcategory']),
            new Field('case_date', 'search.columns.case_date', 'date', 'special_cases.case_date', groupable: true),
            new Field('recorder', 'search.columns.recorder', 'text', 'w.username'),
            $this->lookupField('case_type', 'special_cases.special_case_type_id', 'special_case_types'),
            new Field('reason', 'search.columns.reason', 'text', 'special_cases.reason'),
            new Field('description', 'search.columns.description', 'text', 'special_cases.description'),
            new Field('action', 'search.columns.action', 'text', 'special_cases.action'),
            ...$this->projectFields('special-cases', ['city', 'state', 'donor', 'project_type']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['number', 'beneficiary', 'case_date', 'case_type', 'reason', 'action', 'recorder', 'city'];
    }

    protected function rowSelect(): array
    {
        return ['special_cases.id as id'];
    }

    /** Newest case first, as the search page. */
    protected function defaultOrder(Builder $query): void
    {
        $query->orderByDesc('special_cases.case_date')->orderBy('pr.city_id');
    }
}
