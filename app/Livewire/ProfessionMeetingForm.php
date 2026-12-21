<?php

namespace App\Livewire;

use App\Services\AccountAccess;
use App\Services\Field\ProfessionMeetingService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The meeting form (M4.15): header, the 22 survey questions in their five axes, the attendees and the minutes. "Save draft" keeps an
 * incomplete meeting; "Save as final" requires valid answers and keeps an edited final meeting final. The service rechecks everything.
 */
class ProfessionMeetingForm extends Component
{
    #[Locked]
    public ?int $meetingId = null;

    #[Locked]
    public int $city = 0;

    #[Locked]
    public string $version = '';

    #[Locked]
    public bool $locked = false;

    #[Locked]
    public ?bool $validateAsFinal = null;

    /** @var array<string, mixed> */
    public array $state = [];

    public ?string $notice = null;

    public string $professionCategory = '';

    /** Search of the eligibility list; never part of the saved meeting. */
    public string $beneficiarySearch = '';

    public function mount(?int $meetingId = null, int $city = 0): void
    {
        $service = app(ProfessionMeetingService::class);
        if ($meetingId !== null) {
            $page = $service->form(auth()->user(), $meetingId);
            $this->meetingId = $meetingId;
            $this->city = (int) $page['meeting']->city_id;
            $this->state = $page['state'];
            $this->version = $page['version'];
            $this->locked = $page['locked'];
        } else {
            $service->create(auth()->user(), $city);
            $this->city = $city;
            $this->state = $service->blank();
        }

        // Keep each option's binding stable when server updates arrive while another option is being edited.
        foreach ($service->catalog()['questions'] as $question) {
            foreach ($question->options as $option) {
                $this->state['opt'][$option->id] ??= ['on' => false, 'n' => '', 'text' => ''];
            }
        }
    }

    public function toggleCareer(int $career): void
    {
        $ids = array_map('intval', $this->state['careerIds'] ?? []);
        $this->state['careerIds'] = in_array($career, $ids, true) ? array_values(array_diff($ids, [$career])) : [...$ids, $career];
        $this->recheckValidation();
    }

    /** Adds an empty row to a table of the form (`part` takes the question id). */
    public function addRow(string $table, ?int $question = null): void
    {
        $rows = ['seasons' => ['n' => '', 'from' => '', 'to' => '', 'reason' => ''], 'equipment' => ['spec' => '', 'items' => ''], 'challenges' => ['name' => '', 'n' => '', 'solution' => ''],
            'attendees' => ['project' => '', 'name' => '', 'speciality' => ''], 'part' => ['project' => '', 'name' => '', 'speciality' => '']];
        abort_unless(isset($rows[$table]), 422);
        if ($table === 'part') {
            abort_if($question === null, 422);
            $this->state['part'][$question][] = $rows['part'];
        } else {
            $this->state[$table][] = $rows[$table];
        }
    }

    public function removeRow(string $table, int $index, ?int $question = null): void
    {
        abort_unless(in_array($table, ['seasons', 'equipment', 'challenges', 'attendees', 'part'], true), 422);
        if ($table === 'part') {
            unset($this->state['part'][$question][$index]);
            $this->state['part'][$question] = array_values($this->state['part'][$question] ?? []);
        } else {
            unset($this->state[$table][$index]);
            $this->state[$table] = array_values($this->state[$table]);
        }
        $this->recheckValidation();
    }

    /** Eligibility check: adds a beneficiary of the meeting's professions to the attendees. */
    public function addAttendee(string $project, string $name, string $speciality = ''): void
    {
        foreach ($this->state['attendees'] ?? [] as $row) {
            if (($row['project'] ?? '') === $project) {
                return;
            }
        }
        $this->state['attendees'][] = ['project' => $project, 'name' => $name, 'speciality' => $speciality];
        $this->recheckValidation();
    }

    public function updatedState(mixed $value = null, ?string $key = null): void
    {
        if ($value && preg_match('/\Aopt\.(\d+)\.on\z/', (string) $key, $match)) {
            $this->keepGuildChoiceExclusive((int) $match[1]);
        }
        $this->recheckValidation();
    }

    /** Q9, as on the desktop: ticking "none" unticks the other options and clears their details, and ticking another option unticks "none". */
    private function keepGuildChoiceExclusive(int $ticked): void
    {
        foreach (app(ProfessionMeetingService::class)->catalog()['questions'] as $question) {
            $exclusive = ProfessionMeetingService::exclusiveOption($question);
            if ($exclusive === null || ! $question->options->contains('id', $ticked)) {
                continue;
            }
            foreach ($question->options as $option) {
                $id = (int) $option->id;
                if ($id !== $ticked && ($ticked === $exclusive || $id === $exclusive) && isset($this->state['opt'][$id])) {
                    $this->state['opt'][$id]['on'] = false;
                    // "None" also empties the guild and reference names written beside the other options.
                    $ticked === $exclusive && $this->state['opt'][$id]['text'] = '';
                }
            }
        }
    }

    private function recheckValidation(): void
    {
        if ($this->validateAsFinal === null || $this->getErrorBag()->has('state')) {
            return;
        }

        try {
            app(ProfessionMeetingService::class)->validateForm(auth()->user(), $this->city, $this->meetingId, $this->state, $this->validateAsFinal);
            $this->resetErrorBag();
        } catch (ValidationException $error) {
            $this->setErrorBag($error->validator->errors());
        }
    }

    /** The attendee row whose project box is being typed in (a path under `state`, e.g. `attendees.2` or `part.14.0`). */
    #[Locked]
    public ?string $activeRow = null;

    public function focusRow(string $path): void
    {
        abort_unless(preg_match('/\A(attendees\.\d{1,3}|part\.\d{1,4}\.\d{1,3})\z/', $path) === 1, 422);
        abort_unless(is_array(data_get($this->state, $path)), 422);
        $this->activeRow = $path;
    }

    /** Fill the row from a project eligible for the meeting. */
    public function pickRow(string $path, string $project): void
    {
        abort_unless(app(AccountAccess::class)->check(auth()->user(), $this->city, 'profession_meetings.manage'), 403);
        $this->focusRow($path);
        $careerIds = array_map('intval', $this->state['careerIds'] ?? []);
        $hit = app(ProfessionMeetingService::class)->beneficiaries(auth()->user(), $this->city, $careerIds, $project)->firstWhere('project', $project);
        abort_if($hit === null, 422);
        abort_if(in_array(strtoupper($hit->project), $this->otherSelectedProjects($path), true), 422);
        data_set($this->state, $path.'.project', $hit->project);
        data_set($this->state, $path.'.name', $hit->name);
        data_set($this->state, $path.'.speciality', $hit->speciality);
        $this->activeRow = null;
        $this->recheckValidation();
    }

    private function otherSelectedProjects(string $path): array
    {
        $parts = explode('.', $path);
        $index = (int) array_pop($parts);

        return collect(data_get($this->state, implode('.', $parts), []))->except($index)
            ->pluck('project')->map(fn ($value) => strtoupper(trim((string) $value)))->all();
    }

    public function saveDraft(): void
    {
        $this->persist(false);
    }

    public function saveFinal(): void
    {
        $this->persist(true);
    }

    private function persist(bool $final): void
    {
        $this->resetErrorBag();
        $creating = $this->meetingId === null;
        try {
            [$id, $version] = DB::transaction(function () use ($final) {
                $id = app(ProfessionMeetingService::class)->save(auth()->user(), $this->meetingId, $this->meetingId === null ? $this->city : null, $this->state, $final, $this->version);

                return [$id, (string) DB::table('profession_meetings')->where('id', $id)->value('updated_at')];
            });
        } catch (ValidationException $error) {
            $this->validateAsFinal = $final;
            $this->dispatch('meeting-validation-failed');

            throw $error;
        }
        $this->meetingId = $id;
        $this->version = $version;
        $this->locked = $final;
        $this->validateAsFinal = null;
        $this->dispatch('meeting-saved',
            message: __($final ? 'field.meeting.saved_final' : 'field.meeting.saved_draft'),
            url: $creating ? route('meetings.show', ['locale' => app()->getLocale(), 'meeting' => $id], absolute: false) : null,
            languageUrl: $creating ? route('meetings.show', ['locale' => app()->isLocale('ar') ? 'en' : 'ar', 'meeting' => $id], absolute: false) : null,
            savedState: $this->state,
        );
    }

    public function reopen(): void
    {
        abort_if($this->meetingId === null, 404);
        app(ProfessionMeetingService::class)->reopen(auth()->user(), $this->meetingId);
        session()->flash('status', __('field.meeting.reopened'));
        $this->redirectRoute('meetings.show', ['locale' => app()->getLocale(), 'meeting' => $this->meetingId], navigate: false);
    }

    public function delete(): void
    {
        abort_if($this->meetingId === null, 404);
        app(ProfessionMeetingService::class)->delete(auth()->user(), $this->meetingId, $this->version);
        session()->flash('status', __('field.deleted'));
        $this->redirectRoute('meetings.index', ['locale' => app()->getLocale()], navigate: false);
    }

    public function render(ProfessionMeetingService $service): View
    {
        $account = auth()->user();
        $access = app(AccountAccess::class);
        $careerIds = array_map('intval', $this->state['careerIds'] ?? []);
        $beneficiaries = $service->beneficiaries($account, $this->city, $careerIds);
        $canManage = $access->check($account, $this->city, 'profession_meetings.manage');
        $meeting = $this->meetingId === null ? null : DB::table('profession_meetings')
            ->where('id', $this->meetingId)->where('city_id', $this->city)->whereNull('deleted_at')
            ->first(['paper_registrar_account_id', 'program_registrar_account_id', 'edited_by_account_id']);
        $recorders = DB::table('web_accounts')->whereIn('id', array_filter([
            $meeting?->paper_registrar_account_id,
            $meeting?->program_registrar_account_id,
            $meeting?->edited_by_account_id,
        ]))->pluck('username', 'id');

        $rowHits = collect();
        if ($canManage && $this->activeRow !== null && is_array(data_get($this->state, $this->activeRow))) {
            $term = mb_substr(trim((string) data_get($this->state, $this->activeRow.'.project', '')), 0, 60);
            $usedProjects = $this->otherSelectedProjects($this->activeRow);
            $rowHits = ($term === '' ? $beneficiaries : $service->beneficiaries($account, $this->city, $careerIds, $term))
                ->reject(fn ($hit) => in_array(strtoupper($hit->project), $usedProjects, true))->take(6)->values();
        }

        return view('livewire.profession-meeting-form', [
            'paperRegistrar' => $recorders->get($meeting?->paper_registrar_account_id),
            'paperRegistrars' => $canManage ? $service->paperRegistrars($this->city)->orderBy('a.username')->pluck('a.username', 'a.id') : collect(),
            'programRegistrar' => $meeting === null ? $account->username : $recorders->get($meeting->program_registrar_account_id),
            'lastEditor' => $canManage ? $account->username : $recorders->get($meeting?->edited_by_account_id),
            'catalog' => $service->catalog(), 'careers' => $service->careers(), 'levels' => ProfessionMeetingService::LEVELS,
            'cityRow' => DB::table('cities')->where('id', $this->city)->first(),
            'canManage' => $canManage,
            'canDelete' => $this->meetingId !== null && $access->check($account, $this->city, 'profession_meetings.delete') && (! $this->locked || $access->check($account, $this->city, 'accounts.manage')),
            'canReopen' => $this->locked && $access->check($account, $this->city, 'accounts.manage'),
            'beneficiaries' => $beneficiaries,
            'activeRow' => $this->activeRow,
            'rowHits' => $rowHits,
            // The table follows its search box; the project-number suggestions above keep the unsearched list.
            'eligible' => trim($this->beneficiarySearch) === '' ? $beneficiaries : $service->beneficiaries($account, $this->city, $careerIds, mb_substr($this->beneficiarySearch, 0, 100)),
            'answered' => $this->answeredQuestions($service->catalog()),
            'specialities' => $canManage ? $service->specialities() : [],
            'optionTexts' => $canManage ? $service->optionTexts() : [],
        ]);
    }

    /**
     * The survey questions that have any answer in the form, by question id, for the progress shown in the section shortcuts.
     * Prefilled challenge names alone do not count; a count or a solution does.
     *
     * @return array<int, true>
     */
    private function answeredQuestions(array $catalog): array
    {
        $s = $this->state;
        $filled = fn (mixed $value): bool => trim(strip_tags((string) (is_array($value) ? '' : $value))) !== '';
        $anyRow = fn (mixed $rows, array $keys): bool => collect(is_array($rows) ? $rows : [])
            ->contains(fn ($row) => is_array($row) && collect($keys)->contains(fn ($key) => $filled($row[$key] ?? '')));
        $answered = [];
        foreach ($catalog['sections'] as $section) {
            foreach ($section->questions as $q) {
                $options = collect($q->options ?? [])->pluck('id')->map(fn ($id) => (int) $id);
                $has = match ($q->answer_type) {
                    'option_number' => $options->contains(fn ($id) => $filled($s['opt'][$id]['n'] ?? '')),
                    'multi_option' => $options->contains(fn ($id) => (bool) ($s['opt'][$id]['on'] ?? false)),
                    'text' => $filled($s['tx'][(int) $q->id] ?? ''),
                    'competition' => $anyRow($s['comp'] ?? [], ['n', 'reason']),
                    'season_table' => $anyRow($s['seasons'] ?? [], ['n', 'from', 'to', 'reason']),
                    'brand_table' => $filled($s['brands'] ?? ''),
                    'equipment_table' => $anyRow($s['equipment'] ?? [], ['spec', 'items']),
                    'challenge_table' => $anyRow($s['challenges'] ?? [], ['n', 'solution']),
                    'participant_table' => $anyRow($s['part'][(int) $q->id] ?? [], ['project', 'name']),
                    default => false,
                };
                $has && $answered[(int) $q->id] = true;
            }
        }

        return $answered;
    }
}
