<?php

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasTableSort;
use App\Livewire\Concerns\HasVisitListBar;
use App\Livewire\Concerns\PicksForExcel;
use App\Services\Field\VisitScheduleService;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The visit schedule page (M4.12): the shared visit notices, hide / restore, note and reschedule, on the shared list bar (X7 T10c): tabs by visit
 * group with counts, search, cities, a drawer with multi-choice filters (years, months, vehicle / other, visits, streets, types, hidden) and one
 * Excel button for every row the filters match. The old addresses (?year=, ?kind=, ?visit=, ?street=, ?type=) become the equivalent lists once.
 * X17.3.3: drawn in the new list look (<x-list.plain>); the query, the numbers and the rights are unchanged.
 */
class VisitSchedule extends Component
{
    use ExportsPrivately;
    use HasTableSort;
    use HasVisitListBar;
    use PicksForExcel;
    use WithPagination;

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    /** @var list<int|string> */
    #[Url]
    public array $years = [];

    /** @var list<int|string> */
    #[Url]
    public array $months = [];

    /** @var list<string> V (vehicles) and / or O (others) */
    #[Url]
    public array $kinds = [];

    /** @var list<string> */
    #[Url]
    public array $visits = [];

    /** @var list<int|string> */
    #[Url]
    public array $streets = [];

    /** @var list<int|string> */
    #[Url]
    public array $types = [];

    /** @var list<string> 'missed' (its day passed) and / or 'week' (within 7 days): the visits the home page counts */
    #[Url]
    public array $due = [];

    #[Url]
    public bool $hidden = false;

    public string $q = '';

    public ?int $editing = null;

    public string $mode = '';

    public string $noteText = '';

    public string $newDate = '';

    public string $reason = '';

    public bool $shiftLater = false;

    public string $notice = '';

    /** Old addresses carried one value: ?year=2026&kind=V&visit=M1&street=3&type=2. */
    public function mount(): void
    {
        $query = request()->query();
        foreach (['year' => 'years', 'kind' => 'kinds', 'visit' => 'visits', 'street' => 'streets', 'type' => 'types'] as $old => $new) {
            if (isset($query[$old]) && is_scalar($query[$old]) && $query[$old] !== '') {
                $this->{$new} = array_values(array_unique([...array_map('strval', $this->{$new}), (string) $query[$old]]));
            }
        }
    }

    public function updated(string $property): void
    {
        if (! in_array($property, ['noteText', 'newDate', 'reason', 'shiftLater'], true)) {
            $this->resetPage();
        }
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['cities', 'years', 'months', 'kinds', 'visits', 'streets', 'types', 'due', 'hidden', 'q', 'editingFilter']);
        $this->resetPage();
    }

    // ---------------------------------------------------------------- the shared list bar

    private ?array $optionCache = null;

    /** @return array{streets: Collection, types: Collection} */
    private function choices(): array
    {
        return $this->optionCache ??= app(VisitScheduleService::class)->options(auth()->user(), $this->filters());
    }

    protected function plainFields(): array
    {
        $en = app()->isLocale('en');
        $name = fn ($row) => $en && $row->name_en ? $row->name_en : $row->name_ar;
        $years = [];
        for ($y = now()->year + 2; $y >= 2018; $y--) {
            $years[(string) $y] = (string) $y;
        }
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[(string) $m] = $m.' · '.Carbon::create(2000, $m, 1)->locale(app()->getLocale())->translatedFormat('F');
        }
        $visits = [];
        foreach (VisitScheduleService::VISITS as $v) {
            $visits[$v] = __('visits.schedule.visits.'.$v);
        }
        $choices = $this->choices();

        return [
            'due' => ['label' => __('visits.schedule.due'), 'type' => 'options', 'options' => __('visits.schedule.dues')],
            'years' => ['label' => __('visits.schedule.year'), 'type' => 'options', 'options' => $years],
            'months' => ['label' => __('visits.schedule.months'), 'type' => 'options', 'options' => $months],
            'kinds' => ['label' => __('visits.schedule.kind'), 'type' => 'options', 'options' => ['V' => __('visits.schedule.vehicles'), 'O' => __('visits.schedule.others')]],
            'visits' => ['label' => __('visits.schedule.visit'), 'type' => 'options', 'options' => $visits],
            'streets' => ['label' => __('visits.schedule.street'), 'type' => 'options', 'options' => $choices['streets']->mapWithKeys(fn ($s) => [(string) $s->id => $name($s)])->all()],
            'types' => ['label' => __('visits.schedule.type'), 'type' => 'options', 'options' => $choices['types']->mapWithKeys(fn ($t) => [(string) $t->id => $name($t)])->all()],
            'hidden' => ['label' => __('visits.schedule.hidden_filter'), 'type' => 'options', 'options' => ['1' => __('visits.schedule.hidden')]],
        ];
    }

    protected function plainValues(string $key): array
    {
        return $key === 'hidden' ? ($this->hidden ? ['1'] : []) : array_map('strval', $this->{$key});
    }

    protected function setPlainValues(string $key, array $values): void
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        match ($key) {
            'hidden' => $this->hidden = $values !== [],
            'years', 'months', 'kinds', 'visits', 'streets', 'types', 'due' => $this->{$key} = $values,
            default => null,
        };
    }

    /** The tabs: the visit groups (opening, monitoring M1-M5 + final, closing, clearance), counted under every other filter. */
    private function groupTabs(array $counts): array
    {
        $chosen = array_map('strval', $this->visits);
        sort($chosen);
        $tabs = [$this->plainTab('all', __('hc.list_bar.all'), $counts['all'], $chosen === [])];
        foreach (VisitScheduleService::GROUPS as $group => $visits) {
            $sorted = $visits;
            sort($sorted);
            $tabs[] = $this->plainTab($group, __('visits.schedule.groups.'.$group), $counts[$group], $chosen === $sorted);
        }

        return $tabs;
    }

    /** "all" clears the visit filter; a group sets it to the group's visits, a second click on the same group clears it. */
    public function selectTab(string $key): void
    {
        $visits = VisitScheduleService::GROUPS[$key] ?? null;
        $chosen = array_map('strval', $this->visits);
        sort($chosen);
        $sorted = $visits ?? [];
        sort($sorted);
        $this->visits = $visits === null || $chosen === $sorted ? [] : $visits;
        $this->resetPage();
    }

    /** One Excel file with every notice the filters match (search, cities, tab, filters), through a single-use token so a name never reaches an address. */
    public function exportTable(string $format): void
    {
        $this->exportList($format);
    }

    protected function sortableKeys(): array
    {
        return VisitScheduleService::SORT_KEYS;
    }

    protected function exportTarget(): array
    {
        return ['visit-schedule', 'visits.schedule.export'];
    }

    protected function exportFilters(): array
    {
        return array_filter($this->filters(), fn ($v) => $v !== null && $v !== [] && $v !== false);
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return $this->sortFilters() + VisitScheduleService::clean([
            'cities' => $this->cities, 'years' => $this->years, 'months' => $this->months, 'kinds' => $this->kinds, 'visits' => $this->visits, 'streets' => $this->streets,
            'types' => $this->types, 'due' => $this->due, 'hidden' => $this->hidden, 'q' => mb_substr(trim($this->q), 0, 100) ?: null,
        ]);
    }

    public function edit(int $id, string $mode, string $note = ''): void
    {
        $this->resetErrorBag();
        $this->editing = $id;
        $this->mode = in_array($mode, ['note', 'reschedule'], true) ? $mode : '';
        $this->noteText = $note;
        $this->newDate = '';
        $this->reason = '';
        $this->shiftLater = false;
    }

    public function cancel(): void
    {
        $this->editing = null;
        $this->mode = '';
    }

    private function run(callable $action, string $done, array $replace = []): void
    {
        $this->notice = '';
        $this->resetErrorBag();
        try {
            $result = $action(app(VisitScheduleService::class));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }
        $this->editing = null;
        $this->mode = '';
        $this->notice = __('visits.schedule.'.$done, $replace + ['count' => is_int($result) ? $result : 1]);
    }

    public function setHidden(int $id, bool $hidden): void
    {
        $this->run(fn (VisitScheduleService $s) => $s->setSeen(auth()->user(), $id, $hidden), 'changed');
    }

    public function saveNote(): void
    {
        $this->validate(['noteText' => ['nullable', 'string', 'max:65535']]);
        $id = (int) $this->editing;
        $this->run(fn (VisitScheduleService $s) => $s->setNote(auth()->user(), $id, $this->noteText), 'noted');
    }

    public function saveReschedule(): void
    {
        $this->validate(['newDate' => ['nullable', 'string', 'max:10'], 'reason' => ['nullable', 'string', 'max:65535']]);
        $id = (int) $this->editing;
        $this->run(fn (VisitScheduleService $s) => $s->reschedule(auth()->user(), $id, $this->newDate, $this->reason, $this->shiftLater), 'rescheduled');
    }

    public function render(VisitScheduleService $schedule): View
    {
        $data = $schedule->schedule(auth()->user(), $this->filters());

        return view('livewire.visit-schedule', $data + [
            'fileOrder' => app(FileOrder::class)->ofQuery($data['order']),
            // The filters a column name offers; the others (year, months, kind, hidden) stay in the conditions panel.
            'menus' => ['visit' => $this->columnFilter('visits'), 'date' => $this->columnFilter('due'), 'type' => $this->columnFilter('types'), 'project_area' => $this->columnFilter('streets')],
            'listBar' => $this->plainBar([
                'total' => $data['rows']->total(), 'search' => $this->q, 'placeholder' => __('visits.schedule.q_hint'), 'tabs' => $this->groupTabs($data['groupCounts']),
                'cities' => $this->plainCityMenu($data['cityOptions']), 'can_export' => $data['canExport'],
            ])]);
    }
}
