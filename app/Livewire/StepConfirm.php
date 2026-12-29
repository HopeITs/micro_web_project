<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Services\FollowUp\FollowPath;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * "Is the step done?" on the pages where records are saved (owner, 23 Dec 2026): the steps of the project whose record is complete and
 * that the account may tick. «نعم» makes the step done (FollowPath::set rechecks rights and record); «لا» hides the question until the
 * next sign-in and stores nothing, so the step keeps waiting. Reads nothing for accounts that may tick nothing in the city.
 */
class StepConfirm extends Component
{
    private const LATER = 'follow.ask_later';

    #[Locked]
    public int $projectId;

    #[Locked]
    public int $cityId;

    public string $notice = '';

    public function mount(int $projectId, int $cityId): void
    {
        $this->projectId = $projectId;
        $this->cityId = $cityId;
    }

    /** A record saved elsewhere on the page may have made a step complete. */
    #[On('project-progress')]
    #[On('attachments-changed')]
    public function refresh(): void {}

    public function yes(int $step, FollowPath $path): void
    {
        $waiting = collect($path->waiting(auth()->user(), $this->projectId, $this->cityId))->firstWhere('id', $step);
        if ($waiting === null) {
            $this->notice = __('follow.board.stale');

            return;
        }
        $path->set(auth()->user(), $this->projectId, $step, 'done');
        $this->notice = __('follow.ask.done', ['step' => $waiting['name']]);
        $this->dispatch('project-progress');
    }

    public function no(int $step): void
    {
        session()->put(self::LATER, array_values(array_unique([...session(self::LATER, []), $this->projectId.':'.$step])));
        $this->notice = __('follow.ask.left');
        // The next step of the project page takes its button back.
        $this->dispatch('project-progress');
    }

    /** Whether the question was put off until the next sign-in. */
    public static function later(int $project, int $step): bool
    {
        return in_array($project.':'.$step, session(self::LATER, []), true);
    }

    public function render(FollowPath $path): View
    {
        return view('livewire.step-confirm', ['steps' => array_values(array_filter($path->waiting(auth()->user(), $this->projectId, $this->cityId),
            fn ($s) => ! self::later($this->projectId, $s['id'])))]);
    }
}
