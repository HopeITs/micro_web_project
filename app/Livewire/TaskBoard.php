<?php

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\HasTableSort;
use App\Services\AccountAccess;
use App\Services\Staff\TaskBoardService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The task board page (M4.16): "my tasks" and the grid of funded / application projects, ticked in place by whoever is responsible. The
 * grid sorts by any column header; the search may hold a name or a mobile number, so it stays out of the address.
 */
class TaskBoard extends Component
{
    use ExportsPrivately;
    use HasPlainListBar;
    use HasTableSort;
    use WithPagination;

    #[Url]
    public string $view = '';

    #[Url]
    public string $kind = 'f';

    /** Not kept in the address: it may be a name or a mobile number. */
    public string $q = '';

    /** Several choices (X7 T10b); an old link's single value (?state=3) is read as one choice. @var list<string>|string */
    #[Url]
    public array|string $state = [];

    /** @var list<string>|string */
    #[Url]
    public array|string $donor = [];

    /** @var list<string>|string */
    #[Url]
    public array|string $type = [];

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    /** @var array<int|string, list<string>|string> task definition id => '1' done / '0' open (one or both) */
    #[Url]
    public array $tasks = [];

    public ?string $notice = null;

    public function updated(): void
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
        $this->reset(['q', 'state', 'donor', 'type', 'cities', 'tasks']);
        $this->state = $this->donor = $this->type = [];
        $this->resetPage();
    }

    /** A tab: my tasks, the funded board or the applications board. */
    public function selectTab(string $key): void
    {
        if ($key === 'mine') {
            $this->view = '';
        } elseif (in_array($key, ['f', 'a'], true)) {
            $this->view = 'grid';
            $this->kind = $key;
        }
        $this->resetPage();
    }

    /** Ticks or unticks a cell; `expected` is the state the page showed, so a stale click is refused. */
    public function toggle(int $cell, bool $expected): void
    {
        app(TaskBoardService::class)->toggle(auth()->user(), $cell, $expected, ! $expected);
        $this->notice = __('staff.tasks.saved');
    }

    protected function sortableKeys(): array
    {
        $kind = $this->kind === 'a' ? 'a' : 'f';

        return TaskBoardService::sortKeys(app(TaskBoardService::class)->columns($kind), $kind);
    }

    protected function exportTarget(): array
    {
        return ['task-board', 'tasks.board.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return $this->sortFilters() + ['kind' => $this->kind === 'a' ? 'a' : 'f', 'q' => mb_substr($this->q, 0, 100), 'state' => TaskBoardService::ids($this->state), 'donor' => TaskBoardService::ids($this->donor),
            'type' => TaskBoardService::ids($this->type), 'cities' => array_map('intval', $this->cities), 'tasks' => $this->taskFilters()];
    }

    /** @return array<int|string, list<string>> */
    private function taskFilters(): array
    {
        $out = [];
        foreach ($this->tasks as $id => $flags) {
            $flags = array_values(array_unique(array_filter(array_map('strval', (array) $flags), fn ($f) => in_array($f, ['0', '1'], true))));
            $flags !== [] && $out[$id] = $flags;
        }

        return $out;
    }

    // ---------------------------------------------------------------- the shared list bar (HasPlainListBar)

    /** @return array<string, array{label: string, options: array<int|string, string>, group?: ?string}> */
    protected function plainFilters(): array
    {
        $board = app(TaskBoardService::class);
        $en = app()->isLocale('en');
        $name = fn ($row) => $en && $row->name_en ? $row->name_en : $row->name_ar;
        $options = $board->options($this->kind === 'a' ? 'a' : 'f');
        $filters = [
            'state' => ['label' => __('staff.tasks.state'), 'options' => $options['states']->mapWithKeys(fn ($s) => [$s->id => $name($s)])->all()],
            'donor' => ['label' => __('staff.tasks.donor'), 'options' => $options['donors']->mapWithKeys(fn ($d) => [$d->id => $d->abbreviation ?: $name($d)])->all()],
            'type' => ['label' => __('staff.tasks.type'), 'options' => $options['types']->mapWithKeys(fn ($t) => [$t->id => $name($t)])->all()],
        ];
        foreach ($board->columns($this->kind === 'a' ? 'a' : 'f') as $column) {
            $filters['task-'.$column->id] = ['label' => $column->label, 'group' => __('staff.tasks.task_filters'), 'options' => ['1' => __('staff.tasks.done'), '0' => __('staff.tasks.open')]];
        }

        return $filters;
    }

    protected function plainGet(string $key): array
    {
        if (str_starts_with($key, 'task-')) {
            return array_values(array_map('strval', (array) ($this->tasks[(int) substr($key, 5)] ?? [])));
        }

        return array_values(array_map('strval', array_filter((array) $this->{$key}, fn ($v) => (string) $v !== '')));
    }

    protected function plainSet(string $key, array $values): void
    {
        if (str_starts_with($key, 'task-')) {
            $id = (int) substr($key, 5);
            $values === [] ? $this->tasks = array_diff_key($this->tasks, [$id => 1]) : $this->tasks[$id] = $values;

            return;
        }
        $this->{$key} = $values;
    }

    public function canExportTable(): bool
    {
        $board = app(TaskBoardService::class);
        $account = auth()->user();
        $access = app(AccountAccess::class);

        return $board->cities($account)->contains(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'));
    }

    /** One Excel file with every project the tab, search, cities and filters match (the filters travel through a single-use token). */
    public function exportTable(string $format): void
    {
        abort_unless($this->canExportTable() && $this->view === 'grid', 403);
        $this->exportList('xlsx');
    }

    /** @return list<array{key: string, label: string, count: int, active: bool, tone: ?string}> */
    private function tabs(TaskBoardService $board, bool $mine): array
    {
        $account = auth()->user();
        $filters = $this->filters();

        return [
            ['key' => 'mine', 'label' => __('staff.tasks.mine'), 'count' => (int) $board->mine($account, false)['total'], 'active' => $mine, 'tone' => null],
            ['key' => 'f', 'label' => __('staff.tasks.funded'), 'count' => $board->count($account, ['kind' => 'f'] + $filters), 'active' => ! $mine && $this->kind !== 'a', 'tone' => null],
            ['key' => 'a', 'label' => __('staff.tasks.applications'), 'count' => $board->count($account, ['kind' => 'a'] + $filters), 'active' => ! $mine && $this->kind === 'a', 'tone' => null],
        ];
    }

    public function render(TaskBoardService $board): View
    {
        $mine = $this->view !== 'grid';
        $account = auth()->user();
        $data = $mine ? $board->mine($account) : $board->board($account, $this->filters());
        $tabs = $this->tabs($board, $mine);
        $cities = $mine ? [] : $data['permitted']->mapWithKeys(fn ($c) => [(int) $c->id => app()->isLocale('en') ? $c->name_en : $c->name_ar])->all();
        $listBar = $this->plainBar($tabs, $mine ? (int) $data['total'] : $data['rows']->total(), $this->q, __('staff.tasks.search'), $cities, $this->cities, ! $mine && $this->canExportTable());

        return view('livewire.task-board', $data + ['mine' => $mine, 'tabs' => $tabs, 'listBar' => $listBar]);
    }
}
