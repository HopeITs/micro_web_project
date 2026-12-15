<?php

namespace App\Livewire;

use App\Services\Agenda\Agenda;
use App\Services\FollowUp\FollowPath;
use App\Services\Lifecycle\LifecycleService;
use Illuminate\Support\Facades\DB;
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

        $activities = null;
        $guide = [];
        if ($card !== null) {
            $agenda = app(Agenda::class);
            $activities = $agenda->forProject(auth()->user(), $this->projectId) + ['canAdd' => $agenda->canAdd(auth()->user())];
            $guide = $this->guide($card);
        }

        return view('livewire.project-follow-path', ['card' => $card, 'activities' => $activities, 'guide' => $guide]);
    }

    /**
     * The project's life in the order of the owner's activity list (owner, 16 Dec 2026): the two registrations first, the steps of the
     * path, then the M&E visits. Read only: steps are done by their records or by their activities in the agenda.
     *
     * @return list<array<string, mixed>>
     */
    private function guide(array $card): array
    {
        $project = DB::table('projects')->where('id', $this->projectId)->first(['application_stage', 'created_at', 'request_date']);
        $full = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->where('h.project_id', $this->projectId)
            ->where('s.name_en', LifecycleService::WAITING)->min('h.changed_on');
        $me = DB::table('me_visits')->where('project_id', $this->projectId)->whereNull('deleted_at')->count();
        $row = fn (string $key, bool $done, ?string $on, string $phase) => ['id' => $key, 'name' => __('follow.guide.'.$key), 'phase' => $phase, 'status' => $done ? 'done' : 'open',
            'applies' => 'yes', 'source' => $done ? 'auto' : null, 'done_on' => $on, 'proof' => $key, 'role' => null, 'proved' => $done, 'extra' => true];

        return [
            $row('zero_form', true, substr((string) ($project->request_date ?? $project->created_at), 0, 10) ?: null, 'study'),
            $row('full_form', ($project->application_stage ?? 'full') === 'full', $full ? substr((string) $full, 0, 10) : null, 'study'),
            ...$card['steps'],
            $row('me_visit', $me > 0, null, 'financed') + ['count' => $me],
        ];
    }
}
