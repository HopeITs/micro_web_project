<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasPlainListBar;
use App\Services\AccountAccess;
use App\Services\Agenda\Agenda;
use App\Services\ProjectNumberAllocator;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The team agenda page (X13.2): a month calendar, the sheet of the chosen day and the form to add or change an activity. Tabs: the
 * account's own activities or the whole team's; filters by kind, status, inside/outside and volunteer; one Excel file of the month.
 * Every rule (who sees, who changes, the link to the follow-up path) is in App\Services\Agenda\Agenda.
 */
class AgendaPage extends Component
{
    use ExportsPrivately;
    use HasPlainListBar;

    #[Url]
    public string $month = '';

    #[Url]
    public string $day = '';

    #[Url]
    public string $tab = 'mine';

    public string $q = '';

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    /** @var list<string> */
    #[Url]
    public array $kind = [];

    /** @var list<string> */
    #[Url]
    public array $status = [];

    /** @var list<string> */
    #[Url]
    public array $place = [];

    /** @var list<string> */
    #[Url]
    public array $assignee = [];

    /** The form: null closed, 0 a new activity, otherwise the activity changed. */
    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public string $notice = '';

    public function mount(): void
    {
        $this->month = preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $this->month) === 1 ? $this->month : now()->format('Y-m');
        $this->day = $this->validDay($this->day) ? $this->day : (now()->format('Y-m') === $this->month ? now()->toDateString() : $this->month.'-01');
        in_array($this->tab, ['mine', 'team'], true) || $this->tab = 'mine';
    }

    private function validDay(string $day): bool
    {
        return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day) === 1 && str_starts_with($day, $this->month);
    }

    public function shiftMonth(int $by): void
    {
        $month = Carbon::createFromFormat('Y-m-d', $this->month.'-01')->addMonths($by > 0 ? 1 : -1);
        $this->month = $month->format('Y-m');
        $this->day = $month->format('Y-m-d');
    }

    public function today(): void
    {
        $this->month = now()->format('Y-m');
        $this->day = now()->toDateString();
    }

    public function pickDay(string $day): void
    {
        $this->validDay($day) && $this->day = $day;
    }

    public function selectTab(string $key): void
    {
        in_array($key, ['mine', 'team'], true) && $this->tab = $key;
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
    }

    public function clearFilters(): void
    {
        $this->reset(['q', 'cities', 'kind', 'status', 'place', 'assignee']);
    }

    // ---------------------------------------------------------------- the form

    public function add(?string $day = null): void
    {
        abort_unless(app(Agenda::class)->canAdd(auth()->user()), 403);
        $cities = app(AccountAccess::class)->cities(auth()->user(), 'tasks.manage');
        $this->resetErrorBag();
        $this->editing = 0;
        $this->form = ['kind_id' => '', 'on_date' => $day !== null && $this->validDay($day) ? $day : $this->day, 'starts_at' => '', 'ends_at' => '', 'project' => '',
            'city_id' => $cities->count() === 1 ? (string) $cities->first()->id : '', 'place' => '', 'status' => 'scheduled', 'result' => '', 'note' => '', 'team' => [(string) auth()->id()]];
    }

    public function edit(int $id): void
    {
        $row = app(Agenda::class)->find(auth()->user(), $id);
        abort_unless($row !== null && $row['can_edit'], 403);
        $this->resetErrorBag();
        $this->editing = $id;
        $this->form = ['kind_id' => (string) $row['kind_id'], 'on_date' => $row['on_date'], 'starts_at' => (string) $row['starts_at'], 'ends_at' => (string) $row['ends_at'],
            'project' => (string) $row['project'], 'city_id' => (string) $row['city_id'], 'place' => (string) $row['place'], 'status' => $row['stored_status'],
            'result' => (string) $row['result'], 'note' => (string) $row['note'], 'team' => array_map(fn ($t) => (string) $t['id'], $row['team'])];
    }

    public function cancel(): void
    {
        $this->editing = null;
        $this->form = [];
        $this->resetErrorBag();
    }

    public function save(): void
    {
        abort_if($this->editing === null, 422);
        $saved = app(Agenda::class)->save(auth()->user(), $this->form, $this->editing === 0 ? null : $this->editing);
        $this->notice = $saved['step'] === null ? __('agenda.saved') : __('agenda.saved_step', ['step' => $saved['step']]);
        $day = (string) $this->form['on_date'];
        $this->month = substr($day, 0, 7);
        $this->day = $day;
        $this->cancel();
    }

    /** Marks an activity done from the day sheet (the same save, so the step of the path is ticked too). */
    public function markDone(int $id): void
    {
        $this->edit($id);
        $this->form['status'] = 'done';
        $this->save();
    }

    public function delete(int $id): void
    {
        app(Agenda::class)->delete(auth()->user(), $id);
        $this->notice = __('agenda.deleted');
        $this->editing === $id && $this->cancel();
    }

    /** The city whose volunteers the form offers: the project's city, else the chosen city. */
    private function formCity(): int
    {
        $parsed = ProjectNumberAllocator::parse((string) ($this->form['project'] ?? ''));
        if ($parsed !== null && $parsed[0] !== null) {
            $city = DB::table('cities')->where('code', $parsed[0])->value('id');
            if ($city !== null && app(AccountAccess::class)->check(auth()->user(), (int) $city, 'tasks.manage')) {
                return (int) $city;
            }
        }

        return (int) ($this->form['city_id'] ?? 0);
    }

    // ---------------------------------------------------------------- list bar and export

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return ['tab' => $this->tab, 'month' => $this->month, 'q' => mb_substr($this->q, 0, 100), 'cities' => array_map('intval', $this->cities),
            'kind' => array_values(array_map('strval', $this->kind)), 'status' => array_values(array_map('strval', $this->status)),
            'place' => array_values(array_map('strval', $this->place)), 'assignee' => array_values(array_map('strval', $this->assignee))];
    }

    protected function exportTarget(): array
    {
        return ['agenda', 'agenda.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    public function canExportTable(): bool
    {
        $account = auth()->user();
        $access = app(AccountAccess::class);

        return app(Agenda::class)->cities($account)->contains(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'));
    }

    public function exportTable(string $format): void
    {
        abort_unless($this->canExportTable(), 403);
        $this->exportList('xlsx');
    }

    protected function plainFilters(): array
    {
        $agenda = app(Agenda::class);
        $cities = $agenda->cities(auth()->user())->pluck('id')->all();
        $people = DB::table('activity_assignees as aa')->join('activities as a', 'a.id', '=', 'aa.activity_id')->join('web_accounts as w', 'w.id', '=', 'aa.account_id')
            ->whereIn('a.city_id', $cities)->whereNull('a.deleted_at')->distinct()->orderBy('w.username')->pluck('w.username', 'w.id');

        return [
            'kind' => ['label' => __('agenda.kind'), 'options' => $agenda->kinds()->mapWithKeys(fn ($k) => [(string) $k->id => $k->name])->all()],
            'status' => ['label' => __('agenda.status_label'), 'options' => collect(Agenda::STATUSES)->mapWithKeys(fn ($s) => [$s => __('agenda.status.'.$s)])->all()],
            'place' => ['label' => __('agenda.inside_outside'), 'options' => ['internal' => __('agenda.places.internal'), 'external' => __('agenda.places.external')]],
            'assignee' => ['label' => __('agenda.team'), 'options' => $people->mapWithKeys(fn ($n, $id) => [(string) $id => $n])->all()],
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

    public function render(Agenda $agenda): View
    {
        $account = auth()->user();
        $first = $this->month.'-01';
        $last = Carbon::createFromFormat('Y-m-d', $first)->endOfMonth()->toDateString();
        $filters = $this->filters();
        $all = $agenda->between($account, $first, $last, $filters);
        $mine = array_values(array_filter($all, fn ($r) => in_array((int) $account->id, array_column($r['team'], 'id'), true)));
        $rows = $this->tab === 'mine' ? $mine : $all;
        $byDay = [];
        foreach ($rows as $r) {
            $byDay[$r['on_date']][] = $r;
        }
        $tabs = [
            ['key' => 'mine', 'label' => __('agenda.tabs.mine'), 'count' => count($mine), 'active' => $this->tab === 'mine', 'tone' => null],
            ['key' => 'team', 'label' => __('agenda.tabs.team'), 'count' => count($all), 'active' => $this->tab === 'team', 'tone' => null],
        ];
        $en = app()->isLocale('en');
        $cities = $agenda->cities($account)->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all();
        $listBar = $this->plainBar($tabs, count($rows), $this->q, __('agenda.search'), $cities, $this->cities, $this->canExportTable());
        $formCity = $this->editing === null ? 0 : $this->formCity();
        $counts = array_count_values(array_column($rows, 'status'));

        return view('livewire.agenda-page', [
            'weeks' => Agenda::weeks($this->month), 'byDay' => $byDay, 'dayRows' => $byDay[$this->day] ?? [], 'listBar' => $listBar,
            'monthName' => Carbon::createFromFormat('Y-m-d', $first)->locale(app()->getLocale() === 'ar' ? 'ar_SY' : 'en')->translatedFormat('F Y'),
            'kinds' => $agenda->kinds(), 'canAdd' => $agenda->canAdd($account), 'counts' => $counts,
            'manageCities' => app(AccountAccess::class)->cities($account, 'tasks.manage')->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all(),
            'candidates' => $formCity === 0 ? collect() : $agenda->candidates($formCity), 'today' => now()->toDateString(),
        ]);
    }
}
