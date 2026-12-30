<?php

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasTableSort;
use App\Livewire\Concerns\HasVisitListBar;
use App\Livewire\Concerns\PicksForExcel;
use App\Services\Field\VisitResultsService;
use App\Services\Finance\Fields;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The visit results report (M4.12, owner decision 8): answer counts per question, or the beneficiaries' answers (searched and sorted), on the
 * shared list bar (X7 T10c). Tabs: the visit family (all M&E visits, openings, closings) with counts; the drawer holds the multi-choice filters
 * (M&E visit numbers, project kind, dates, types, categories, sub-categories, careers, last visit only). The project kind picks the questionnaire,
 * so it keeps exactly one value. The old addresses (?visit=M3, ?type=, ?category=, ?subcategory=, ?career=) become the equivalent lists once.
 * X17.3.3: drawn in the new list look (<x-list.plain>); the query, the numbers and the rights are unchanged.
 */
class VisitResults extends Component
{
    use ExportsPrivately;
    use HasTableSort;
    use HasVisitListBar;
    use PicksForExcel;
    use WithPagination;

    /** Not kept in the address: it may be a person's name. */
    public string $q = '';

    #[Url]
    public string $view = 'counts';

    /** The family: M (all M&E visits), opening or closing; an old M1-M5 is split into M + numbers. */
    #[Url]
    public string $visit = 'M';

    /** @var list<int|string> the M&E visit numbers (1-5) */
    #[Url]
    public array $numbers = [];

    #[Url]
    public string $kind = 'o';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** @var list<int|string> */
    #[Url]
    public array $types = [];

    /** @var list<int|string> */
    #[Url]
    public array $categories = [];

    /** @var list<int|string> */
    #[Url]
    public array $subcategories = [];

    /** @var list<int|string> */
    #[Url]
    public array $careers = [];

    #[Url]
    public bool $last = false;

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    private ?array $optionCache = null;

    /** Old addresses carried one value: ?type=3&category=1&subcategory=2&career=5 (and ?visit=M3). */
    public function mount(): void
    {
        $query = request()->query();
        foreach (['type' => 'types', 'category' => 'categories', 'subcategory' => 'subcategories', 'career' => 'careers'] as $old => $new) {
            if (isset($query[$old]) && is_scalar($query[$old]) && $query[$old] !== '') {
                $this->{$new} = array_values(array_unique([...array_map('strval', $this->{$new}), (string) $query[$old]]));
            }
        }
        $this->normalise();
    }

    /** An old visit of M1-M5 is the family M with that number. */
    private function normalise(): void
    {
        if (preg_match('/\AM([1-5])\z/', $this->visit, $m) === 1) {
            $this->visit = 'M';
            $this->numbers = array_values(array_unique([...array_map('strval', $this->numbers), $m[1]]));
        }
        if (! in_array($this->visit, VisitResultsService::FAMILIES, true)) {
            $this->visit = 'M';
        }
    }

    public function updated(string $property): void
    {
        $this->resetPage();
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['q', 'kind', 'from', 'to', 'numbers', 'types', 'categories', 'subcategories', 'careers', 'last', 'cities', 'editingFilter']);
        $this->resetPage();
    }

    public function filters(): array
    {
        $this->normalise();

        return VisitResultsService::clean(['view' => $this->view, 'visit' => $this->visit, 'numbers' => $this->numbers, 'kind' => $this->kind, 'from' => $this->from, 'to' => $this->to,
            'types' => $this->types, 'categories' => $this->categories, 'subcategories' => $this->subcategories, 'careers' => $this->careers, 'last' => $this->last, 'cities' => $this->cities,
            'q' => $this->q] + $this->sortFilters());
    }

    protected function sortableKeys(): array
    {
        return VisitResultsService::sortKeys($this->visit);
    }

    protected function exportTarget(): array
    {
        return ['visit-results', 'visits.results.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    /** The one Excel file of every visit the filters match (the family, search, cities and filters), through a single-use token. */
    public function exportTable(string $format): void
    {
        $this->exportList($format);
    }

    // ---------------------------------------------------------------- the shared list bar

    /** The tabs: the visit families with their counts under every other filter (no "all": the families have different questions). */
    public function selectTab(string $key): void
    {
        if (! in_array($key, VisitResultsService::FAMILIES, true) || $key === $this->visit) {
            return;
        }
        $this->visit = $key;
        $this->sortKey = '';
        if ($key !== 'M') {
            $this->numbers = [];
            $this->last = false;
        }
        $this->resetPage();
    }

    /** @return array{types: Collection, categories: Collection, subcategories: Collection, careers: Collection} */
    private function choices(): array
    {
        return $this->optionCache ??= app(VisitResultsService::class)->options($this->filters());
    }

    protected function plainFields(): array
    {
        $en = app()->isLocale('en');
        $names = fn ($rows) => $rows->mapWithKeys(fn ($r) => [(string) $r->id => $en && $r->name_en ? $r->name_en : $r->name_ar])->all();
        $choices = $this->choices();
        $fields = [];
        if ($this->visit === 'M') {
            $fields['numbers'] = ['label' => __('visits.results.numbers'), 'type' => 'options', 'options' => ['1' => 'M1', '2' => 'M2', '3' => 'M3', '4' => 'M4', '5' => 'M5']];
        }
        $fields['kind'] = ['label' => __('visits.results.kind'), 'type' => 'options', 'exclusive' => true, 'options' => ['o' => __('visits.results.kinds.o'), 'v' => __('visits.results.kinds.v')]];
        $fields['date'] = ['label' => __('visits.results.date'), 'type' => 'date'];
        $fields['types'] = ['label' => __('visits.results.type'), 'type' => 'options', 'options' => $names($choices['types'])];
        $fields['categories'] = ['label' => __('visits.results.category'), 'type' => 'options', 'options' => $names($choices['categories'])];
        $fields['subcategories'] = ['label' => __('visits.results.subcategory'), 'type' => 'options', 'options' => $names($choices['subcategories'])];
        if ($this->subcategories !== []) {
            $fields['careers'] = ['label' => __('visits.results.career'), 'type' => 'options', 'options' => $names($choices['careers'])];
        }
        if ($this->visit === 'M') {
            $fields['last'] = ['label' => __('visits.results.last_filter'), 'type' => 'options', 'options' => ['1' => __('visits.results.last')]];
        }

        return $fields;
    }

    protected function plainDefault(string $key): array
    {
        return $key === 'kind' ? ['o'] : [];
    }

    protected function plainValues(string $key): array
    {
        return match ($key) {
            'kind' => [$this->kind],
            'date' => $this->from === '' && $this->to === '' ? [] : [$this->from, $this->to],
            'last' => $this->last ? ['1'] : [],
            default => array_map('strval', $this->{$key}),
        };
    }

    protected function setPlainValues(string $key, array $values): void
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        switch ($key) {
            case 'kind':
                $this->kind = in_array($values[0] ?? '', ['o', 'v'], true) ? $values[0] : 'o';
                break;
            case 'date':
                $valid = fn (string $d) => Fields::isDate($d) ? $d : '';
                [$this->from, $this->to] = [$valid((string) ($values[0] ?? '')), $valid((string) ($values[1] ?? ''))];
                break;
            case 'last':
                $this->last = $values !== [];
                break;
            case 'numbers':
            case 'types':
            case 'categories':
            case 'subcategories':
            case 'careers':
                $this->{$key} = $values;
                $this->prune();
                break;
        }
    }

    /** A category change drops the sub-categories (and careers) that no longer belong to it; a sub-category change likewise drops careers. */
    private function prune(): void
    {
        $ints = fn (array $v) => array_values(array_filter(array_map('intval', $v)));
        if ($this->subcategories !== []) {
            $this->subcategories = DB::table('project_subcategories')->whereIn('id', $ints($this->subcategories))
                ->when($this->categories !== [], fn ($q) => $q->whereIn('project_category_id', $ints($this->categories)))->pluck('id')->map(fn ($id) => (string) $id)->all();
        }
        if ($this->careers !== []) {
            $this->careers = $this->subcategories === [] ? [] : DB::table('careers')->whereIn('id', $ints($this->careers))
                ->whereIn('project_subcategory_id', $ints($this->subcategories))->pluck('id')->map(fn ($id) => (string) $id)->all();
        }
        $this->optionCache = null;
    }

    public function render(VisitResultsService $results): View
    {
        $filters = $this->filters();
        $data = $results->report(auth()->user(), $filters);
        $tabs = array_map(fn ($family) => $this->plainTab($family, __('visits.results.families.'.$family), (int) $data['families'][$family], $this->visit === $family), VisitResultsService::FAMILIES);

        $menus = ['date' => $this->columnFilter('date'), 'visit_number' => $this->columnFilter('numbers')];

        return view('livewire.visit-results', $data + ['filters' => $filters, 'menus' => $menus, 'listBar' => $this->plainBar([
            'total' => $data['total'], 'search' => $this->q, 'placeholder' => __('tables.results_placeholder'), 'tabs' => $tabs,
            'cities' => $this->plainCityMenu($data['cityOptions']), 'can_export' => $data['canExport'],
        ])]);
    }
}
