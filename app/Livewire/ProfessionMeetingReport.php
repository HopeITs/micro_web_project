<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasPlainListBar;
use App\Services\Field\ProfessionMeetingService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The profession meetings statistics and interests page (X7 T9b) with live multi-choice filters: years, careers and cities,
 * on the shared list bar (cities menu, filters drawer, chips). Columns, row height and «اسأل» are left out: nothing to list (owner, 21 Dec 2026).
 * X17.3.3: drawn in the new list look (<x-list.plain> with its own body); the numbers, the exports and the rights are unchanged.
 * The numbers come from ProfessionMeetingService::report, which rechecks the capability per city on every round trip.
 */
class ProfessionMeetingReport extends Component
{
    use HasPlainListBar { removeFilter as removePlainFilter; }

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

    /** Two cities side by side under the same filters (owner request, 21 Dec 2026). */
    #[Url]
    public bool $compare = false;

    /** @var list<int> the two compared cities */
    #[Url]
    public array $pair = [];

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

    protected function plainFilters(): array
    {
        $options = app(ProfessionMeetingService::class)->reportOptions(auth()->user());
        $en = app()->isLocale('en');

        return [
            'years' => ['label' => __('field.meeting.year'), 'options' => $options['years']->mapWithKeys(fn ($y) => [(int) $y => (string) $y])->all()],
            'careers' => ['label' => __('field.meeting.career'), 'options' => $options['careers']->mapWithKeys(fn ($c) => [(int) $c->id => $en && $c->name_en ? $c->name_en : $c->name_ar])->all()],
        ];
    }

    protected function plainGet(string $key): array
    {
        return in_array($key, ['years', 'careers'], true) ? array_map('strval', $this->{$key}) : [];
    }

    protected function plainSet(string $key, array $values): void
    {
        if (in_array($key, ['years', 'careers'], true)) {
            $this->{$key} = array_values(array_map('intval', $values));
        }
    }

    public function removeFilter(string $key): void
    {
        $key === 'period' ? $this->reset(['from', 'to']) : $this->removePlainFilter($key);
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
    }

    /** Turning the comparison on starts with the first two permitted cities, so a chart shows at once. */
    public function updatedCompare(bool $on): void
    {
        if ($on && count(array_filter($this->pair)) < 2) {
            $this->pair = app(ProfessionMeetingService::class)->cities(auth()->user())->pluck('id')->map(fn ($id) => (int) $id)->take(2)->values()->all();
        }
    }

    public function setPair(int $side, int $city): void
    {
        if (in_array($side, [0, 1], true)) {
            $pair = array_map('intval', array_pad(array_values($this->pair), 2, 0));
            $pair[$side] = $city;
            $this->pair = $pair;
        }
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
        $comparison = $this->compare && $data['permitted']->count() > 1 ? $meetings->compareCities(auth()->user(), $filters, $this->pair) : null;
        $chartQuestions = $data['chartQuestions'];
        $writtenQuestions = $data['writtenQuestions'];
        $reportQuestions = $chartQuestions->concat($writtenQuestions)->sortBy('number')->values();
        $reportQuestion = $reportQuestions->firstWhere('number', $this->question) ?? $reportQuestions->first();
        $chartQuestion = $chartQuestions->firstWhere('number', $reportQuestion?->number);
        $metric = $chartQuestion?->metric;
        $chartRows = $chartQuestion?->options ?? collect();
        $chartTotal = $chartRows->sum('count');
        $chartUsesShares = $metric !== 'participants';
        $chartStyle = array_key_exists($this->chartStyle, self::CHART_STYLES) ? $this->chartStyle : 'bar';
        [$chartType, $chartHorizontal] = self::CHART_STYLES[$chartStyle];
        $en = app()->isLocale('en');
        $allowed = $data['permitted']->pluck('id')->map(fn ($id) => (int) $id)->all();
        $cityNames = $data['permitted']->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all();
        $chosenCities = array_values(array_intersect(array_map('intval', $this->cities), $allowed));
        // The shared bar, without tabs, search and «اسأل»; the meeting dates join the chips as one "period" condition.
        $bar = $this->plainBar([], (int) $data['totals']->meetings, '', '', $cityNames, $chosenCities, false);
        $bar = ['can_ask' => false, 'with_search' => false] + $bar;
        if ($this->from !== '' || $this->to !== '') {
            $bar['chips'][] = ['key' => 'period', 'label' => __('field.meeting.date'), 'summary' => ($this->from ?: '…').' – '.($this->to ?: '…')];
        }

        return view('livewire.profession-meeting-report', $data + [
            'listBar' => $bar, 'cityNames' => $cityNames,
            'exportQuery' => $filters + ($comparison ? ['pair' => array_map(fn ($city) => $city->id, $comparison['cities'])] : []),
            'reportQuestions' => $reportQuestions, 'reportQuestion' => $reportQuestion, 'chartQuestion' => $chartQuestion, 'chartRows' => $chartRows,
            'chartMetric' => $metric, 'chartHasAnswers' => $chartTotal > 0, 'chartUsesShares' => $chartUsesShares,
            'chartStyles' => array_keys(self::CHART_STYLES), 'chartStyle' => $chartStyle,
            'chartType' => $chartType, 'chartHorizontal' => $chartHorizontal,
            'comparison' => $comparison, 'comparedChart' => $comparison ? $comparison['charts']->firstWhere('number', $reportQuestion?->number) : null,
            'pairChosen' => array_map('intval', array_pad(array_values($this->pair), 2, 0)),
        ]);
    }
}
