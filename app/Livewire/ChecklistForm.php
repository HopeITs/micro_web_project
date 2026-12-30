<?php

namespace App\Livewire;

use App\Services\Assessments\ChecklistService;
use App\Services\Lookups\LookupAdminService;
use App\Services\Strength\StrengthService;
use App\Support\BackLink;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The checklist and assessment of an application (M4.7): one form, one save. */
class ChecklistForm extends Component
{
    #[Locked]
    public int $projectId;

    /** The applicant whose checklist is open; fixed for the life of the page, switching opens another page. */
    #[Locked]
    public ?int $personId = null;

    /** @var array<string, mixed> header, members (k/t/c rows), removed, exists, person_id */
    public array $form = [];

    public string $message = '';

    /** X7 T9: the "back" button under the form goes where the one above it goes (the page the person came from, else the project). */
    #[Locked]
    public string $backUrl = '';

    public function mount(int $projectId, ?int $personId = null): void
    {
        $this->projectId = $projectId;
        $this->backUrl = BackLink::resolve(request(), route('projects.show', ['locale' => app()->getLocale(), 'project' => $projectId]), __('hc.back_project'))['url'];
        $this->form = app(ChecklistService::class)->load(auth()->user(), $projectId, $personId);
        $this->personId = $this->form['person_id'];
    }

    public function addMember(string $location): void
    {
        in_array($location, ChecklistService::LOCATIONS, true) || abort(404);
        $this->form['members'][$location][] = ['id' => null, 'checklist_member_id' => '', 'checklist_opinion_id' => '', 'notes' => '', 'name_notes' => '', 'role_notes' => ''];
    }

    public function removeMember(string $location, int $index): void
    {
        $row = $this->form['members'][$location][$index] ?? null;
        if ($row === null) {
            return;
        }
        if (! empty($row['id'])) {
            $this->form['removed'][] = (int) $row['id'];
        }
        unset($this->form['members'][$location][$index]);
        $this->form['members'][$location] = array_values($this->form['members'][$location]);
    }

    public function updated(string $property): void
    {
        // Answering "Yes" to the rejection message: the sender defaults to whoever records it.
        if ($property === 'form.header.rejection_message' && $this->form['header']['rejection_message'] === '1' && $this->form['header']['rejection_message_sender_account_id'] === '') {
            $this->form['header']['rejection_message_sender_account_id'] = (string) auth()->id();
            $this->form['header']['rejection_message_date'] = $this->form['header']['rejection_message_date'] ?: now()->format('Y-m-d');
        }
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $this->message = '';
        try {
            app(ChecklistService::class)->save(auth()->user(), $this->projectId, ['person_id' => $this->personId] + $this->form);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('form.'.$field, $messages[0]);
            }
            $this->dispatch('form-errors');

            return;
        }
        $this->form = app(ChecklistService::class)->load(auth()->user(), $this->projectId, $this->personId);
        $this->message = __('checklists.saved');
        $this->dispatch('project-progress');
        $this->dispatch('form-saved');
    }

    public function remove(): void
    {
        app(ChecklistService::class)->delete(auth()->user(), $this->projectId, $this->personId);
        $this->form = app(ChecklistService::class)->load(auth()->user(), $this->projectId, $this->personId);
        $this->message = __('checklists.deleted');
        $this->dispatch('project-progress');
        $this->dispatch('form-saved');
    }

    public function render(ChecklistService $service): View
    {
        $project = $service->project(auth()->user(), $this->projectId);
        $city = (int) $project->city_id;
        $keep = fn (string $location) => array_column($this->form['members'][$location] ?? [], 'checklist_member_id');
        $headerKeep = array_values(array_filter([$this->form['header']['home_visitor_1_id'], $this->form['header']['home_visitor_2_id'], $this->form['header']['project_visitor_1_id'],
            $this->form['header']['project_visitor_2_id'], $this->form['header']['professional_tester_id']]));

        return view('livewire.checklist-form', [
            'project' => $project, 'editable' => $service->canManage(auth()->user(), $project),
            'memberOptions' => ['k' => $service->members($city, 'k', $keep('k')), 't' => $service->members($city, 't', [...$keep('t'), ...$headerKeep]), 'c' => $service->members($city, 'c', $keep('c'))],
            'allMembers' => $service->members($city, null, $headerKeep), 'teamAdded' => $service->teamAdded(), 'opinions' => $service->opinions(), 'need' => $service->need($this->projectId, $this->personId), 'senders' => $service->senders($city),
            'strength' => app(StrengthService::class)->result($this->projectId),
            'manageMembers' => app(LookupAdminService::class)->canEdit(auth()->user(), 'checklist_members', $city),
            'person' => $this->personId ? DB::table('people')->where('id', $this->personId)->first() : null,
            'applicants' => $service->applicants($this->projectId),
        ]);
    }
}
