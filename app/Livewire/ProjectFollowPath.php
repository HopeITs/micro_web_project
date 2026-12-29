<?php

namespace App\Livewire;

use App\Livewire\Concerns\RecordsStep;
use App\Services\Agenda\Agenda;
use App\Services\Applications\ApplicationService;
use App\Services\FollowUp\FollowPath;
use App\Services\FollowUp\MySteps;
use App\Services\Lifecycle\LifecycleService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The steps card of the project page (X13.1, X17.5): the steps of the shown phase, each leading to its work or its record, the responsible
 * volunteer, and the project's activities. A step is pressed as on the follow-up page (RecordsStep); nothing is taken back here.
 */
class ProjectFollowPath extends Component
{
    use RecordsStep;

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

    /** Opens the work of a step: from its row, or from the button of the next step above. */
    #[On('open-step')]
    public function openStep(int $step): void
    {
        $this->pressStep($this->projectId, $step, false);
    }

    /** The next step, the needs and the question under it follow. */
    protected function stepChanged(): void
    {
        $this->dispatch('project-progress');
    }

    /** A state change or a record saved elsewhere on the page moves the path. */
    #[On('project-progress')]
    #[On('attachments-changed')]
    public function refresh(): void {}

    public function render(FollowPath $path, MySteps $my): View
    {
        // The card (and its access check) is built once per request, here; the first render also fills the volunteer select.
        $card = $path->card(auth()->user(), $this->projectId);
        $this->responsible ??= (string) ($card['responsible_id'] ?? '');

        if ($card === null) {
            return view('livewire.project-follow-path', ['card' => null]);
        }
        $agenda = app(Agenda::class);
        $project = DB::table('projects')->where('id', $this->projectId)->first(['id', 'city_id', 'responsible_account_id', 'application_stage', 'created_at', 'request_date']);
        $phases = $my->phases(auth()->user(), $project, $card);

        return view('livewire.project-follow-path', [
            'card' => $card, 'phases' => $phases, 'shown' => MySteps::shown($phases), 'steps' => $this->steps($my, $project, $card, $phases),
            'activities' => $agenda->forProject(auth()->user(), $this->projectId) + ['canAdd' => $agenda->canAdd(auth()->user())],
            'proofWindow' => $this->proofWindow(),
        ]);
    }

    /**
     * The project's life in the order of the owner's activity list (owner, 16 Dec 2026): the two registrations first, then the steps of the
     * path; each with its sign (`mark`, `next`), where it leads (`go`) and the name of its work (`work`).
     *
     * @return array<string, list<array<string, mixed>>> by phase
     */
    private function steps(MySteps $my, object $project, array $card, array $phases): array
    {
        $account = auth()->user();
        $city = (int) $project->city_id;
        $isFull = ($project->application_stage ?? 'full') === 'full';
        $full = $isFull ? DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->where('h.project_id', $this->projectId)
            ->where('s.name_en', LifecycleService::WAITING)->min('h.changed_on') : null;
        $form = app(ApplicationService::class)->canWrite($account, $city) ? route('applications.edit', ['locale' => app()->getLocale(), 'project' => $this->projectId]) : null;
        $row = fn (string $key, bool $done, ?string $on) => ['id' => $key, 'name' => __('follow.guide.'.$key), 'status' => $done ? 'done' : 'open', 'applies' => 'yes', 'record' => null, 'hint' => null,
            'source' => $done ? 'auto' : null, 'done_on' => $on, 'role' => 'data-entry', 'mark' => $done ? 'done' : 'open', 'next' => ! $done && $card['state'] === LifecycleService::ON_HOLD, 'go' => $form === null ? null : ['do' => ! $done, 'href' => $form],
            'work' => __('lifecycle.next.actions.open_form')];

        $out = ['study' => [$row('zero_form', true, (string) ($project->request_date ?? $project->created_at) ?: null), $row('full_form', $isFull, $full)]];
        foreach ($card['steps'] as $step) {
            $cell = $phases[$step['phase']]['cells'][$step['id']];
            $out[$step['phase']][] = $step + ['mark' => $cell['mark'], 'next' => $cell['next'], 'go' => $my->target($account, $project, $step, $card['state']),
                'work' => $my->work($account, ['at' => $step, 'city_id' => $city, 'project' => $project])];
        }

        return $out;
    }
}
