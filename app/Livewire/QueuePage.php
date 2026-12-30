<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\ActsOnRows;
use App\Livewire\Concerns\EasesSearching;
use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\FiltersInColumns;
use App\Livewire\Concerns\HasCalendar;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\OnOneFile;
use App\Livewire\Concerns\OrdersRows;
use App\Livewire\Concerns\PicksProject;
use App\Services\AccountAccess;
use App\Services\Agenda\ActivityProof;
use App\Services\Papers\PaperSettings;
use App\Services\Queues\FundingTranches;
use App\Services\Queues\LegalQueue;
use App\Services\Queues\LogisticsQueue;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * X13.4 the lawyer's queue (`queue = legal`) and the logistics queue (`queue = logistics`). Each row opens its window:
 * the project's facts, the signing lawyer of the city (or a warning that there is none), the page where the papers' data is corrected,
 * and the papers themselves. Every change is said on the page (safety notices, owner 15 Dec 2026).
 * X17.3.2: drawn in the new list look (<x-list.plain>): a row carries only its next step; the window has every action of the row.
 * X17.3.6: "done" (legal) and the first tick (logistics) on several rows with undo (ActsOnRows); the lawyer's queue also on a calendar (HasCalendar).
 */
class QueuePage extends Component
{
    use ActsOnRows;
    use EasesSearching;
    use ExportsPrivately;
    use FiltersInColumns;
    use HasCalendar;
    use HasPlainListBar;
    use OnOneFile;
    use OrdersRows;
    use PicksProject;

    #[Locked]
    public string $queue = 'legal';

    public string $q = '';

    #[Url(except: 'open')]
    public string $tab = 'open';

    /** @var list<int> */
    #[Url(as: 'city', except: [])]
    public array $cities = [];

    /** @var list<string> */
    public array $kind = [];

    #[Url(except: '')]
    public string $sort = '';

    public string $notice = '';

    /** The row whose print window is open. */
    public ?int $printing = null;

    /** The row whose second tick (micro team) is being filled. */
    public ?int $ticking = null;

    /** @var array{final_amount: string, hold_amount: string, currency: string, tranche: string} */
    public array $team = ['final_amount' => '', 'hold_amount' => '', 'currency' => 'USD', 'tranche' => ''];

    public bool $adding = false;

    /** @var array{kind: string, date: string, time: string, note: string} */
    public array $add = ['kind' => 'clearance', 'date' => '', 'time' => '', 'note' => ''];

    /** Rows added from saved disbursement requests on this visit (said on the page). */
    public array $synced = [];

    public function mount(string $queue): void
    {
        $this->queue = $queue === 'logistics' ? 'logistics' : 'legal';
        $tabs = $this->tabKeys();
        in_array($this->tab, $tabs, true) || $this->tab = 'open';
        if ($this->queue === 'logistics') {
            $this->synced = app(LogisticsQueue::class)->sync($this->service()->cities(auth()->user())->pluck('id')->map(fn ($i) => (int) $i)->all());
        }
    }

    private function service(): LegalQueue|LogisticsQueue
    {
        return $this->queue === 'legal' ? app(LegalQueue::class) : app(LogisticsQueue::class);
    }

    private function tabKeys(): array
    {
        return $this->queue === 'legal' ? ['open', 'done', 'all'] : ['open', 'logistics', 'team', 'done', 'all'];
    }

    public function selectTab(string $key): void
    {
        $this->tab = in_array($key, $this->tabKeys(), true) ? $key : 'open';
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
    }

    public function clearFilters(): void
    {
        $this->reset('q', 'file', 'cities', 'kind', 'askNote', 'calDay');
        $this->tab = 'open';
    }

    public function dismissSynced(): void
    {
        $this->synced = [];
    }

    // ---------------------------------------------------------------- adding a row by hand

    public function openAdd(): void
    {
        $this->resetErrorBag();
        $this->resetProjectPick();
        $this->adding = true;
        $this->printing = $this->ticking = null;
    }

    public function saveAdd(): void
    {
        $this->resetErrorBag();
        $projectId = $this->chosenProject();
        if ($projectId === null) {
            return;
        }
        $project = (object) ['id' => $projectId, 'label' => $this->pickedProjectLabel];
        $account = auth()->user();
        if ($this->queue === 'legal') {
            app(LegalQueue::class)->add($account, $project->id, $this->add['kind'], $this->add['date'] ?: null, $this->add['time'] ?: null, $this->add['note']);
        } else {
            app(LogisticsQueue::class)->add($account, $project->id);
        }
        $this->notice = __('queues.added', ['project' => $project->label]);
        $this->adding = false;
        $this->add = ['kind' => 'clearance', 'date' => '', 'time' => '', 'note' => ''];
        $this->resetProjectPick();
    }

    /** @return list<int> */
    protected function projectCities(): array
    {
        return $this->service()->cities(auth()->user())->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    // ---------------------------------------------------------------- the rows

    public function openPrint(int $id): void
    {
        $this->printing = $id;
        $this->ticking = null;
        $this->adding = false;
    }

    public function closeWindows(): void
    {
        $this->printing = $this->ticking = null;
        $this->adding = false;
        $this->resetErrorBag();
    }

    public function markDone(int $id): void
    {
        $this->resetErrorBag();
        $changed = app(LegalQueue::class)->done(auth()->user(), $id);
        $this->notice = trim(__('queues.legal.done_saved').' '.implode(' ', $changed));
        $this->printing = null;
    }

    public function tickLogistics(int $id): void
    {
        app(LogisticsQueue::class)->tickLogistics(auth()->user(), $id);
        $this->notice = __('queues.logistics.tick1_saved');
        $this->printing = null;
    }

    public function openTeam(int $id): void
    {
        $this->resetErrorBag();
        $this->ticking = $id;
        $this->printing = null;
        $this->team = ['final_amount' => '', 'hold_amount' => '', 'currency' => 'USD', 'tranche' => ''];
    }

    public function saveTeam(): void
    {
        $this->resetErrorBag();
        $done = app(LogisticsQueue::class)->tickTeam(auth()->user(), (int) $this->ticking, $this->team);
        $this->notice = __('queues.logistics.tick2_saved');
        if ($done['tranche'] !== null) {
            // Safety notice: the link and the balance left are said, and a balance near zero is flagged (the project manager is told too).
            $this->notice .= ' '.__('funding.linked', ['tranche' => $done['tranche'], 'balance' => app(FundingTranches::class)->money((float) $done['after']), 'currency' => $done['currency']]);
            $done['near'] && $this->notice .= ' '.__('funding.near_said', ['n' => $done['warned']]);
        } else {
            $this->notice .= ' '.__('funding.unlinked');
        }
        $this->ticking = null;
    }

    public function delete(int $id): void
    {
        $this->service()->delete(auth()->user(), $id);
        $this->notice = __('queues.deleted');
        $this->printing = null;
    }

    // ---------------------------------------------------------------- one action on several rows (X17.3.6)

    protected function rowActions(): array
    {
        if ($this->queue === 'legal') {
            return ['done' => ['label' => __('queues.legal.done'), 'short' => __('queues.legal.done'), 'icon' => 'check', 'confirm' => __('queues.legal.done_many')]];
        }

        return app(AccountAccess::class)->cities(auth()->user(), 'logistics_queue.manage')->isEmpty() ? []
            : ['tick1' => ['label' => __('queues.logistics.tick1_do'), 'short' => __('queues.logistics.tick1_do'), 'icon' => 'check', 'confirm' => __('queues.logistics.tick1_many')]];
    }

    protected function actedTable(): string
    {
        return $this->queue === 'legal' ? 'legal_queue_items' : 'logistics_queue_items';
    }

    protected function pickScope(): string
    {
        return (string) json_encode([$this->queue, $this->tab, trim($this->q), array_map('intval', $this->cities), $this->kind, $this->look, $this->calMonth, $this->calDay]);
    }

    protected function pickableIds(): array
    {
        $rows = $this->service()->rows(auth()->user(), array_map('intval', $this->cities), $this->filters());

        return array_column($this->withCalendar() ? $this->onDay($rows)[1] : $rows, 'id');
    }

    protected function rowsToAct(array $ids): array
    {
        return array_column($this->service()->rows(auth()->user(), [], ['tab' => 'all', 'ids' => $ids]), null, 'id');
    }

    protected function actedName(array $row): string
    {
        return $row['project'];
    }

    protected function misfits(string $action, array $rows): array
    {
        $proven = $action === 'done' ? app(ActivityProof::class)->proven(array_values(array_unique(array_column($rows, 'project_id')))) : [];
        $out = [];
        foreach ($rows as $id => $r) {
            $record = $action === 'done' ? LegalQueue::RECORDS[$r['kind']] ?? null : null;
            $why = match (true) {
                $action === 'tick1' && ! $r['can_logistics'] => __('row_actions.left.no_right'),
                $action === 'done' ? $r['status'] === 'done' : $r['status'] !== 'logistics' => __('row_actions.left.state'),
                $record !== null && ! isset($proven[$record][$r['project_id']]) => __('row_actions.left.record', ['record' => __('agenda.proof.labels.'.$record)]),
                default => null,
            };
            $why === null || $out[$id] = $why;
        }

        return $out;
    }

    protected function actOnRow(string $action, int $id): array
    {
        if ($action === 'done') {
            return app(LegalQueue::class)->doneToUndo(auth()->user(), $id);
        }
        app(LogisticsQueue::class)->tickLogistics(auth()->user(), $id);

        return [];
    }

    protected function undoOnRow(string $action, int $id, array $was): void
    {
        $action === 'done' ? app(LegalQueue::class)->reopen(auth()->user(), $id, $was) : app(LogisticsQueue::class)->untickLogistics(auth()->user(), $id);
    }

    // ---------------------------------------------------------------- the calendar of the lawyer's queue (X17.3.6)

    /** The logistics queue has no date of its own. */
    private function withCalendar(): bool
    {
        return $this->queue === 'legal' && $this->onCalendar();
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} the calendar of the rows, and those of its day */
    private function onDay(array $rows): array
    {
        $byDay = collect($rows)->filter(fn ($r) => str_starts_with((string) $r['scheduled_on'], $this->calendarMonth()))->groupBy('scheduled_on')->map(fn ($day) => $day->sortBy(fn ($r) => $r['time'] ?? '99:99')->values());
        $calendar = $this->calendar($byDay->map(fn ($day, $date) => ['count' => $day->count(), 'chips' => $day->take(3)->map(fn ($r) => ['time' => $r['time'], 'text' => __('queues.legal.kinds.'.$r['kind']),
            'class' => $r['status'] === 'done' ? 'is-done' : ''])->all()])->all());

        return [$calendar, ($byDay[$calendar['day']] ?? collect())->all()];
    }

    // ---------------------------------------------------------------- list bar and export

    protected function orders(): array
    {
        return $this->queue === 'legal' ? LegalQueue::ORDERS : LogisticsQueue::ORDERS;
    }

    private function filters(): array
    {
        return ['queue' => $this->queue, 'project' => $this->file, 'tab' => $this->tab, 'q' => $this->q, 'cities' => $this->cities, 'kind' => $this->kind, 'sort' => $this->sort];
    }

    protected function lastProperties(): array
    {
        return ['q', 'cities', 'tab', 'kind'];
    }

    protected function countMatching(): int
    {
        $rows = $this->service()->rows(auth()->user(), array_map('intval', $this->cities), ['tab' => 'all'] + $this->filters());

        return count(array_filter($rows, fn (array $r) => $this->inTab($r, $this->tab)));
    }

    /** The two queues are two lists. */
    protected function lastName(): string
    {
        return self::class.':'.$this->queue;
    }

    private function inTab(array $row, string $tab): bool
    {
        return match ($tab) {
            'open' => $row['status'] !== 'done', 'all' => true, default => $row['status'] === $tab,
        };
    }

    protected function exportTarget(): array
    {
        return ['queues', 'queues.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    public function canExportTable(): bool
    {
        $account = auth()->user();
        $access = app(AccountAccess::class);

        return $this->service()->cities($account)->contains(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'));
    }

    public function exportTable(string $format): void
    {
        abort_unless($this->canExportTable(), 403);
        $this->exportList('xlsx');
    }

    protected function plainFilters(): array
    {
        return $this->queue === 'legal'
            ? ['kind' => ['label' => __('queues.kind'), 'options' => collect(LegalQueue::KINDS)->mapWithKeys(fn ($k) => [$k => __('queues.legal.kinds.'.$k)])->all()]]
            : [];
    }

    protected function plainGet(string $key): array
    {
        return array_values(array_map('strval', $this->kind));
    }

    protected function plainSet(string $key, array $values): void
    {
        $this->kind = $values;
    }

    public function render(): View
    {
        $account = auth()->user();
        $service = $this->service();
        $all = $service->rows($account, array_map('intval', $this->cities), ['tab' => 'all'] + $this->filters());
        $rows = $this->ordered(array_values(array_filter($all, fn ($r) => $this->inTab($r, $this->tab))));
        $count = fn (string $t) => count(array_filter($all, fn ($r) => $this->inTab($r, $t)));
        $tabs = array_map(fn ($t) => ['key' => $t, 'label' => __('queues.tabs.'.$t), 'count' => $count($t), 'active' => $t === $this->tab,
            'tone' => match ($t) {
                'done' => 'ok', 'open', 'logistics', 'team' => 'warn', default => null
            }], $this->tabKeys());
        $en = app()->isLocale('en');
        $cityList = $service->cities($account);
        $cityMenu = $cityList->mapWithKeys(fn ($c) => [(int) $c->id => ($en && $c->name_en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
        $listBar = $this->plainBar($tabs, count($rows), $this->q, __('queues.search'), $cityMenu, $this->cities, $this->canExportTable());

        $this->keepPicked();
        [$calendar, $shown] = $this->withCalendar() ? $this->onDay($rows) : [null, $rows];
        $print = $this->printing === null ? null : collect($all)->firstWhere('id', $this->printing);
        $window = null;
        if ($print !== null) {
            $signatory = PaperSettings::signatory($print['city_id'], 'legal_representative');
            $window = ['row' => $print, 'signatory' => $signatory, 'papers' => [], 'data' => null];
            if ($this->queue === 'legal') {
                $window['data'] = $service->dataLink($print);
                foreach ($print['papers'] as $p) {
                    $window['papers'][$p] = route('legal-queue.print', ['locale' => app()->getLocale(), 'item' => $print['id'], 'paper' => $p]);
                }
            } else {
                foreach (array_keys(LogisticsQueue::PAPERS) as $p) {
                    $window['papers'][$p] = $service->paperLink($print, $p);
                }
                $window['data'] = route('purchasing.show', ['locale' => app()->getLocale(), 'project' => $print['project_id']]);
            }
        }

        return view('livewire.queue-page', ['rows' => $rows, 'fileOrder' => app(FileOrder::class)->ofIds(array_column($calendar === null ? $rows : $shown, 'project_id')), 'shown' => $calendar === null || $this->sort === '' ? $shown : $this->ordered($shown), 'calendar' => $calendar, 'undated' => $calendar === null ? 0 : count(array_filter($rows, fn ($r) => $r['scheduled_on'] === null)), 'pickActions' => $acts = $this->rowActions(), 'ticks' => $acts !== [] || $listBar['can_export'], 'kindPick' => $this->columnPick('kind'), 'projectResults' => $this->adding ? $this->projectResults() : [], 'listBar' => $listBar, 'window' => $window,
            'ticked' => $ticked = $this->ticking === null ? null : collect($all)->firstWhere('id', $this->ticking),
            'trancheOptions' => $ticked === null ? [] : app(FundingTranches::class)->options((int) $ticked['city_id'], $this->team['currency']),
            'noLawyer' => $this->queue === 'legal' ? $cityList->filter(fn ($c) => PaperSettings::signatory((int) $c->id, 'legal_representative') === null)
                ->map(fn ($c) => $en && $c->name_en ? $c->name_en : $c->name_ar)->values()->all() : []]);
    }
}
