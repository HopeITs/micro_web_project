<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\ActsOnRows;
use App\Livewire\Concerns\EasesSearching;
use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\OnOneFile;
use App\Services\AccountAccess;
use App\Services\Agenda\ActivityProof;
use App\Services\Agenda\Agenda;
use App\Services\Queues\LegalQueue;
use App\Services\Queues\LogisticsQueue;
use App\Support\AccountLabel;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The team agenda page (X13.2): a month calendar, the sheet of the chosen day and the form to add or change an activity. Tabs: the
 * account's own activities or the whole team's; filters by kind, status, inside/outside and volunteer; one Excel file of the month.
 * X17.3.4: drawn as a list (<x-list.plain>); the month is a calendar with the chosen day under it, or one list of all its activities.
 * X17.3.6: "done" on several activities at once, with undo (ActsOnRows).
 * Every rule (who sees, who changes, the link to the follow-up path) is in App\Services\Agenda\Agenda.
 */
class AgendaPage extends Component
{
    use ActsOnRows;
    use EasesSearching;
    use ExportsPrivately;
    use HasPlainListBar;
    use OnOneFile;
    use WithPagination;

    /** Rows of one page of the month's list. */
    private const PER_PAGE = 50;

    /** The columns the list may be ordered by. */
    private const SORTS = ['when', 'kind', 'project', 'assignee', 'where', 'status'];

    #[Url]
    public string $month = '';

    #[Url]
    public string $day = '';

    #[Url]
    public string $tab = 'mine';

    /** The month as a calendar with the sheet of one day, or as one list. */
    #[Url(except: 'cal')]
    public string $look = 'cal';

    #[Url(except: 'when')]
    public string $sort = 'when';

    #[Url(except: 'asc')]
    public string $dir = 'asc';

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

    /** What the automatic update changed when the page opened (A1 + A2), shown until dismissed. @var array{done: list<array<string, mixed>>, created: list<array<string, mixed>>} */
    public array $auto = ['done' => [], 'created' => []];

    /** The «done» window asking for the activity's record: null closed. @var ?array<string, mixed> */
    public ?array $proofWin = null;

    /** What is typed in the project box of the form. */
    public string $projectQ = '';

    /** The committee window: null closed, else the activity and the result chosen. @var ?array<string, mixed> */
    public ?array $decision = null;

    public function mount(): void
    {
        // Records saved anywhere since the last visit: their activities become done, or are created (announced on the page).
        $agenda = app(Agenda::class);
        $this->auto = app(ActivityProof::class)->sync(auth()->user(), $agenda->cities(auth()->user())->pluck('id')->map(fn ($i) => (int) $i)->all(), $agenda);
        $this->month = preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $this->month) === 1 ? $this->month : now()->format('Y-m');
        $this->day = $this->validDay($this->day) ? $this->day : (now()->format('Y-m') === $this->month ? now()->toDateString() : $this->month.'-01');
        in_array($this->tab, ['mine', 'team'], true) || $this->tab = 'mine';
        in_array($this->look, ['cal', 'list'], true) || $this->look = 'cal';
        in_array($this->sort, self::SORTS, true) || $this->sort = 'when';
        in_array($this->dir, ['asc', 'desc'], true) || $this->dir = 'asc';
        // After the day is known: from the project page's "add activity": the form opens with that project and its next activity.
        $for = request()->integer('project');
        if ($for > 0 && app(Agenda::class)->canAdd(auth()->user())) {
            $this->add(null, $for);
        }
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
        $this->resetPage();
    }

    public function today(): void
    {
        $this->month = now()->format('Y-m');
        $this->day = now()->toDateString();
        $this->resetPage();
    }

    public function show(string $look): void
    {
        in_array($look, ['cal', 'list'], true) && $this->look = $look;
        $this->resetPage();
    }

    /** The order chosen in a column name or on a phone: `kind` ascending, `-kind` descending, '' by date and time. */
    public function sortTo(string $value): void
    {
        $key = ltrim($value, '-');
        if ($value === '' || in_array($key, self::SORTS, true)) {
            $this->sort = $value === '' ? 'when' : $key;
            $this->dir = str_starts_with($value, '-') ? 'desc' : 'asc';
            $this->resetPage();
        }
    }

    /** "Remove" in the menu of a column name. */
    public function setColumnFilter(string $key, string $value = ''): void
    {
        $value === '' && $this->removeFilter($key);
    }

    public function updated(string $property): void
    {
        in_array($property, ['q', 'cities'], true) && $this->resetPage();
    }

    public function pickDay(string $day): void
    {
        $this->validDay($day) && $this->day = $day;
    }

    public function selectTab(string $key): void
    {
        in_array($key, ['mine', 'team'], true) && $this->tab = $key;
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
        $this->reset(['q', 'file', 'cities', 'kind', 'status', 'place', 'assignee']);
        $this->resetPage();
    }

    // ---------------------------------------------------------------- the form

    public function add(?string $day = null, ?int $project = null): void
    {
        abort_unless(app(Agenda::class)->canAdd(auth()->user()), 403);
        $cities = app(AccountAccess::class)->cities(auth()->user(), 'tasks.manage');
        $this->resetErrorBag();
        $this->editing = 0;
        $this->form = ['kind_id' => '', 'on_date' => $day !== null && $this->validDay($day) ? $day : $this->day, 'starts_at' => '', 'ends_at' => '', 'project_id' => '', 'project_label' => '',
            'city_id' => $cities->count() === 1 ? (string) $cities->first()->id : '', 'place' => '', 'status' => 'scheduled', 'result' => '', 'note' => '', 'team' => [(string) auth()->id()]];
        $this->projectQ = '';
        $project !== null && $this->pickProject($project);
    }

    public function edit(int $id): void
    {
        $row = app(Agenda::class)->find(auth()->user(), $id);
        abort_unless($row !== null && $row['can_edit'], 403);
        $this->resetErrorBag();
        $this->editing = $id;
        $this->form = ['kind_id' => (string) $row['kind_id'], 'on_date' => $row['on_date'], 'starts_at' => (string) $row['starts_at'], 'ends_at' => (string) $row['ends_at'],
            'project_id' => (string) ($row['project_id'] ?? ''), 'project_label' => (string) $row['project'], 'city_id' => (string) $row['city_id'], 'place' => (string) $row['place'], 'status' => $row['stored_status'],
            'result' => (string) $row['result'], 'note' => (string) $row['note'], 'team' => array_map(fn ($t) => (string) $t['id'], $row['team'])];
        $this->projectQ = '';
    }

    public function cancel(): void
    {
        $this->editing = null;
        $this->form = [];
        $this->projectQ = '';
        $this->resetErrorBag();
    }

    public function save(): void
    {
        abort_if($this->editing === null, 422);
        $saved = app(Agenda::class)->save(auth()->user(), $this->form, $this->editing === 0 ? null : $this->editing);
        $this->notice = $saved['step'] === null ? __('agenda.saved') : __('agenda.saved_step', ['step' => $saved['step']]);
        $saved['queue'] !== null && $this->notice .= ' '.__('queues.'.$saved['queue'].'.added_auto');
        $day = (string) $this->form['on_date'];
        $this->month = substr($day, 0, 7);
        $this->day = $day;
        $this->cancel();
    }

    public function dismissAuto(): void
    {
        $this->auto = ['done' => [], 'created' => []];
    }

    /** The record is missing: the «done» window asks for it (B1) or sends to its page (B2). */
    private function needsRecord(int $id): bool
    {
        $agenda = app(Agenda::class);
        $row = $agenda->find(auth()->user(), $id);
        if ($row === null || $row['project_id'] === null) {
            return false;
        }
        $proofs = app(ActivityProof::class);
        $proof = $proofs->proofOf($agenda->kinds()->firstWhere('id', $row['kind_id']) ?? (object) ['follow_step_id' => null]);
        if ($proof === null || $proofs->has($row['project_id'], $proof)) {
            return false;
        }
        $this->resetErrorBag();
        $this->proofWin = ['id' => $id, 'proof' => $proof, 'data' => $proofs->window(auth()->user(), $row, $proof, true)['defaults']];

        return true;
    }

    public function closeProof(): void
    {
        $this->proofWin = null;
        $this->resetErrorBag();
    }

    /** Records what the window asked for (into the checklist), then marks the activity done. */
    public function saveProof(): void
    {
        abort_if($this->proofWin === null, 422);
        $this->resetErrorBag();
        $agenda = app(Agenda::class);
        $row = $agenda->find(auth()->user(), (int) $this->proofWin['id']);
        abort_unless($row !== null && $row['can_edit'], 403);
        $recorded = app(ActivityProof::class)->fill(auth()->user(), $row, (string) $this->proofWin['proof'], (array) $this->proofWin['data']);
        $this->proofWin = null;
        $this->edit((int) $row['id']);
        $this->form['status'] = 'done';
        $this->save();
        $this->notice = __('agenda.proof.recorded', ['record' => $recorded]).' '.$this->notice;
    }

    /** Marks an activity done from the day sheet (the same save, so the step of the path is ticked too); a committee or a missing record opens its window first. */
    public function markDone(int $id): void
    {
        if ($this->committeeOrRecord($id)) {
            return;
        }
        $this->edit($id);
        $this->form['status'] = 'done';
        $this->save();
    }

    /** A committee opens its result window; an activity without its record opens the record window. */
    private function committeeOrRecord(int $id): bool
    {
        $window = app(Agenda::class)->committeeWindow(auth()->user(), $id);
        if ($window !== null) {
            $this->resetErrorBag();
            $this->decision = ['id' => $id, 'result' => $window['results'][0], 'reason_id' => '', 'note' => '', 'recheck' => '', 'donor_id' => (string) ($window['donor_id'] ?? '')];

            return true;
        }

        return $this->needsRecord($id);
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
        return (int) ($this->form['city_id'] ?? 0);
    }

    /**
     * A project chosen in the form (from the search or the suggestions): its city, its responsible volunteer on the team, the kind of
     * its next step when no kind is chosen yet, and where the activity happens.
     */
    public function pickProject(int $id): void
    {
        abort_if($this->editing === null, 422);
        $agenda = app(Agenda::class);
        $facts = $agenda->projectFacts(auth()->user(), $id);
        if ($facts === null) {
            $this->addError('form.project', __('agenda.errors.project'));

            return;
        }
        $this->resetErrorBag('form.project');
        $this->form['project_id'] = (string) $facts['id'];
        $this->form['project_label'] = $facts['label'];
        $this->form['city_id'] = (string) $facts['city_id'];
        $this->projectQ = '';
        if (($this->form['kind_id'] ?? '') === '' && $facts['next_kind_id'] !== null) {
            $this->form['kind_id'] = (string) $facts['next_kind_id'];
        }
        $candidates = $agenda->candidates($facts['city_id'])->pluck('id')->map(fn ($i) => (string) $i)->all();
        $team = array_values(array_intersect(array_map('strval', $this->form['team'] ?? []), $candidates));
        if ($facts['responsible_id'] !== null && in_array((string) $facts['responsible_id'], $candidates, true) && ! in_array((string) $facts['responsible_id'], $team, true)) {
            $team[] = (string) $facts['responsible_id'];
        }
        $this->form['team'] = $team;
        $this->suggestPlace();
    }

    public function clearProject(): void
    {
        $this->form['project_id'] = '';
        $this->form['project_label'] = '';
    }

    public function toggleMember(int $id): void
    {
        $team = array_map('strval', $this->form['team'] ?? []);
        $this->form['team'] = in_array((string) $id, $team, true) ? array_values(array_diff($team, [(string) $id])) : [...$team, (string) $id];
    }

    /** The kind or the start time changed: fill the place and the end time when they are still empty. */
    public function updatedForm(mixed $value, string $key): void
    {
        if ($key === 'kind_id') {
            $this->suggestPlace();
        }
        if ($key === 'starts_at' && ($this->form['ends_at'] ?? '') === '' && preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', (string) $value) === 1) {
            $end = Carbon::createFromFormat('H:i', (string) $value)->addHour();
            $this->form['ends_at'] = $end->format('H:i') > (string) $value ? $end->format('H:i') : '23:59';
        }
    }

    private function suggestPlace(): void
    {
        if (($this->form['place'] ?? '') !== '' || ($this->form['project_id'] ?? '') === '' || ($this->form['kind_id'] ?? '') === '') {
            return;
        }
        $agenda = app(Agenda::class);
        $kind = $agenda->kinds()->firstWhere('id', (int) $this->form['kind_id']);
        $facts = $agenda->projectFacts(auth()->user(), (int) $this->form['project_id']);
        $place = $kind === null || $facts === null ? null : $agenda->suggestPlace($kind, $facts);
        $place !== null && $this->form['place'] = $place;
    }

    // ---------------------------------------------------------------- the committee window

    public function closeDecision(): void
    {
        $this->decision = null;
        $this->resetErrorBag();
    }

    public function saveDecision(): void
    {
        abort_if($this->decision === null, 422);
        $d = $this->decision;
        try {
            $done = app(Agenda::class)->decide(auth()->user(), (int) $d['id'], (string) $d['result'], (int) $d['reason_id'] ?: null, (string) $d['note'],
                (int) $d['donor_id'] ?: null, (string) $d['recheck']);
        } catch (ValidationException $e) {
            // The state rules answer on state_id / donor_id / responsible_id: show them in the window.
            foreach ($e->errors() as $key => $messages) {
                $this->addError(str_starts_with($key, 'decision.') ? $key : 'decision.'.($key === 'donor_id' ? 'donor_id' : 'result'), $messages[0]);
            }

            return;
        }
        $this->notice = ($done['state'] === null ? ($done['step'] === null ? __('agenda.saved') : __('agenda.saved_step', ['step' => $done['step']]))
            : __('agenda.committee.saved', ['state' => $done['state']]))
            .($done['filled'] === null ? '' : ' '.__('agenda.proof.auto_filled', ['record' => $done['filled']]));
        $this->decision = null;
    }

    // ---------------------------------------------------------------- "done" on several activities (X17.3.6)

    protected function rowActions(): array
    {
        return app(Agenda::class)->canAdd(auth()->user()) ? ['done' => ['label' => __('agenda.mark_done'), 'short' => __('agenda.mark_done'), 'icon' => 'check']] : [];
    }

    protected function actedTable(): string
    {
        return 'activities';
    }

    protected function pickScope(): string
    {
        return (string) json_encode([$this->filters(), $this->look, $this->look === 'cal' ? $this->day : null]);
    }

    protected function pickableIds(): array
    {
        $rows = $this->monthRows()[$this->tab === 'mine' ? 'mine' : 'all'];

        return array_column($this->look === 'cal' ? array_filter($rows, fn ($r) => $r['on_date'] === $this->day) : $rows, 'id');
    }

    protected function rowsToAct(array $ids): array
    {
        return array_column(app(Agenda::class)->many(auth()->user(), $ids), null, 'id');
    }

    protected function actedName(array $row): string
    {
        return $row['kind'].' '.($row['project'] ?? $row['on_date']);
    }

    /**
     * Left to their own button: a committee (it needs its decision), an activity without its complete record, and the kinds that carry a row of
     * the lawyer's or the logistics queue with them, because taking "done" back would open a second row there.
     */
    protected function misfits(string $action, array $rows): array
    {
        $agenda = app(Agenda::class);
        $proofs = app(ActivityProof::class);
        $kinds = $agenda->kinds()->keyBy('id');
        $proven = $proofs->proven(array_values(array_unique(array_filter(array_column($rows, 'project_id')))));
        $out = [];
        foreach ($rows as $id => $r) {
            $kind = $kinds[$r['kind_id']] ?? null;
            $proof = $kind === null || $r['project_id'] === null ? null : $proofs->proofOf($kind);
            $why = match (true) {
                ! $r['can_edit'] => __('row_actions.left.no_right'),
                $kind === null, ! in_array($r['stored_status'], Agenda::OPEN, true), $r['by_step'] => __('row_actions.left.state'),
                $r['project_id'] !== null && $agenda->committee($r['kind_id']) !== null => __('row_actions.left.committee'),
                $r['project_id'] !== null && (isset(LegalQueue::FROM_ACTIVITY[$kind->name_ar]) || in_array($kind->name_ar, LogisticsQueue::FROM_ACTIVITY, true)) => __('row_actions.left.queue'),
                $proof !== null && ! isset($proven[$proof][$r['project_id']]) => __('row_actions.left.record', ['record' => __('agenda.proof.labels.'.$proof)]),
                default => null,
            };
            $why === null || $out[$id] = $why;
        }

        return $out;
    }

    protected function actOnRow(string $action, int $id): array
    {
        // Read again: it may have changed since the rows were ticked.
        $row = app(Agenda::class)->find(auth()->user(), $id) ?? abort(404);
        $why = $this->misfits($action, [$id => $row])[$id] ?? null;
        $why === null || throw ValidationException::withMessages(['picked' => $why]);
        $this->saveStatus($row, 'done');

        return ['status' => $row['stored_status']];
    }

    protected function undoOnRow(string $action, int $id, array $was): void
    {
        $this->saveStatus(app(Agenda::class)->find(auth()->user(), $id) ?? abort(404), $was['status']);
    }

    /** The same save as the form, with another status: the step of the path follows. */
    private function saveStatus(array $row, string $status): void
    {
        app(Agenda::class)->save(auth()->user(), ['status' => $status, 'team' => array_column($row['team'], 'id')]
            + array_intersect_key($row, array_flip(['kind_id', 'on_date', 'starts_at', 'ends_at', 'project_id', 'city_id', 'place', 'result', 'note'])), $row['id']);
    }

    /** @return array{all: list<array<string, mixed>>, mine: list<array<string, mixed>>} the activities of the month with the conditions */
    private function monthRows(): array
    {
        $account = auth()->user();
        $filters = $this->filters();
        $all = app(Agenda::class)->between($account, ...[...Agenda::days($this->month, $filters), $filters]);

        return ['all' => $all, 'mine' => array_values(array_filter($all, fn ($r) => in_array((int) $account->id, array_column($r['team'], 'id'), true)))];
    }

    // ---------------------------------------------------------------- list bar and export

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return ['tab' => $this->tab, 'month' => $this->month, 'look' => $this->look, 'project' => $this->file, 'q' => mb_substr($this->q, 0, 100), 'cities' => array_map('intval', $this->cities),
            'kind' => array_values(array_map('strval', $this->kind)), 'status' => array_values(array_map('strval', $this->status)),
            'place' => array_values(array_map('strval', $this->place)), 'assignee' => array_values(array_map('strval', $this->assignee))];
    }

    protected function lastProperties(): array
    {
        return ['q', 'cities', 'kind', 'status', 'place', 'assignee'];
    }

    protected function countMatching(): int
    {
        return count($this->monthRows()[$this->tab === 'mine' ? 'mine' : 'all']);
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
            ->whereIn('a.city_id', $cities)->whereNull('a.deleted_at')->distinct()->orderBy('w.username')->get(['w.id', 'w.username', 'w.display_name_ar'])
            ->mapWithKeys(fn ($w) => [$w->id => AccountLabel::of($w->username, $w->display_name_ar)]);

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

    /** @param  list<array<string, mixed>>  $rows  in the order of their date and time */
    private function ordered(array $rows): array
    {
        $words = fn (array $r): string => match ($this->sort) {
            'kind' => $r['kind'],
            'project' => (string) $r['project'],
            'assignee' => implode(' ', array_column($r['team'], 'name')),
            'where' => (string) $r['place'],
            'status' => (string) array_search($r['status'], Agenda::STATUSES, true),
            default => $r['on_date'].' '.($r['starts_at'] ?? '99:99'),
        };
        // An activity without the value stays last either way.
        [$with, $without] = collect($rows)->partition(fn ($r) => $words($r) !== '');

        return [...$with->sortBy($words, SORT_NATURAL | SORT_FLAG_CASE, $this->dir === 'desc')->values()->all(), ...$without->values()->all()];
    }

    public function render(Agenda $agenda): View
    {
        $account = auth()->user();
        $first = $this->month.'-01';
        $this->keepPicked();
        ['all' => $all, 'mine' => $mine] = $this->monthRows();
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
        $form = ['found' => [], 'suggested' => [], 'facts' => null, 'kind' => null];
        if ($this->editing !== null) {
            $form['kind'] = ($this->form['kind_id'] ?? '') === '' ? null : $agenda->kinds()->firstWhere('id', (int) $this->form['kind_id']);
            if (($this->form['project_id'] ?? '') !== '') {
                $form['facts'] = $agenda->projectFacts($account, (int) $this->form['project_id']);
            } elseif (trim($this->projectQ) !== '') {
                $form['found'] = $agenda->searchProjects($account, $this->projectQ);
            } elseif ($form['kind'] === null || $form['kind']->needs_project) {
                $form['suggested'] = $agenda->suggestions($account, $form['kind']?->id === null ? null : (int) $form['kind']->id);
            }
        }
        $window = $this->decision === null ? null : $agenda->committeeWindow($account, (int) $this->decision['id']);
        $proofWindow = null;
        if ($this->proofWin !== null && ($proofRow = $agenda->find($account, (int) $this->proofWin['id'])) !== null) {
            $proofWindow = app(ActivityProof::class)->window($account, $proofRow, (string) $this->proofWin['proof']) + ['activity' => $proofRow];
        }
        $counts = array_count_values(array_column($rows, 'status'));
        if ($this->look === 'list') {
            $page = min(max(1, $this->getPage()), max(1, (int) ceil(count($rows) / self::PER_PAGE)));
            $shown = new LengthAwarePaginator(array_slice($this->ordered($rows), ($page - 1) * self::PER_PAGE, self::PER_PAGE), count($rows), self::PER_PAGE, $page);
        } else {
            $shown = $this->ordered($byDay[$this->day] ?? []);
        }

        return view('livewire.agenda-page', [
            'fileOrder' => app(FileOrder::class)->ofIds(array_column($this->ordered($this->look === 'list' ? $rows : $byDay[$this->day] ?? []), 'project_id')),
            'always' => $this->file !== null && $this->look === 'list',
            'pickActions' => $acts = $this->rowActions(), 'ticks' => $acts !== [] || $listBar['can_export'], 'weeks' => Agenda::weeks($this->month), 'byDay' => $byDay, 'dayRows' => $shown, 'total' => count($rows), 'listBar' => $listBar,
            'monthName' => Carbon::createFromFormat('Y-m-d', $first)->locale(app()->getLocale() === 'ar' ? 'ar_SY' : 'en')->translatedFormat('F Y'),
            'kinds' => $agenda->kinds(), 'canAdd' => $agenda->canAdd($account), 'counts' => $counts,
            'manageCities' => app(AccountAccess::class)->cities($account, 'tasks.manage')->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all(),
            'candidates' => $formCity === 0 ? collect() : $agenda->candidates($formCity), 'today' => now()->toDateString(),
            'smart' => $form, 'window' => $window, 'proofWindow' => $proofWindow,
        ]);
    }
}
