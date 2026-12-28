<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasPlainListBar;
use App\Services\AccountAccess;
use App\Services\Agenda\ActivityProof;
use App\Services\FollowUp\FollowBoard;
use App\Services\FollowUp\FollowPath;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The "project follow-up" page (X13.1b, owner 15 Dec 2026): the team's files on one screen, a column per step of the chosen phase,
 * ticked in place by whoever may tick the step (FollowPath::canTick). Managers see the team first with a tile per volunteer; a
 * volunteer sees their own files first. The search may hold a name, so it stays out of the address.
 */
class FollowBoardPage extends Component
{
    use ExportsPrivately;
    use HasPlainListBar;
    use WithPagination;

    #[Url]
    public string $tab = '';

    #[Url]
    public string $phase = 'study';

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

    /**
     * The pressed step (project, step), whose record is missing or, with `ask`, complete and waiting for the answer to "is it done?": set
     * here only, never by the browser.
     *
     * @var ?array{project: int, step: int, ask: bool}
     */
    #[Locked]
    public ?array $proofStep = null;

    /** What is typed in the record window. @var ?array{data: array<string, string>} */
    public ?array $proofWin = null;

    public function mount(): void
    {
        if (! in_array($this->tab, FollowBoard::TABS, true)) {
            $this->tab = app(FollowBoard::class)->manages(auth()->user()) ? 'team' : 'mine';
        }
        in_array($this->phase, FollowBoard::PHASES, true) || $this->phase = 'study';
    }

    public function updated(string $property): void
    {
        str_starts_with($property, 'proofWin') || $this->resetPage();
    }

    public function selectTab(string $key): void
    {
        in_array($key, FollowBoard::TABS, true) && $this->tab = $key;
        $this->resetPage();
    }

    public function selectPhase(string $phase): void
    {
        in_array($phase, FollowBoard::PHASES, true) && $this->phase = $phase;
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->resetPage();
    }

    /** A volunteer's tile: shows only that volunteer's files (pressed again, every volunteer). */
    public function pickVolunteer(string $id): void
    {
        $this->responsible = $this->responsible === [$id] ? [] : [$id];
        $this->tab = 'team';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['q', 'cities', 'responsible', 'state']);
        $this->resetPage();
    }

    /**
     * Ticks or unticks a cell; `expected` is what the page showed, so a stale click changes nothing. A step with a record of its own opens
     * the window instead: it asks for what the record misses, or, once the record is complete, whether the step is done (owner, 23 Dec
     * 2026). FollowPath::set rechecks the rights and the record.
     */
    public function toggle(int $project, int $step, bool $expected): void
    {
        $account = auth()->user();
        $path = app(FollowPath::class);
        $current = collect($path->card($account, $project)['steps'] ?? [])->firstWhere('id', $step);
        abort_if($current === null, 403);
        if (($current['status'] === 'done') !== $expected) {
            $this->notice = __('follow.board.stale');

            return;
        }
        $this->notice = '';
        if (! $expected && $current['can'] && $current['proof'] !== 'manual') {
            $this->resetErrorBag();
            $this->proofStep = ['project' => $project, 'step' => $step, 'ask' => $current['ask']];
            $this->proofWin = ['data' => $current['ask'] ? [] : app(ActivityProof::class)->window($account, ActivityProof::forProject($project), $current['proof'], true)['defaults']];

            return;
        }
        $path->set($account, $project, $step, $expected ? 'open' : 'done');
        $this->notice = __('follow.saved');
    }

    public function closeProof(): void
    {
        $this->proofStep = $this->proofWin = null;
        $this->resetErrorBag();
    }

    /** The pressed step as it is now; the account must still be able to tick it. @return array<string, mixed> */
    private function pressedStep(): array
    {
        abort_if($this->proofStep === null, 422);
        $current = collect(app(FollowPath::class)->card(auth()->user(), $this->proofStep['project'])['steps'] ?? [])->firstWhere('id', $this->proofStep['step']);
        abort_unless($current !== null && $current['can'], 403);

        return $current;
    }

    /** Saves the record the window asked for (ChecklistService: its rules, rights and audit); the same window then asks whether the step is done. */
    public function saveProof(): void
    {
        $this->resetErrorBag();
        $current = $this->pressedStep();
        if ($current['proved'] || $current['status'] !== 'open') {
            // Recorded by someone else while the window was open: nothing is written twice.
            $this->closeProof();
            $this->notice = __('follow.board.stale');

            return;
        }
        app(ActivityProof::class)->fill(auth()->user(), ActivityProof::forProject($this->proofStep['project']), $current['proof'], (array) ($this->proofWin['data'] ?? []));
        $this->proofStep['ask'] = $this->pressedStep()['ask'];
        $this->proofWin = ['data' => []];
    }

    /** «نعم، منجزة»: the answer is stored and the step is done. */
    public function confirmStep(): void
    {
        $current = $this->pressedStep();
        ['project' => $project, 'step' => $step] = $this->proofStep;
        $this->closeProof();
        if (! $current['ask']) {
            $this->notice = __('follow.board.stale');

            return;
        }
        app(FollowPath::class)->set(auth()->user(), $project, $step, 'done');
        $this->notice = __('follow.saved');
    }

    /** «لا، لسا ناقصة»: nothing is stored, the step keeps waiting. */
    public function leaveStep(): void
    {
        $this->closeProof();
        $this->notice = __('follow.ask.left');
    }

    /** @return ?array<string, mixed> what partials/proof-window shows */
    private function proofWindow(): ?array
    {
        $step = $this->proofStep === null ? null : app(FollowPath::class)->steps()->firstWhere('id', $this->proofStep['step']);
        if ($step === null) {
            return null;
        }
        $proofs = app(ActivityProof::class);
        $project = ActivityProof::forProject($this->proofStep['project']);

        $activity = $project + ['kind' => app()->getLocale() === 'en' && $step->name_en ? $step->name_en : $step->name_ar];

        return $this->proofStep['ask'] ? ['ask' => true, 'proof' => $step->proof, 'activity' => $activity]
            : $proofs->window(auth()->user(), $project, $step->proof) + ['activity' => $activity];
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return ['tab' => $this->tab, 'phase' => $this->phase, 'q' => mb_substr($this->q, 0, 100), 'cities' => array_map('intval', $this->cities),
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

    // ---------------------------------------------------------------- the shared list bar (HasPlainListBar)

    protected function plainFilters(): array
    {
        $states = collect(FollowBoard::WORKED_STATES)->mapWithKeys(fn ($s) => [$s => __('follow.board.states.'.str_replace(' ', '_', strtolower($s)))])->all();

        return [
            'responsible' => ['label' => __('follow.responsible'), 'options' => app(FollowBoard::class)->volunteers(auth()->user())],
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

    public function render(FollowBoard $board): View
    {
        $account = auth()->user();
        $all = $board->files($account, $this->filters());
        $team = $board->manages($account) ? $board->team($board->files($account, ['responsible' => []] + $this->filters())) : [];
        $tabs = [];
        foreach (FollowBoard::TABS as $key) {
            $tabs[] = ['key' => $key, 'label' => __('follow.board.tabs.'.$key), 'count' => count($board->inTab($all, $key, (int) $account->id)),
                'active' => $this->tab === $key, 'tone' => match ($key) {
                    'stuck' => 'warn', 'rejected' => 'danger', default => null
                }];
        }
        $rows = $board->inTab($all, $this->tab, (int) $account->id);
        $page = max(1, (int) $this->getPage());
        $pages = max(1, (int) ceil(count($rows) / FollowBoard::PER_PAGE));
        $page = min($page, $pages);
        $shown = array_slice($rows, ($page - 1) * FollowBoard::PER_PAGE, FollowBoard::PER_PAGE);
        foreach ($shown as &$row) {
            $row['cells'] = $board->cells($account, $row, $this->phase);
        }
        unset($row);
        $en = app()->isLocale('en');
        $cities = $board->cities($account)->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all();
        $listBar = $this->plainBar($tabs, count($rows), $this->q, __('follow.board.search'), $cities, $this->cities, $this->canExportTable());

        return view('livewire.follow-board', [
            'rows' => $shown, 'total' => count($rows), 'page' => $page, 'pages' => $pages, 'columns' => $board->columns($this->phase),
            'team' => $team, 'proofWindow' => $this->proofWindow(), 'listBar' => $listBar, 'stuckDays' => FollowBoard::STUCK_DAYS,
        ]);
    }
}
