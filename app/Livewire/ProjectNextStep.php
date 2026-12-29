<?php

namespace App\Livewire;

use App\Services\FollowUp\FollowPath;
use App\Services\FollowUp\MySteps;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Lifecycle\NextStep;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** The "next step" card of the project page with the three phases under it (UX F2, X17.5); refreshed when a step or a record changes. */
class ProjectNextStep extends Component
{
    #[Locked]
    public int $projectId;

    public function mount(int $projectId): void
    {
        $this->projectId = $projectId;
    }

    #[On('project-progress')]
    #[On('attachments-changed')]
    public function refresh(): void {}

    public function render(LifecycleService $lifecycle, NextStep $next, FollowPath $follow, MySteps $my): View
    {
        $account = auth()->user();
        $project = $lifecycle->project($account, $this->projectId);
        $current = $lifecycle->currentState($this->projectId);
        $path = $follow->canView($account, (int) $project->city_id) ? $follow->pathFor($project) : null;
        $step = $next->for($account, $project, $current);

        return view('livewire.project-next-step', [
            'step' => $step,
            'phases' => $path === null ? null : $my->phases($account, $project, $path),
            // The question stands right under the card already (StepConfirm): no second way beside it.
            'asked' => ($step['step']['ask'] ?? false) && $step['action'] !== null && ! StepConfirm::later($this->projectId, $step['step']['id']),
            'ended' => $step === null ? $this->ended($current, $path) : null,
        ]);
    }

    /** One plain sentence when no step is next: the path is complete, or the state and its day. */
    private function ended(?object $current, ?array $path): string
    {
        if ($current === null) {
            return __('lifecycle.none');
        }
        if ($path !== null && $path['next'] === null && in_array($current->state_en, [LifecycleService::ACCEPTED, LifecycleService::FINANCED], true)) {
            return __('follow.complete');
        }
        $state = app()->isLocale('en') && $current->state_en ? $current->state_en : $current->state_ar;

        return $current->changed_on ? __('project_file.ended', ['state' => $state, 'day' => substr((string) $current->changed_on, 0, 10)]) : __('project_file.ended_no_day', ['state' => $state]);
    }
}
