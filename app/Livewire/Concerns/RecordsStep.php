<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\Agenda\ActivityProof;
use App\Services\FollowUp\FollowPath;
use Livewire\Attributes\Locked;

/**
 * Pressing a step of the follow-up path: a step with a record of its own opens the window (partials/proof-window) that asks for what the
 * record misses, or, once the record is complete, whether the step is done (owner, 23 Dec 2026). Shared by the project follow-up page and
 * the project page. FollowPath::set rechecks the rights and the record. The component has `$notice`.
 */
trait RecordsStep
{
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

    /** A record was saved or a step set: a page with other parts that show the path tells them. */
    protected function stepChanged(): void {}

    /** Ticks or unticks a step, or opens its window; `expected` is what the page showed, so a stale click changes nothing. */
    protected function pressStep(int $project, int $step, bool $expected): void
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
        $this->stepChanged();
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
        $this->stepChanged();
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
        $this->stepChanged();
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
}
