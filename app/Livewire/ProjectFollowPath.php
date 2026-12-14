<?php

namespace App\Livewire;

use App\Services\FollowUp\FollowPath;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** The follow-up path card of the project page (X13.1): the steps in order, the next one, and the responsible volunteer. */
class ProjectFollowPath extends Component
{
    #[Locked]
    public int $projectId;

    /** The chosen volunteer; null until the first render fills it from the card. */
    public ?string $responsible = null;

    public string $notice = '';

    public function mount(int $projectId): void
    {
        $this->projectId = $projectId;
    }

    public function mark(int $stepId, string $status, FollowPath $path): void
    {
        $path->set(auth()->user(), $this->projectId, $stepId, $status);
        $this->notice = __('follow.saved');
        $this->dispatch('project-progress');
    }

    public function assign(FollowPath $path): void
    {
        $this->validate(['responsible' => ['nullable', 'integer']]);
        $path->assign(auth()->user(), $this->projectId, in_array($this->responsible, [null, ''], true) ? null : (int) $this->responsible);
        $this->notice = __('follow.assigned');
        $this->dispatch('project-progress');
    }

    /** A state change or a record saved elsewhere on the page moves the path. */
    #[On('project-progress')]
    public function refresh(): void {}

    public function render(FollowPath $path): View
    {
        // The card (and its access check) is built once per request, here; the first render also fills the volunteer select.
        $card = $path->card(auth()->user(), $this->projectId);
        $this->responsible ??= (string) ($card['responsible_id'] ?? '');

        return view('livewire.project-follow-path', ['card' => $card]);
    }
}
