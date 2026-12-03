<?php

namespace App\Livewire;

use App\Services\AccountAuditTrail;
use App\Services\Attachments\AttachmentService;
use App\Services\Finance\FinanceService;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Lifecycle\ProjectTaskService;
use App\Services\Lifecycle\StageChecklist;
use App\Support\ProjectWorkspace;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * "What this stage needs" on the project page (X7 T1b), with the X7: drawer: a stage task is ticked, the clearance paper uploaded and
 * the donor chosen in a side drawer, through the same services the tasks section, the attachments section and the finance page call
 * (ProjectTaskService::set, AttachmentService::upload, FinanceService::saveDonor), which check the capabilities again. A drawer opens
 * only for an item the list offers it on; anything else is refused.
 */
class ProjectNeeds extends Component
{
    use WithFileUploads;

    #[Locked]
    public int $projectId;

    #[Locked]
    public string $locale = 'ar';

    /** The open drawer: "task:<project task id>", "clearance" or "donor"; null when closed. */
    public ?string $drawer = null;

    public bool $taskDone = false;

    public mixed $clearanceFile = null;

    public string $donorId = '';

    /** The version of the finance data the donor drawer showed (FinanceService refuses a stale page). */
    public string $version = '';

    public string $notice = '';

    /** @var ?list<array<string, mixed>> */
    private ?array $items = null;

    public function mount(int $projectId): void
    {
        $this->projectId = $projectId;
        $this->locale = app()->getLocale();
    }

    /** Ticking a task in the tasks section (or here) changes the list too. */
    #[On('project-progress')]
    public function refresh(): void
    {
        $this->items = null;
    }

    /** @return list<array<string, mixed>> */
    private function items(): array
    {
        if ($this->items === null) {
            $account = auth()->user();
            // Outside applications.view in the project's city: 404, as the tasks and next-step components.
            app(LifecycleService::class)->project($account, $this->projectId);
            $this->items = app(ProjectWorkspace::class)->needs($account, ProjectWorkspace::load($this->projectId));
        }

        return $this->items;
    }

    /** The item that offers this drawer, or a recorded refusal (403). */
    private function offered(string $drawer): array
    {
        foreach ($this->items() as $item) {
            if (($item['drawer'] ?? null) === $drawer) {
                return $item;
            }
        }
        app(AccountAuditTrail::class)->record(auth()->id(), 'access.denied', 'denied', (int) app(LifecycleService::class)->project(auth()->user(), $this->projectId)->city_id);
        abort(403);
    }

    public function open(string $drawer): void
    {
        $this->offered($drawer);
        $this->resetErrorBag();
        $this->reset(['taskDone', 'clearanceFile', 'donorId', 'version', 'notice']);
        if ($drawer === 'donor') {
            $panel = app(FinanceService::class)->panel(auth()->user(), $this->projectId);
            $this->version = $panel['version'];
            $this->donorId = (string) ($panel['project']->donor_id ?? '');
        }
        $this->drawer = $drawer;
    }

    public function close(): void
    {
        $this->drawer = null;
        $this->reset(['taskDone', 'clearanceFile', 'donorId', 'version']);
        $this->resetErrorBag();
    }

    public function saveTask(): void
    {
        $drawer = (string) $this->drawer;
        str_starts_with($drawer, 'task:') || abort(403);
        $this->offered($drawer);
        if (! $this->taskDone) {
            throw ValidationException::withMessages(['taskDone' => __('project_page.needs.drawer.task_required')]);
        }
        app(ProjectTaskService::class)->set(auth()->user(), $this->projectId, (int) substr($drawer, 5), true);
        $this->close();
        $this->refresh();
        $this->notice = __('project_page.needs.drawer.task_saved');
        // The next step and the tasks section read the tasks too.
        $this->dispatch('project-progress');
        $this->dispatch('needs-saved');
    }

    /** Livewire's own message for a failed temporary upload is English; said as the attachments section says it. */
    public function _uploadErrored($name, $errorsInJson, $isMultiple): void
    {
        $this->dispatch('upload:errored', name: $name)->self();

        throw ValidationException::withMessages(['clearanceFile' => __('attachments.errors.upload', ['max' => (int) config('attachments.upload.max_kb') / 1024])]);
    }

    public function saveClearance(): void
    {
        $this->offered('clearance');
        $type = app(StageChecklist::class)->clearanceType(auth()->user(), (int) app(LifecycleService::class)->project(auth()->user(), $this->projectId)->city_id);
        try {
            $ids = app(AttachmentService::class)->upload(auth()->user(), 'project', $this->projectId, $type, [$this->clearanceFile]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['clearanceFile' => collect($e->errors())->flatten()->first()]);
        }
        // The state may move to Finished, which the stage bar, the header and the attachments show: the page is opened again.
        $this->finish(trans_choice('attachments.saved', count($ids), ['count' => count($ids)]));
    }

    public function saveDonor(): void
    {
        $this->offered('donor');
        if (filter_var($this->donorId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw ValidationException::withMessages(['donorId' => __('project_page.needs.drawer.donor_required')]);
        }
        $group = app(FinanceService::class)->panel(auth()->user(), $this->projectId)['project']->donor_group_id;
        try {
            // The finance page sends the donor with the group it shows; the drawer keeps the stored group (normally none).
            app(FinanceService::class)->saveDonor(auth()->user(), $this->projectId, (int) $this->donorId, $group === null ? null : (int) $group, $this->version);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['donorId' => collect($e->errors())->flatten()->first()]);
        }
        // The donor appears in the overview as well: the page is opened again.
        $this->finish(__('project_page.needs.drawer.donor_saved'));
    }

    /** Closes the drawer and reopens the page with the confirmation the page already shows for saves. */
    private function finish(string $message): void
    {
        $this->close();
        session()->flash('status', $message);
        $this->redirect(route('projects.show', ['locale' => $this->locale, 'project' => $this->projectId]));
    }

    public function render(): View
    {
        $items = $this->items();
        $current = $this->drawer === null ? null : collect($items)->firstWhere('drawer', $this->drawer);
        if ($this->drawer !== null && $current === null) {
            // The item was completed meanwhile (here or in another tab): nothing left to do in the drawer.
            $this->drawer = null;
        }

        return view('livewire.project-needs', [
            'items' => $items,
            'current' => $current,
            'donors' => $this->drawer === 'donor' ? app(FinanceService::class)->panel(auth()->user(), $this->projectId)['donors'] : collect(),
        ]);
    }
}
