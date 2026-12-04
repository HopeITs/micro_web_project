<?php

namespace App\Livewire;

use App\Services\Field\ProfessionMeetingService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The profession meetings statistics and interests page (X7 T9b) with live multi-choice filters: years, careers and cities.
 * The numbers come from ProfessionMeetingService::report, which rechecks the capability per city on every round trip.
 */
class ProfessionMeetingReport extends Component
{
    /** @var list<int> */
    #[Url]
    public array $years = [];

    /** @var list<int> */
    #[Url]
    public array $careers = [];

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    /** Old addresses (?year=, ?career=, ?cities[]=) become the equivalent choices once, when the page opens. */
    public function mount(): void
    {
        $query = request()->query();
        $year = filter_var($query['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => (int) now()->year + 5]]);
        $career = filter_var($query['career'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $year !== false && $this->years = [$year];
        $career !== false && $this->careers = [$career];
        foreach (['years', 'careers', 'cities'] as $key) {
            $this->{$key} = array_values(array_unique(array_filter(array_map('intval', (array) $this->{$key}), fn ($v) => $v > 0)));
        }
    }

    public function toggle(string $group, int $value): void
    {
        if (! in_array($group, ['years', 'careers', 'cities'], true)) {
            return;
        }
        $chosen = array_map('intval', $this->{$group});
        $this->{$group} = in_array($value, $chosen, true) ? array_values(array_diff($chosen, [$value])) : [...$chosen, $value];
    }

    public function clearFilters(): void
    {
        $this->reset(['years', 'careers', 'cities']);
    }

    public function render(ProfessionMeetingService $meetings): View
    {
        $data = $meetings->report(auth()->user(), ['years' => $this->years, 'careers' => $this->careers, 'cities' => $this->cities]);
        $en = app()->isLocale('en');
        $allowed = $data['permitted']->pluck('id')->map(fn ($id) => (int) $id)->all();
        $cityNames = $data['permitted']->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all();
        $careerNames = $data['careers']->mapWithKeys(fn ($c) => [(int) $c->id => $en && $c->name_en ? $c->name_en : $c->name_ar])->all();

        return view('livewire.profession-meeting-report', $data + [
            'yearOptions' => $data['years'], 'cityNames' => $cityNames, 'careerNames' => $careerNames,
            'chosenCities' => array_values(array_intersect(array_map('intval', $this->cities), $allowed)),
            'chosenYears' => array_map('intval', $this->years), 'chosenCareers' => array_map('intval', $this->careers),
            'exportQuery' => ['years' => $this->years, 'careers' => $this->careers, 'cities' => $this->cities],
        ]);
    }
}
