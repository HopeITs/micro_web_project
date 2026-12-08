<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\Project;
use App\Services\Reports\ReachCounter;
use App\Support\CityContext;
use App\Support\ProjectStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Home: totals and per-city summary for the permitted cities (CityScope applies to every query). */
class HomeController
{
    public function __invoke(CityContext $context): View
    {
        $cities = $context->cityIds();
        $current = fn () => DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->where('h.is_current', true)->whereNull('h.deleted_at')->whereIn('h.city_id', $cities);

        $byState = $current()->groupBy('s.name_en')->pluck(DB::raw('COUNT(*)'), 's.name_en');

        // One grouped query per column for all cities (a query set per city took over a second on the host).
        $projects = Project::query()->toBase()->groupBy('projects.city_id')->pluck(DB::raw('COUNT(*)'), 'projects.city_id');
        $beneficiaries = Project::query()->toBase()->join('project_applicants as pa', 'pa.project_id', '=', 'projects.id')->whereNull('pa.deleted_at')
            ->groupBy('projects.city_id')->selectRaw('projects.city_id, COUNT(DISTINCT pa.person_id) as n')->pluck('n', 'city_id');
        $financedBy = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->whereIn('h.city_id', $cities)->where('h.is_current', true)->whereIn('s.name_en', ['Financed', 'Finished'])
            ->groupBy('h.city_id')->pluck(DB::raw('COUNT(*)'), 'h.city_id');
        $money = DB::table('loan_installments')->whereIn('city_id', $cities)->whereNull('deleted_at')->where('due_on', '<', now()->toDateString())
            ->groupBy('city_id')->selectRaw('city_id, SUM(amount) as due, SUM(CASE WHEN is_paid = 1 THEN amount ELSE 0 END) as paid')->get()->keyBy('city_id');

        $perCity = City::whereIn('id', $cities)->orderBy('id')->get()->map(function (City $city) use ($projects, $beneficiaries, $financedBy, $money) {
            $due = (float) ($money->get($city->id)->due ?? 0);

            return [
                'city' => $city,
                'projects' => (int) ($projects[$city->id] ?? 0),
                'beneficiaries' => (int) ($beneficiaries[$city->id] ?? 0),
                'financed' => (int) ($financedBy[$city->id] ?? 0),
                'collected' => $due > 0 ? (int) round($money->get($city->id)->paid / $due * 100) : null,
            ];
        });

        // X4: projects per stage of the application path (each state counted once); X6.2: each stage bar opens the Data page on its states.
        $stateIds = DB::table('project_states')->pluck('id', 'name_en');
        $byPath = [];
        $stageStates = [];
        foreach (ProjectStatus::groups() as $group => $states) {
            $byPath[$group] = (int) collect($states)->sum(fn ($state) => $byState[$state] ?? 0);
            $stageStates[$group] = collect($states)->map(fn ($state) => (string) ($stateIds[$state] ?? 0))->all();
        }

        return view('home', [
            'reach' => app(ReachCounter::class)->count(Project::query()),
            'byPath' => $byPath,
            'stageStates' => $stageStates,
            'financed' => (int) ($byState['Financed'] ?? 0) + (int) ($byState['Finished'] ?? 0),
            'perCity' => $perCity,
            'recent' => Project::with(['city', 'projectApplicants.person'])->orderByDesc('request_date')->limit(6)->get(),
        ]);
    }
}
