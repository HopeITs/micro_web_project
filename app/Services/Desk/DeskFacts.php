<?php

declare(strict_types=1);

namespace App\Services\Desk;

use App\Models\Project;
use App\Support\CityContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The followed projects shown as pins of the home page, in the permitted cities (CityScope applies). */
final class DeskFacts
{
    public function __construct(private CityContext $context) {}

    /** @return array<int, Project> the followed projects by id, each with its current state */
    public function followed(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $states = $this->currentStates()->whereIn('h.project_id', $ids)->pluck('s.'.(app()->isLocale('en') ? 'name_en' : 'name_ar'), 'h.project_id');

        return Project::with(['city', 'projectApplicants.person'])->whereIn('id', $ids)->get()
            ->each(fn (Project $project) => $project->setAttribute('state_name', $states[$project->id] ?? null))->keyBy('id')->all();
    }

    private function currentStates(): Builder
    {
        return DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->where('h.is_current', true)->whereNull('h.deleted_at')->whereIn('h.city_id', $this->context->cityIds());
    }
}
