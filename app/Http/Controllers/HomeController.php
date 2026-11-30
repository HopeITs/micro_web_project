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

        $reach = app(ReachCounter::class);
        $perCity = City::whereIn('id', $cities)->orderBy('id')->get()->map(function (City $city) use ($reach) {
            $inst = DB::table('loan_installments')->where('city_id', $city->id)->whereNull('deleted_at')->where('due_on', '<', now()->toDateString());
            $due = (clone $inst)->sum('amount');
            $paid = (clone $inst)->where('is_paid', true)->sum('amount');
            $counts = $reach->count(Project::where('projects.city_id', $city->id));

            return [
                'city' => $city,
                'projects' => $counts['projects'],
                'beneficiaries' => $counts['beneficiaries'],
                'reached' => $counts['reached'],
                'financed' => DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
                    ->where('h.city_id', $city->id)->where('h.is_current', true)->whereIn('s.name_en', ['Financed', 'Finished'])->count(),
                'collected' => $due > 0 ? (int) round($paid / $due * 100) : null,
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
            'reach' => $reach->count(Project::query()),
            'byPath' => $byPath,
            'stageStates' => $stageStates,
            'financed' => (int) ($byState['Financed'] ?? 0) + (int) ($byState['Finished'] ?? 0),
            'perCity' => $perCity,
            'recent' => Project::with(['city', 'projectApplicants.person'])->orderByDesc('request_date')->limit(6)->get(),
        ]);
    }
}
