<?php

namespace App\Livewire;

use App\Services\Field\ProfessionMeetingService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The profession meetings statistics and interests page (X7 T9b) with live multi-choice filters: years, careers and cities.
 * The numbers come from ProfessionMeetingService::report, which rechecks the capability per city on every round trip.
 */
class ProfessionMeetingReport extends Component
{
    private const CHART_STYLES = [
        'column' => ['bar', false], 'bar' => ['bar', true], 'area' => ['area', false],
        'line' => ['line', false], 'point' => ['point', false], 'step' => ['step', false],
        'doughnut' => ['doughnut', false],
    ];

    /** @var list<int> */
    #[Url]
    public array $years = [];

    /** @var list<int> */
    #[Url]
    public array $careers = [];

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public ?int $question = null;

    public string $chartStyle = 'bar';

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
        $this->reset(['years', 'careers', 'cities', 'from', 'to']);
    }

    public function render(ProfessionMeetingService $meetings): View
    {
        $filters = ['years' => $this->years, 'careers' => $this->careers, 'cities' => $this->cities];
        foreach (['from', 'to'] as $boundary) {
            $date = $this->{$boundary};
            if ($date !== '' && Validator::make([$boundary => $date], [$boundary => 'date_format:Y-m-d'])->passes()) {
                $filters[$boundary] = $date;
            }
        }
        $data = $meetings->report(auth()->user(), $filters);
        $chartQuestions = $data['chartQuestions'];
        $chartQuestion = $chartQuestions->firstWhere('number', $this->question) ?? $chartQuestions->first();
        $metric = $chartQuestion?->metric;
        $chartRows = $chartQuestion?->options ?? collect();
        $chartTotal = $chartRows->sum('count');
        $chartUsesShares = $metric !== 'participants';
        $shares = $chartTotal > 0 && $chartUsesShares ? $this->allocateShares($chartRows->pluck('count')->all(), $chartTotal) : [];
        $chartRows = $chartRows->map(fn ($row, $index) => $row + ['share' => $shares[$index] ?? null]);
        $chartStyle = array_key_exists($this->chartStyle, self::CHART_STYLES) ? $this->chartStyle : 'bar';
        [$chartType, $chartHorizontal] = self::CHART_STYLES[$chartStyle];
        $en = app()->isLocale('en');
        $allowed = $data['permitted']->pluck('id')->map(fn ($id) => (int) $id)->all();
        $cityNames = $data['permitted']->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all();
        $careerNames = $data['careers']->mapWithKeys(fn ($c) => [(int) $c->id => $en && $c->name_en ? $c->name_en : $c->name_ar])->all();

        return view('livewire.profession-meeting-report', $data + [
            'yearOptions' => $data['years'], 'cityNames' => $cityNames, 'careerNames' => $careerNames,
            'chosenCities' => array_values(array_intersect(array_map('intval', $this->cities), $allowed)),
            'chosenYears' => array_map('intval', $this->years), 'chosenCareers' => array_map('intval', $this->careers),
            'exportQuery' => $filters,
            'chartQuestions' => $chartQuestions, 'chartQuestion' => $chartQuestion, 'chartRows' => $chartRows,
            'chartMetric' => $metric, 'chartHasAnswers' => $chartTotal > 0, 'chartUsesShares' => $chartUsesShares,
            'chartStyles' => array_keys(self::CHART_STYLES), 'chartStyle' => $chartStyle,
            'chartType' => $chartType, 'chartHorizontal' => $chartHorizontal,
        ]);
    }

    /** Allocate hundredths of a percentage point, breaking ties in the original option order. */
    private function allocateShares(array $counts, int $total): array
    {
        $scaled = array_map(fn (int $count) => $count * 10000, $counts);
        $units = array_map(fn (int $count) => intdiv($count, $total), $scaled);
        $remainders = array_map(fn (int $count) => $count % $total, $scaled);
        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, 10000 - array_sum($units)) as $index) {
            $units[$index]++;
        }

        return array_map(fn (int $unit) => $unit / 100, $units);
    }
}
