<?php

namespace App\Support\Datasets;

use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;

/**
 * X4 W2b part 2: "M&E visit dates" (VisitDatesSearch) as a workspace source, one row per project with the first date of its opening visit
 * (kind `*-op`), of each M&E visit 1 to 5 and of its closing visit (kind `*-cl`), plus how many visits it had. A date field can be filtered
 * as "empty" to find the projects still waiting for a visit.
 */
final class VisitDatesSearchDataset extends SearchTypeDataset
{
    protected string $pj = 'projects';

    public function mode(): string
    {
        return 'visit-dates';
    }

    public function query(): Builder
    {
        return $this->withProject(Project::query(), null);
    }

    protected function define(): array
    {
        $kind = fn (string $suffix) => "(SELECT MIN(v.visit_date) FROM visits v WHERE v.project_id = projects.id AND v.deleted_at IS NULL AND v.visit_date IS NOT NULL AND LOWER(v.kind) LIKE '%{$suffix}')";
        $me = fn (int $n) => "(SELECT MIN(m.visit_date) FROM me_visits m WHERE m.project_id = projects.id AND m.deleted_at IS NULL AND m.visit_date IS NOT NULL AND m.visit_number = {$n})";
        $dates = [new Field('opening_visit', 'search.columns.opening_visit', 'date', $kind('-op'), groupable: true)];
        foreach (range(1, 5) as $n) {
            $dates[] = new Field('m'.$n, 'search.columns.m'.$n, 'date', $me($n), groupable: true);
        }
        $dates[] = new Field('closing_visit', 'search.columns.closing_visit', 'date', $kind('-cl'), groupable: true);

        return [
            ...$this->projectFields('visits', ['number', 'beneficiaries', 'beneficiary', 'career', 'category', 'subcategory']),
            ...$dates,
            new Field('me_visits', 'search.modes.me-visits', 'number', '(SELECT COUNT(*) FROM me_visits m WHERE m.project_id = projects.id AND m.deleted_at IS NULL AND m.visit_date IS NOT NULL)', aggregatable: true),
            ...$this->projectFields('visits', ['city', 'state', 'donor', 'project_type', 'request_date']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['number', 'beneficiary', 'opening_visit', 'm1', 'm2', 'm3', 'm4', 'm5', 'closing_visit'];
    }

    protected function rowSelect(): array
    {
        return ['projects.id as id'];
    }
}
