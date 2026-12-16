<?php

namespace App\Livewire;

use App\Services\FollowUp\FollowPath;
use App\Services\Lifecycle\LifecycleService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The state card of the project page (M4.8): current state, the administrator's state change (Accepted asks for the donor in the same
 * step) and the reason/note of the state in force, and the history. A change reloads the page, so the badge and stage bar follow.
 */
class ProjectLifecycle extends Component
{
    #[Locked]
    public int $projectId;

    /** @var array{state_id: string, reason_id: string, note: string, donor_id: string, responsible_id: string} */
    public array $change = ['state_id' => '', 'reason_id' => '', 'note' => '', 'donor_id' => '', 'responsible_id' => ''];

    /** @var array{reason_id: string, note: string} */
    public array $currentForm = ['reason_id' => '', 'note' => ''];

    public string $version = '';

    public string $notice = '';

    /** The panel load() has just read, handed to the render of the same request so it is not read twice (page query budget). */
    private ?array $loaded = null;

    public function mount(int $projectId): void
    {
        $this->projectId = $projectId;
        $this->load();
    }

    private function load(): void
    {
        $panel = $this->loaded = app(LifecycleService::class)->panel(auth()->user(), $this->projectId);
        $this->version = $panel['version'];
        $this->currentForm = ['reason_id' => (string) ($panel['current']->state_reason_id ?? ''), 'note' => (string) ($panel['current']->note ?? '')];
        $this->change['donor_id'] = (string) ($panel['project']->donor_id ?? '');
        $this->change['responsible_id'] = (string) ($panel['project']->responsible_account_id ?? '');
    }

    private function optionalId(string $value): ?int
    {
        return $value === '' ? null : (int) $value;
    }

    public function changeState(): void
    {
        $this->resetErrorBag();
        $this->validate([
            'change.state_id' => ['required', 'integer', 'min:1'], 'change.reason_id' => ['nullable', 'integer', 'min:1'],
            'change.note' => ['nullable', 'string', 'max:5000'], 'change.donor_id' => ['nullable', 'integer', 'min:1'], 'change.responsible_id' => ['nullable', 'integer', 'min:1'],
        ], attributes: ['change.state_id' => __('lifecycle.new_state')]);
        if (! $this->save(fn (LifecycleService $s) => $s->transition(auth()->user(), $this->projectId, (int) $this->change['state_id'], $this->optionalId($this->change['reason_id']),
            trim($this->change['note']) === '' ? null : trim($this->change['note']), $this->optionalId($this->change['donor_id']), $this->version, $this->optionalId($this->change['responsible_id'])), 'change')) {
            return;
        }
        session()->flash('status', __('lifecycle.saved'));
        $this->reload();
    }

    public function saveCurrent(): void
    {
        $this->resetErrorBag();
        $this->validate(['currentForm.reason_id' => ['nullable', 'integer', 'min:1'], 'currentForm.note' => ['nullable', 'string', 'max:5000']]);
        if (! $this->save(fn (LifecycleService $s) => $s->updateCurrent(auth()->user(), $this->projectId, $this->optionalId($this->currentForm['reason_id']),
            trim($this->currentForm['note']) === '' ? null : trim($this->currentForm['note']), $this->version), 'currentForm')) {
            return;
        }
        $this->load();
        $this->notice = __('lifecycle.reason_saved');
    }

    public function undoLast(): void
    {
        $this->resetErrorBag();
        if (! $this->save(fn (LifecycleService $s) => $s->undo(auth()->user(), $this->projectId, $this->version), 'undo')) {
            return;
        }
        session()->flash('status', __('lifecycle.undo.done'));
        $this->reload();
    }

    /**
     * Reloads the project page (its status, stage bar and follow-up path follow), back on the state tab. The `changed` mark makes
     * the address differ from the open one: a browser already on ".../projects/N#progress" only jumps to the anchor and keeps the
     * old page, whose next change is then refused as made by someone else (seen online 15 Dec 2026).
     */
    private function reload(): void
    {
        $this->redirect(route('projects.show', ['locale' => app()->getLocale(), 'project' => $this->projectId, 'changed' => now()->format('His')]).'#progress');
    }

    private function save(callable $action, string $form): bool
    {
        $this->notice = '';
        try {
            $action(app(LifecycleService::class));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError(in_array($field, ['version', 'undo'], true) ? $field : $form.'.'.$field, $messages[0]);
            }

            return false;
        }

        return true;
    }

    public function render(LifecycleService $service, FollowPath $follow): View
    {
        $panel = $this->loaded ?? $service->panel(auth()->user(), $this->projectId);
        $this->loaded = null;

        return view('livewire.project-lifecycle', ['panel' => $panel, 'accepted' => ($ids = $this->stateIds())[LifecycleService::ACCEPTED] ?? null, 'underReview' => $ids[LifecycleService::UNDER_REVIEW] ?? null,
            // X13.1: Under Review asks for the responsible volunteer in the same step.
            'candidates' => $panel['canManage'] ? $follow->candidates((int) $panel['project']->city_id) : collect()]);
    }

    /** @return array<string, string> the ids of Accepted (the donor field) and Under Review (the responsible field), by English name */
    private function stateIds(): array
    {
        return DB::table('project_states')->whereIn('name_en', [LifecycleService::ACCEPTED, LifecycleService::UNDER_REVIEW])->pluck('id', 'name_en')->map(fn ($id) => (string) $id)->all();
    }
}
