<?php

declare(strict_types=1);

namespace App\Services\Desk;

use App\Models\City;
use App\Models\Project;
use App\Services\Reports\ReachCounter;
use App\Support\CityContext;
use App\Support\ProjectStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of the permitted cities shown as cards of the home page (CityScope applies to every project query). Each method is
 * read only when its card is shown, so a hidden card costs nothing.
 */
final class DeskFacts
{
    /** @var array<string, int>|null the counts of every permitted city, shared by the two cards that show them */
    private ?array $all = null;

    public function __construct(private CityContext $context, private ReachCounter $reach) {}

    /**
     * The three counting units and the projects per stage of the application path (each state counted once); each stage bar opens
     * the Data page on its states.
     *
     * @return array{reach: array<string, int>, byPath: array<string, int>, stageStates: array<string, list<string>>}
     */
    public function overview(): array
    {
        $byState = $this->currentStates()->groupBy('s.name_en')->pluck(DB::raw('COUNT(*)'), 's.name_en');
        $stateIds = DB::table('project_states')->pluck('id', 'name_en');
        $byPath = [];
        $stageStates = [];
        foreach (ProjectStatus::tiles() as $group => $states) {
            $byPath[$group] = (int) collect($states)->sum(fn ($state) => $byState[$state] ?? 0);
            $stageStates[$group] = collect($states)->map(fn ($state) => (string) ($stateIds[$state] ?? 0))->all();
        }

        return ['reach' => $this->all(), 'byPath' => $byPath, 'stageStates' => $stageStates];
    }

    /**
     * One grouped query per column for all cities (a query set per city took over a second on the host).
     *
     * @return array{rows: Collection<int, array<string, mixed>>, totals: array{projects: int, beneficiaries: int, financed: int}}
     */
    public function cities(): array
    {
        $cities = $this->context->cityIds();
        $projects = Project::query()->toBase()->groupBy('projects.city_id')->pluck(DB::raw('COUNT(*)'), 'projects.city_id');
        $beneficiaries = Project::query()->toBase()->join('project_applicants as pa', 'pa.project_id', '=', 'projects.id')->whereNull('pa.deleted_at')
            ->groupBy('projects.city_id')->selectRaw('projects.city_id, COUNT(DISTINCT pa.person_id) as n')->pluck('n', 'city_id');
        $financed = $this->currentStates()->whereIn('s.name_en', ['Financed', 'Finished'])->groupBy('h.city_id')->pluck(DB::raw('COUNT(*)'), 'h.city_id');
        $money = DB::table('loan_installments')->whereIn('city_id', $cities)->whereNull('deleted_at')->whereNull('adjustment')->where('due_on', '<', now()->toDateString())
            ->groupBy('city_id')->selectRaw('city_id, SUM(amount) as due, SUM(CASE WHEN is_paid = 1 THEN amount ELSE 0 END) as paid')->get()->keyBy('city_id');

        $rows = City::whereIn('id', $cities)->orderBy('id')->get()->map(function (City $city) use ($projects, $beneficiaries, $financed, $money) {
            $due = (float) ($money->get($city->id)->due ?? 0);

            return [
                'city' => $city,
                'projects' => (int) ($projects[$city->id] ?? 0),
                'beneficiaries' => (int) ($beneficiaries[$city->id] ?? 0),
                'financed' => (int) ($financed[$city->id] ?? 0),
                'collected' => $due > 0 ? (int) round($money->get($city->id)->paid / $due * 100) : null,
            ];
        });

        $all = $this->all();

        return ['rows' => $rows, 'totals' => ['projects' => $all['projects'], 'beneficiaries' => $all['beneficiaries'], 'financed' => (int) $financed->sum()]];
    }

    /** @return Collection<int, Project> the latest applications */
    public function recent(): Collection
    {
        return Project::with(['city', 'projectApplicants.person'])->orderByDesc('request_date')->limit(6)->get();
    }

    /** The state changes of the last days shown on the desk. */
    public const STATE_DAYS = 7;

    /**
     * Newest first; a new application (Waiting) is in "latest applications", not here.
     *
     * @return Collection<int, Project> each with its new state (`state_en`, `state_name`) and `changed_on`
     */
    public function stateChanges(): Collection
    {
        $changes = $this->currentStates()->join('projects as p', 'p.id', '=', 'h.project_id')->whereNull('p.deleted_at')
            ->where('h.changed_on', '>=', now()->subDays(self::STATE_DAYS - 1)->toDateString())->where('s.name_en', '<>', 'Waiting')
            ->orderByDesc('h.changed_on')->orderByDesc('h.id')->limit(10)->get(['h.project_id', 'h.changed_on', 's.name_en', 's.name_ar']);
        $projects = Project::with(['city', 'projectApplicants.person'])->whereIn('id', $changes->pluck('project_id'))->get()->keyBy('id');

        return $changes->map(fn ($change) => $projects->get($change->project_id)
            ?->setAttribute('state_en', $change->name_en)
            ->setAttribute('state_name', app()->isLocale('en') ? $change->name_en : $change->name_ar)
            ->setAttribute('changed_on', substr((string) $change->changed_on, 0, 10)))->filter()->values();
    }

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

    /** @return array<string, int> */
    private function all(): array
    {
        return $this->all ??= $this->reach->count(Project::query());
    }

    private function currentStates(): Builder
    {
        return DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->where('h.is_current', true)->whereNull('h.deleted_at')->whereIn('h.city_id', $this->context->cityIds());
    }
}
