<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\RecordsStep;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\FollowUp\FollowBoard;
use App\Services\FollowUp\FollowPath;
use App\Services\FollowUp\MySteps;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The "project follow-up" page (X13.1b, owner 15 Dec 2026; two views since X17.1.5, 28 Dec 2026). "My steps" (tab `mine`): the files
 * whose step waits for the account, grouped by step, one button each; every role but the manager starts there. "All files" (`team`, or
 * `stuck` / `rejected` for one condition): the files standing in the chosen phase, a column per step, ticked in place by whoever may
 * tick the step (FollowPath::canTick). The search may hold a name, so it stays out of the address.
 */
class FollowBoardPage extends Component
{
    use ExportsPrivately;
    use HasPlainListBar;
    use RecordsStep;
    use WithPagination;

    /** Rows of a group of "my steps" before "show the rest". */
    private const GROUP_ROWS = 5;

    #[Url]
    public string $tab = '';

    #[Url]
    public string $phase = '';

    /** Only the files standing at this step ("all files"). */
    #[Url]
    public string $step = '';

    /** "All files": the files that stand in another phase, in the columns of the chosen one (to tick or take back a step out of turn). */
    public bool $others = false;

    /** The groups of "my steps" shown to the last row. @var list<int> */
    public array $opened = [];

    public string $q = '';

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    /** @var list<string> */
    #[Url]
    public array $responsible = [];

    /** @var list<string> */
    #[Url]
    public array $state = [];

    public string $notice = '';

    /** The files as read in this request, per search, cities and states. @var array<string, list<array<string, mixed>>> */
    private array $read = [];

    /** @var ?array<string, array{label: string, options: array<int|string, string>}> the choices of the filters, read once per request */
    private ?array $choices = null;

    private ?Collection $steps = null;

    public function mount(MySteps $my): void
    {
        $account = auth()->user();
        $step = $this->chosenStep();
        $canAct = $my->canAct($account);
        if (! in_array($this->tab, FollowBoard::TABS, true)) {
            $this->tab = $step !== null || app(FollowBoard::class)->manages($account) ? 'team' : 'mine';
        }
        $canAct || $this->tab !== 'mine' || $this->tab = 'team';
        $this->step = $step === null || $this->tab === 'mine' ? '' : (string) $step->id;
        if ($step !== null) {
            $this->phase = $step->phase;
        } elseif (! in_array($this->phase, FollowBoard::PHASES, true)) {
            $this->phase = 'study';
            $this->settlePhase();
        }
    }

    private function chosenStep(): ?object
    {
        return ctype_digit($this->step) ? ($this->steps ??= app(FollowPath::class)->steps())->firstWhere('id', (int) $this->step) : null;
    }

    public function updated(string $property): void
    {
        in_array(explode('.', $property)[0], ['q', 'cities', 'responsible', 'state'], true) && $this->plainReset();
    }

    /** Other files are shown now: back to the first page, in a phase that holds some of them. */
    protected function plainReset(): void
    {
        $this->resetPage();
        $this->settlePhase();
    }

    /** What was just chosen opens on its files: when none stands in the phase on screen, the first phase that has some is shown. */
    private function settlePhase(): void
    {
        if ($this->tab === 'mine' || $this->step !== '') {
            return;
        }
        $phases = array_column(array_column($this->inView($this->files()), 'at'), 'phase');
        if ($phases !== [] && ! in_array($this->phase, $phases, true)) {
            $this->phase = array_values(array_intersect(FollowBoard::PHASES, $phases))[0] ?? $this->phase;
        }
    }

    public function selectTab(string $key): void
    {
        if (! in_array($key, FollowBoard::TABS, true) || ($key === 'mine' && ! app(MySteps::class)->canAct(auth()->user()))) {
            return;
        }
        $this->tab = $key;
        $this->reset(['step', 'others', 'opened']);
        $this->plainReset();
    }

    public function selectPhase(string $phase): void
    {
        if (in_array($phase, FollowBoard::PHASES, true)) {
            $this->phase = $phase;
            $this->reset(['step', 'others']);
            $this->resetPage();
        }
    }

    /** "n here" of a column: only the files standing at the step; pressed again, or its chip removed, every file of the phase. */
    public function pickStep(int $step): void
    {
        $this->step = $this->step === (string) $step ? '' : (string) $step;
        $chosen = $this->chosenStep();
        $chosen === null ? $this->step = '' : $this->phase = $chosen->phase;
        $this->others = false;
        $this->resetPage();
    }

    public function showOthers(bool $on): void
    {
        $this->others = $on;
        $this->step = '';
        $this->resetPage();
    }

    public function openGroup(int $step): void
    {
        $this->opened = array_values(array_unique([...array_map('intval', $this->opened), $step]));
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->plainReset();
    }

    public function clearFilters(): void
    {
        $this->reset(['q', 'cities', 'responsible', 'state', 'askNote']);
        $this->plainReset();
    }

    /** Presses a cell of the table or a button of "my steps" (RecordsStep); `expected` is what the page showed. */
    public function toggle(int $project, int $step, bool $expected): void
    {
        $this->pressStep($project, $step, $expected);
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return ['tab' => $this->tab, 'step' => $this->chosenStep()?->id, 'q' => mb_substr($this->q, 0, 100), 'cities' => array_map('intval', $this->cities),
            'responsible' => array_values(array_map('strval', $this->responsible)), 'state' => array_values(array_map('strval', $this->state))];
    }

    protected function exportTarget(): array
    {
        return ['follow-board', 'follow.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    public function canExportTable(): bool
    {
        $account = auth()->user();
        $access = app(AccountAccess::class);

        return app(FollowBoard::class)->cities($account)->contains(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'));
    }

    public function exportTable(string $format): void
    {
        abort_unless($this->canExportTable(), 403);
        $this->exportList('xlsx');
    }

    // ---------------------------------------------------------------- the filters (HasPlainListBar: the choices and "ask")

    protected function plainFilters(): array
    {
        if ($this->choices !== null) {
            return $this->choices;
        }
        $states = collect(FollowBoard::WORKED_STATES)->mapWithKeys(fn ($s) => [$s => __('follow.board.states.'.str_replace(' ', '_', strtolower($s)))])->all();

        $volunteers = app(FollowBoard::class)->volunteers(auth()->user());

        return $this->choices = [
            // The account's own files first; "no volunteer" last.
            'responsible' => ['label' => __('follow.responsible'), 'options' => [(string) auth()->id() => __('follow.board.my_files')] + array_diff_key($volunteers, [0 => 1]) + [0 => $volunteers[0]]],
            'state' => ['label' => __('follow.desk.state'), 'options' => $states],
        ];
    }

    protected function plainGet(string $key): array
    {
        return array_values(array_map('strval', (array) $this->{$key}));
    }

    protected function plainSet(string $key, array $values): void
    {
        $this->{$key} = $values;
    }

    /**
     * The files of the search, the cities and the states, read once per request; the volunteers are chosen here so that their own counts
     * need no second reading.
     *
     * @return list<array<string, mixed>>
     */
    private function files(bool $everyVolunteer = false): array
    {
        $filters = ['responsible' => []] + $this->filters();
        $rows = $this->read[json_encode([$filters['q'], $filters['cities'], $filters['state']])] ??= app(FollowBoard::class)->files(auth()->user(), $filters);
        $chosen = $this->filters()['responsible'];

        return $everyVolunteer || $chosen === [] ? $rows : array_values(array_filter($rows, fn ($r) => in_array((string) ($r['responsible_id'] ?? 0), $chosen, true)));
    }

    /** @param list<array<string, mixed>> $files @return list<array<string, mixed>> the files of the current view, of every phase */
    private function inView(array $files): array
    {
        return app(MySteps::class)->view(auth()->user(), $files, $this->tab, $this->chosenStep()?->id);
    }

    /** What is chosen, one chip each. @return list<array{key: string, label: string, field: ?string, call: string}> */
    private function chips(array $cities): array
    {
        $chips = [];
        $add = function (string $key, string $label, string $call, ?string $field = null) use (&$chips) {
            $chips[] = ['key' => $key, 'label' => $label, 'field' => $field, 'call' => $call];
        };
        in_array($this->tab, ['stuck', 'rejected'], true) && $add('tab', __('follow.board.tabs.'.$this->tab), "selectTab('team')");
        $step = $this->chosenStep();
        $step === null || $add('step', app()->isLocale('en') && $step->name_en ? $step->name_en : $step->name_ar, "pickStep({$step->id})", __('follow.board.standing'));
        $this->others && $add('others', __('follow.board.others_chip'), 'showOthers(false)');
        foreach ($this->filters()['cities'] as $id) {
            isset($cities[$id]) && $add('city-'.$id, $cities[$id], "toggleCity({$id})");
        }
        foreach ($this->plainFilters() as $key => $filter) {
            foreach ($this->plainGet($key) as $value) {
                isset($filter['options'][$value]) && $add($key.'-'.$value, $key === 'responsible' && $value === '0' ? __('follow.board.nobody') : $filter['options'][$value], "togglePick('{$key}', '{$value}')");
            }
        }

        return $chips;
    }

    public function render(FollowBoard $board, MySteps $my): View
    {
        $account = auth()->user();
        $all = $this->files();
        $canAct = $my->canAct($account);
        $mine = $canAct ? $my->rows($account, $all) : [];
        $filters = $this->filters();
        if ($canAct && $filters['cities'] === [] && $filters['responsible'] === [] && $filters['state'] === [] && trim($filters['q']) === '') {
            $my->remember($account, count($mine));
        }

        $en = app()->isLocale('en');
        $cities = $board->cities($account)->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all();
        $tabs = [];
        foreach ($canAct ? FollowBoard::TABS : array_diff(FollowBoard::TABS, ['mine']) as $key) {
            $tabs[$key] = ['key' => $key, 'label' => __('follow.board.tabs.'.$key), 'count' => count($key === 'mine' ? $mine : $board->inTab($all, $key)), 'active' => $this->tab === $key];
        }
        $ask = $this->askBar(array_values($tabs), $cities, true, true);
        $view = $this->inView($all);
        $chips = $this->chips($cities);
        $exportable = $this->canExportTable() ? array_filter($cities, fn ($id) => app(AccountAccess::class)->check($account, $id, 'reports.export'), ARRAY_FILTER_USE_KEY) : [];

        $data = $this->tab === 'mine' ? $this->myData($my, $view) : $this->allData($board, $my, $all, $view);
        $order = $data['order'];
        unset($data['order']);

        return view('livewire.follow-board', $data + [
            'fileOrder' => app(FileOrder::class)->ofIds($order),
            'canAct' => $canAct, 'tabs' => $tabs, 'canAsk' => $ask['can_ask'], 'cityChoices' => $cities, 'chips' => $chips,
            'chosen' => count(array_filter($chips, fn ($c) => ! in_array($c['key'], ['tab', 'step', 'others'], true))),
            'volunteers' => $this->volunteerChoices($board), 'states' => $this->plainFilters()['state'], 'proofWindow' => $this->proofWindow(),
            'exportCount' => $exportable === [] ? null : count(array_filter($view, fn ($r) => isset($exportable[$r['city_id']]))),
        ]);
    }

    /** @param list<array<string, mixed>> $view @return array<string, mixed> "my steps": the groups, each with its first rows */
    private function myData(MySteps $my, array $view): array
    {
        $account = auth()->user();
        $all = $my->groups($view);
        $groups = array_map(function (array $g) use ($my, $account) {
            $shown = in_array($g['id'], array_map('intval', $this->opened), true) ? $g['rows'] : array_slice($g['rows'], 0, self::GROUP_ROWS);

            return ['total' => count($g['rows']), 'rows' => array_map(fn ($r) => $r + ['action' => $my->action($account, $r)], $shown)] + $g;
        }, $all);

        return ['order' => array_column(array_merge(...array_column($all, 'rows')), 'id'), 'groups' => $groups, 'longest' => MySteps::longest($view)];
    }

    /**
     * "All files": the phases with the files standing in each, the bands of roles, the columns and one page of rows.
     *
     * @param  list<array<string, mixed>>  $all  every file of the filters
     * @param  list<array<string, mixed>>  $view  those of the tab and the step
     * @return array<string, mixed>
     */
    private function allData(FollowBoard $board, MySteps $my, array $all, array $view): array
    {
        $account = auth()->user();
        // The counts of the columns stay when one step is chosen: each opens its own files.
        $inTab = $this->step === '' ? $view : $board->inTab($all, $this->tab);
        $phases = array_fill_keys(FollowBoard::PHASES, 0);
        $here = [];
        foreach ($inTab as $r) {
            $phases[$r['at']['phase']]++;
            $here[$r['at']['id']] = ($here[$r['at']['id']] ?? 0) + 1;
        }
        $rows = $this->step !== '' ? $view : array_values(array_filter($view, fn ($r) => ($r['at']['phase'] === $this->phase) !== $this->others));
        $pages = max(1, (int) ceil(count($rows) / FollowBoard::PER_PAGE));
        $page = min(max(1, (int) $this->getPage()), $pages);
        $shown = array_map(fn ($r) => $r + ['cells' => $board->cells($account, $r, $this->phase)],
            array_slice($rows, ($page - 1) * FollowBoard::PER_PAGE, FollowBoard::PER_PAGE));

        $roles = $board->cities($account)->flatMap(fn ($c) => app(AccessRoles::class)->roles($account, (int) $c->id))->unique()->all();
        $bands = [];
        $columns = $board->columns($this->phase);
        foreach ($columns as $i => $c) {
            $c->here = $here[$c->id] ?? 0;
            $c->own = $c->role !== null && in_array($c->role, $roles, true);
            // Neighbouring steps of one role share one band.
            $c->first = $i === 0 || $columns[$i - 1]->role !== $c->role;
            $c->first ? $bands[] = ['role' => $c->role, 'own' => $c->own, 'span' => 1] : $bands[array_key_last($bands)]['span']++;
        }

        return ['order' => array_column($rows, 'id'), 'rows' => $shown, 'total' => count($rows), 'page' => $page, 'pages' => $pages, 'phases' => $phases, 'columns' => $columns, 'bands' => $bands,
            'elsewhere' => $this->step === '' && ! $this->others ? count($view) - count($rows) : 0,
            'stuck' => count($board->inTab($all, 'stuck')), 'rejected' => count($board->inTab($all, 'rejected'))];
    }

    /**
     * The volunteers of the files in view (the account itself first, "no volunteer" last), each with the files its choice shows and how
     * many are stuck; a chosen one stays even without files.
     *
     * @return list<array{id: string, name: string, files: int, stuck: int, on: bool}>
     */
    private function volunteerChoices(FollowBoard $board): array
    {
        $chosen = $this->filters()['responsible'];
        $me = (string) auth()->id();
        $counts = collect($board->team($this->inView($this->files(true))))->keyBy('id');
        $out = [];
        foreach ($this->plainFilters()['responsible']['options'] as $id => $name) {
            $id = (string) $id;
            $own = $counts[$id] ?? null;
            if ($own !== null || in_array($id, $chosen, true) || $id === $me) {
                $out[] = ['id' => $id, 'name' => $id === '0' ? __('follow.board.nobody') : $name, 'files' => $own['files'] ?? 0, 'stuck' => $own['stuck'] ?? 0, 'on' => in_array($id, $chosen, true)];
            }
        }

        return $out;
    }
}
