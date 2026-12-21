<?php

namespace App\Livewire;

use App\Livewire\Concerns\ReadsIdScan;
use App\Services\Applications\ApplicationFields;
use App\Services\Applications\ApplicationService;
use App\Services\Attachments\AttachmentService;
use App\Services\Drafts\ApplicationDraftStore;
use App\Services\Identity\IdCardReader;
use App\Services\People\PeopleService;
use App\Services\People\PersonFields;
use App\Services\ProjectNumberAllocator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The interactive application form (M4.5): preliminary or full, in the paper order, with the beneficiary, the internal grids and the
 * project number, saved at once by ApplicationService. Nothing is written before "Save".
 */
class ApplicationForm extends Component
{
    use ReadsIdScan;

    /**
     * The sections in the order of the desktop Application_New_Form (Main_panel top to bottom): the project block, the story (full only),
     * the applicant's personal information, work, project premises (full only), family, support, and the profit description.
     * The order of the questions never changes (owner, 26 Nov 2026).
     */
    public const BLOCKS = [['project', 'project'], ['applicant', 'story'], ['person', null], ['applicant', 'work'], ['project', 'premises'], ['applicant', 'family'], ['applicant', 'aid'], ['project', 'extra']];

    /** The budget file chosen next to the budget; it is attached to the project when the application is saved. */
    public mixed $budgetFile = null;

    #[Locked]
    public ?int $projectId = null;

    /** Stage when the form was opened: a full application cannot go back. */
    #[Locked]
    public string $savedStage = '';

    /** @var array<string, mixed> */
    public array $form = [];

    public bool $confirmed = false;

    public string $personSearch = '';

    /** @var list<string> */
    public array $readinessIssues = [];

    public bool $readinessChecked = false;

    /** The draft this form autosaves to (one per application being edited, a new one per new form). */
    #[Locked]
    public string $draftId = '';

    /** Changed since the last autosave. */
    public bool $dirty = false;

    public string $draftSavedAt = '';

    /** An older draft of this application that may be restored (edit page). */
    public string $pendingDraftAt = '';

    /** @var array<string, array{rows: list<array>, fields: array<string, string>}> what a "No" answer took out, per question */
    public array $undo = [];

    public function mount(?int $projectId = null, ?int $personId = null, ?string $draft = null): void
    {
        $service = app(ApplicationService::class);
        $drafts = app(ApplicationDraftStore::class);
        $account = auth()->user();
        if ($draft !== null && $projectId === null) {
            $saved = $drafts->load($account, $draft) ?? abort(404);
            if ($saved['project_id'] !== null) {
                $this->redirectRoute('applications.edit', ['locale' => app()->getLocale(), 'project' => $saved['project_id']]);

                return;
            }
            $this->form = $saved['state'];
            $this->draftId = $draft;
            $this->draftSavedAt = substr((string) $saved['saved_at'], 11, 5);

            return;
        }
        if ($projectId !== null) {
            $this->form = $service->load($account, $projectId);
            $this->form['person'] = ApplicationService::birthYear($this->form['person']);
            $service->canWrite($account, (int) $this->form['city']) || abort(403);
            $this->projectId = $projectId;
            $this->savedStage = $this->form['stage'];
            $this->draftId = ApplicationDraftStore::newId($projectId);
            $pending = $drafts->load($account, $this->draftId);
            $this->pendingDraftAt = $pending ? str_replace('T', ' ', substr((string) $pending['saved_at'], 0, 16)) : '';
        } else {
            $this->draftId = ApplicationDraftStore::newId();
            $cities = $service->cities($account);
            $cities !== [] || abort(403);
            $city = $cities[0];
            if ($personId !== null) {
                $person = app(PeopleService::class)->person($account, $personId);
                in_array((int) $person->city_id, $cities, true) || abort(403);
                $city = (int) $person->city_id;
            }
            $this->form = $service->blank($account, $city);
            if ($personId !== null) {
                $this->pickPerson($personId);
            }
            $this->dirty = false;
        }
    }

    private function service(): ApplicationService
    {
        return app(ApplicationService::class);
    }

    public function updatedFormCity(): void
    {
        $this->dirty = true;
        if ($this->projectId !== null) {
            return;
        }
        $city = (int) $this->form['city'];
        $this->service()->canWrite(auth()->user(), $city) || abort(403);
        $fresh = $this->service()->blank(auth()->user(), $city, $this->form['stage']);
        // Keep what was typed, except the city's own lists, the number and any picked person of another city.
        $fresh['project'] = array_merge($this->form['project'], ['street_id' => '']);
        $fresh['applicant'] = $this->form['applicant'];
        $fresh['person'] = array_merge($this->form['person'], ['street_id' => '', 'priest_id' => '', 'second_priest_id' => '']);
        $fresh['grids'] = array_merge($fresh['grids'], array_intersect_key($this->form['grids'], array_flip(['materials', 'project_power_sources', 'risks'])));
        $this->form = $fresh;
        $this->confirmed = false;
    }

    public function updated(string $property): void
    {
        if (preg_match('/^form\.(person\.(national_number|first_name|last_name|father_name)|family_number)$/', $property)) {
            $this->confirmed = false;
        }
        if (preg_match('/^form\.project\.(\w+)$/', $property, $m)) {
            $this->followParents($m[1]);
        }
        if (preg_match('/^form\.applicant\.(\w+)$/', $property, $m) && isset(ApplicationFields::SWITCHES[$m[1]]) && ($this->form['applicant'][$m[1]] ?? '') !== '1') {
            $this->closeSwitch($m[1]);
        }
        $this->readinessChecked = false;
        if (str_starts_with($property, 'form.')) {
            $this->dirty = true;
        }
    }

    /**
     * Dependent lists: a changed parent clears a child that no longer belongs to it; a career chosen before its field fills the field.
     */
    private function followParents(string $changed): void
    {
        $fields = ApplicationFields::flat(ApplicationFields::PROJECT, 'full');
        foreach ($fields as $field => $spec) {
            if (($spec['parent'] ?? null) === $changed && ($this->form['project'][$field] ?? '') !== '') {
                $parent = (int) DB::table($spec['table'])->where('id', (int) $this->form['project'][$field])->value($spec['parent_column']);
                if ((string) $parent !== (string) $this->form['project'][$changed]) {
                    $this->form['project'][$field] = '';
                }
            }
        }
        $spec = $fields[$changed] ?? [];
        if (isset($spec['parent']) && ($this->form['project'][$changed] ?? '') !== '' && ($this->form['project'][$spec['parent']] ?? '') === '') {
            $this->form['project'][$spec['parent']] = (string) (DB::table($spec['table'])->where('id', (int) $this->form['project'][$changed])->value($spec['parent_column']) ?? '');
        }
    }

    /** "No" (or no answer) to a question: its rows and fields leave the form, kept for undo until saving. */
    private function closeSwitch(string $switch): void
    {
        $rule = ApplicationFields::SWITCHES[$switch];
        $taken = ['rows' => [], 'fields' => []];
        if (isset($rule['grid'])) {
            $kind = $rule['grid'];
            $keep = [];
            foreach ($this->form['grids'][$kind] as $row) {
                if (ApplicationFields::governed($switch, $row)) {
                    $taken['rows'][] = $row;
                    if (! empty($row['id'])) {
                        $this->form['removed'][$kind][] = (int) $row['id'];
                    }
                } else {
                    $keep[] = $row;
                }
            }
            $this->form['grids'][$kind] = $keep;
        }
        foreach ($rule['fields'] ?? [] as $field) {
            if (($this->form['applicant'][$field] ?? '') !== '') {
                $taken['fields'][$field] = $this->form['applicant'][$field];
                $this->form['applicant'][$field] = '';
            }
        }
        if ($taken['rows'] !== [] || $taken['fields'] !== []) {
            $this->undo[$switch] = $taken;
        }
    }

    /** Brings back what answering "No" took out, and answers "Yes" again. */
    public function undoSwitch(string $switch): void
    {
        $taken = $this->undo[$switch] ?? null;
        if ($taken === null || ! isset(ApplicationFields::SWITCHES[$switch])) {
            return;
        }
        $rule = ApplicationFields::SWITCHES[$switch];
        if (isset($rule['grid'])) {
            $kind = $rule['grid'];
            $ids = array_map(fn ($r) => (int) ($r['id'] ?? 0), $taken['rows']);
            $this->form['removed'][$kind] = array_values(array_diff($this->form['removed'][$kind] ?? [], $ids));
            $this->form['grids'][$kind] = array_merge($this->form['grids'][$kind], $taken['rows']);
        }
        foreach ($taken['fields'] as $field => $value) {
            $this->form['applicant'][$field] = $value;
        }
        $this->form['applicant'][$switch] = '1';
        unset($this->undo[$switch]);
        $this->dirty = true;
    }

    /** Called every 20 seconds by the page: keeps an encrypted draft when something changed. */
    public function autosave(): void
    {
        if (! $this->dirty || $this->draftId === '') {
            return;
        }
        app(ApplicationDraftStore::class)->save(auth()->user(), $this->draftId, $this->form, $this->projectId);
        $this->dirty = false;
        $this->draftSavedAt = now()->format('H:i');
    }

    /** Edit page: replaces the form with the older draft of this application. */
    public function restoreDraft(): void
    {
        $saved = app(ApplicationDraftStore::class)->load(auth()->user(), $this->draftId);
        if ($saved !== null && (int) ($saved['project_id'] ?? 0) === $this->projectId) {
            $this->form = $saved['state'];
            $this->form['city'] = (int) $this->form['city'];
            $this->dirty = true;
        }
        $this->pendingDraftAt = '';
    }

    public function discardDraft(): void
    {
        app(ApplicationDraftStore::class)->discard(auth()->user(), $this->draftId);
        $this->pendingDraftAt = '';
        $this->draftSavedAt = '';
    }

    public function setStage(string $stage): void
    {
        $this->dirty = true;
        if ($this->savedStage === 'full') {
            return;
        }
        $this->form['stage'] = $stage === 'full' ? 'full' : 'preliminary';
        $this->readinessChecked = false;
    }

    /** Takes a registered person of the city as the beneficiary, with their family and sub-tables. */
    public function pickPerson(int $id): void
    {
        $this->dirty = true;
        $people = app(PeopleService::class);
        $person = $people->person(auth()->user(), $id);
        (int) $person->city_id === (int) $this->form['city'] || abort(404);
        $this->form['person_id'] = $id;
        $this->form['person'] = ApplicationService::birthYear(ApplicationService::strings(PersonFields::personFlat(), (array) $person));
        $family = DB::table('family_members as m')->join('families as f', 'f.id', '=', 'm.family_id')->where('m.person_id', $id)->whereNull('m.deleted_at')->orderBy('m.id')->first(['f.id', 'f.family_number']);
        $this->form['family_number'] = $family ? (string) $family->family_number : '';
        foreach (ApplicationFields::GRIDS as $kind => $grid) {
            if ($grid['owner'] === 'project') {
                continue;
            }
            if ($grid['owner'] === 'person') {
                $this->form['grids'][$kind] = app(ApplicationService::class)->personGridRows($kind, $id);
                $this->form['removed'][$kind] = [];

                continue;
            }
            $definition = ApplicationFields::grid($kind);
            $rows = $grid['owner'] === 'family'
                ? ($family ? DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->where('m.family_id', $family->id)->where('m.person_id', '<>', $id)->whereNull('m.deleted_at')->whereNull('p.deleted_at')->orderBy('m.id')
                    ->get(['m.id', 'm.relation_id', 'm.education_level_id', 'm.education_specialty_id', 'm.has_work', 'm.work_name', ...array_map(fn ($c) => 'p.'.$c, ApplicationFields::FAMILY_PERSON)]) : collect())
                : DB::table($definition['table'])->where('person_id', $id)->whereNull('deleted_at')->orderBy('id')->get();
            $this->form['grids'][$kind] = $rows->map(fn ($r) => ['id' => (int) $r->id] + ApplicationService::strings($definition['fields'], (array) $r))->values()->all();
            $this->form['removed'][$kind] = [];
        }
        $this->personSearch = '';
        $this->confirmed = false;
    }

    /** Back to a new beneficiary (only before the application is saved). */
    public function newPerson(): void
    {
        $this->dirty = true;
        if ($this->projectId !== null) {
            return;
        }
        $blank = $this->service()->blank(auth()->user(), (int) $this->form['city'], $this->form['stage']);
        $this->form['person_id'] = null;
        $this->form['person'] = $blank['person'];
        $this->form['family_number'] = '';
        foreach (ApplicationFields::GRIDS as $kind => $grid) {
            if ($grid['owner'] !== 'project') {
                $this->form['grids'][$kind] = [];
                $this->form['removed'][$kind] = [];
            }
        }
    }

    public function addRow(string $kind): void
    {
        $this->dirty = true;
        isset(ApplicationFields::GRIDS[$kind]) || abort(404);
        $row = ['id' => null] + array_fill_keys(array_keys(ApplicationFields::grid($kind)['fields']), '');
        if (array_key_exists('person_id', $row)) {
            $row['person_id'] = $kind === 'family_work' ? '' : 'self';
        }
        $switch = ApplicationFields::gridSwitches()[$kind] ?? null;
        if ($switch !== null && ($this->form['applicant'][$switch] ?? '') !== '1') {
            $only = ApplicationFields::SWITCHES[$switch]['only'] ?? null;
            if ($only === null) {
                return; // the whole table opens only after "Yes"
            }
            // Only the governed rows are closed: a new row is of the other kind (a previous job).
            foreach ($only as $field => $value) {
                $row[$field] = $value === 'yes' ? 'no' : '';
            }
        }
        $this->form['grids'][$kind][] = $row;
    }

    /** Ticks or unticks one of the beneficiary's loan goals (desktop checkbox list). */
    public function toggleGoal(int $goalId): void
    {
        DB::table('goals')->where('id', $goalId)->where('is_active', true)->exists() || abort(404);
        $rows = $this->form['grids']['goals'] ?? [];
        foreach ($rows as $i => $row) {
            if ((string) ($row['goal_id'] ?? '') === (string) $goalId) {
                $this->removeRow('goals', (int) $i);

                return;
            }
        }
        $this->dirty = true;
        $this->form['grids']['goals'][] = ['id' => null, 'goal_id' => (string) $goalId];
    }

    protected function idScanCity(): int
    {
        return (int) $this->form['city'];
    }

    /** The beneficiary, or one row of the family table. */
    protected function idScanTarget(string $target): ?array
    {
        if ($target === 'beneficiary') {
            return ['form.person', [...IdCardReader::FIELDS, 'nationality', 'id_document_type']];
        }
        if (preg_match('/\Afamily-(\d+)\z/', $target, $m) === 1 && isset($this->form['grids']['family'][(int) $m[1]])) {
            return ['form.grids.family.'.$m[1], ApplicationFields::FAMILY_PERSON];
        }

        return null;
    }

    protected function idScanApplied(): void
    {
        $this->dirty = true;
    }

    public function removeRow(string $kind, int $index): void
    {
        $this->idReading = []; // row numbers move
        $this->idScanTarget = '';
        $this->dirty = true;
        $row = $this->form['grids'][$kind][$index] ?? null;
        if ($row === null) {
            return;
        }
        if (! empty($row['id'])) {
            $this->form['removed'][$kind][] = (int) $row['id'];
        }
        unset($this->form['grids'][$kind][$index]);
        $this->form['grids'][$kind] = array_values($this->form['grids'][$kind]);
        $this->resetErrorBag();
    }

    private function showErrors(ValidationException $e): void
    {
        foreach ($e->errors() as $field => $messages) {
            if ($field === 'readiness') {
                $this->readinessIssues = $messages;
                $this->readinessChecked = true;

                continue;
            }
            $field = $field === 'project_number' ? 'number' : $field; // ProjectNumberAllocator's key
            $this->addError(in_array($field, ['confirm', 'number', 'family_number'], true) ? $field : 'form.'.$field, $messages[0]);
        }
    }

    /** Lists what a full application still lacks, without saving. */
    public function checkReadiness(): void
    {
        $this->resetErrorBag();
        $this->readinessIssues = [];
        try {
            $values = $this->service()->validateState($this->form, $this->projectId, stageRules: false);
            $this->readinessIssues = $this->service()->readiness($this->form, $values);
            $this->readinessChecked = true;
        } catch (ValidationException $e) {
            $this->showErrors($e);
        }
    }

    /**
     * The form state comes back from the browser: its city must be one the account writes applications in (the project's own city
     * once saved), and a beneficiary must be a person of that city (the one already saved on the project always stands).
     */
    private function guardState(): void
    {
        $account = auth()->user();
        $city = (int) ($this->form['city'] ?? 0);
        $this->service()->canWrite($account, $city) || abort(403);
        if ($this->projectId !== null) {
            (int) $this->service()->project($account, $this->projectId)->city_id === $city || abort(403);
        }
        $person = $this->form['person_id'] ?? null;
        if ($person !== null && ! ($this->projectId !== null && $this->service()->isBeneficiary($this->projectId, (int) $person))) {
            (int) app(PeopleService::class)->person($account, (int) $person)->city_id === $city || abort(404);
        }
    }

    public function save(): void
    {
        $this->guardState();
        $this->resetErrorBag();
        $this->readinessIssues = [];
        try {
            $id = $this->service()->save(auth()->user(), $this->form, $this->projectId, $this->confirmed);
        } catch (ValidationException $e) {
            $this->showErrors($e);
            $this->dispatch('form-errors');
            $this->dirty = true;
            $this->autosave(); // keep the typed work even when it cannot be saved yet

            return;
        }
        if ($this->budgetFile !== null) {
            try {
                $type = (int) DB::table('attachment_types')->where('name_en', 'Budget proposal')->value('id');
                app(AttachmentService::class)->upload(auth()->user(), 'project', $id, $type, [$this->budgetFile]);
            } catch (ValidationException|AuthorizationException|HttpException) {
                session()->flash('warning', __('applications.budget.failed'));
            }
        }
        // The identity scans read on this form belong to the request, as on the desktop ("IDs: personal, family, military").
        $this->attachIdScans('project', $id, (int) $this->form['city']);
        app(ApplicationDraftStore::class)->discard(auth()->user(), $this->draftId);
        session()->flash('status', $this->projectId ? __('applications.updated') : __('applications.created'));
        $this->redirectRoute('projects.show', ['locale' => app()->getLocale(), 'project' => $id]);
    }

    /** Whom a loss, illness, property or aid row can be about: the beneficiary and the saved members of their family, with the relation. */
    private function memberOptions(): Collection
    {
        $en = app()->getLocale() === 'en';
        $person = (object) $this->form['person'];
        $name = trim(implode(' ', array_filter([$person->first_name ?? '', $person->father_name ?? '', $person->last_name ?? ''])));
        $list = collect([(object) ['id' => 'self', 'label' => $name !== '' ? $name : __('applications.beneficiary_self'), 'relation' => __('applications.beneficiary_self'), 'group' => null]]);
        $relations = DB::table('relations')->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        $relation = fn ($id) => $id !== '' && $id !== null && isset($relations[(int) $id]) ? ($en && $relations[(int) $id]->name_en ? $relations[(int) $id]->name_en : $relations[(int) $id]->name_ar) : '';
        if ($this->form['person_id'] !== null) {
            $familyId = DB::table('family_members')->where('person_id', $this->form['person_id'])->whereNull('deleted_at')->orderBy('id')->value('family_id');
            $rows = $familyId === null ? collect() : DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')
                ->where('m.family_id', $familyId)->where('m.person_id', '<>', $this->form['person_id'])->whereNull('m.deleted_at')->whereNull('p.deleted_at')->orderBy('m.id')
                ->get(['p.id', 'p.first_name', 'p.father_name', 'p.last_name', 'm.relation_id']);
            $list = $list->concat($rows->map(fn ($m) => (object) [
                'id' => (string) $m->id, 'label' => trim(implode(' ', array_filter([$m->first_name, $m->father_name, $m->last_name]))),
                'relation' => $relation($m->relation_id), 'group' => null,
            ]));
        }
        // Members typed in the family table but not saved yet are chosen by their row; they are linked when the application is saved.
        foreach (array_values($this->form['grids']['family'] ?? []) as $i => $row) {
            if (empty($row['id'])) {
                $label = trim(implode(' ', array_filter([$row['first_name'] ?? '', $row['father_name'] ?? '', $row['last_name'] ?? ''])));
                $list->push((object) ['id' => 'row-'.$i, 'label' => $label !== '' ? $label : '#'.($i + 1), 'relation' => $relation($row['relation_id'] ?? ''), 'group' => null]);
            }
        }

        return $list;
    }

    /** Family figures from the family table: size, active by residence status, working, studying. @return array<string, int> */
    private function familyStats(): array
    {
        $active = DB::table('person_states')->where('type', 'Active')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $students = DB::table('education_levels')->where('name_en', 'Student')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $rows = collect($this->form['grids']['family'] ?? []);
        $count = fn (callable $f): int => $rows->filter($f)->count();
        $total = $rows->count();
        $isActive = fn ($r) => in_array((string) ($r['person_state_id'] ?? ''), $active, true);
        $working = $count(fn ($r) => ($r['has_work'] ?? '') === '1');
        $studying = $count(fn ($r) => in_array((string) ($r['education_level_id'] ?? ''), $students, true));

        return ['total' => $total, 'active' => $count($isActive), 'inactive' => $total - $count($isActive), 'working' => $working, 'not_working' => $total - $working, 'studying' => $studying, 'not_studying' => $total - $studying];
    }

    /** The saved budget files of the project (type "Budget proposal"), for the link next to the budget. @return list<object> */
    private function budgetAttachments(): array
    {
        if ($this->projectId === null) {
            return [];
        }

        return DB::table('attachments as a')->join('attachment_types as t', 't.id', '=', 'a.attachment_type_id')->where('a.project_id', $this->projectId)->where('t.name_en', 'Budget proposal')
            ->whereNull('a.deleted_at')->orderByDesc('a.id')->get(['a.id', 'a.original_name'])->all();
    }

    /**
     * The step guide (X7 T2): each shown section in paper order with how many of its answers are filled, the required ones still
     * empty and the errors in it, so the form can be followed and reviewed before saving.
     *
     * @return list<array{key: string, anchor: string, title: string, filled: int, total: int, missing: list<string>, errors: int}>
     */
    private function steps(array $projectGroups, array $applicantGroups, array $personGroups, array $grids): array
    {
        $stage = $this->form['stage'];
        $errorKeys = array_keys($this->getErrorBag()->messages());
        $sectionGrids = fn (string $section) => array_values(array_filter($grids, fn ($k) => ApplicationFields::GRIDS[$k]['section'] === $section));
        $governed = [];
        foreach (ApplicationFields::SWITCHES as $switch => $rule) {
            foreach (($this->form['applicant'][$switch] ?? '') === '1' ? [] : $rule['fields'] ?? [] as $field) {
                $governed[$field] = true;
            }
        }
        $steps = [];
        foreach (self::BLOCKS as [$type, $group]) {
            $extra = [];
            $kinds = [];
            if ($type === 'person') {
                $fields = [];
                foreach ($personGroups as $name => $list) {
                    if ($name !== 'military' || ($this->form['person']['sex'] ?? '') === 'male') {
                        $fields += $list;
                    }
                }
                $key = 'person';
                $title = __('applications.sections.beneficiary');
                $extra = ['confirm'];
            } elseif ($type === 'project') {
                $fields = $projectGroups[$group] ?? [];
                if ($fields === []) {
                    continue;
                }
                [$key, $title] = [$group, __('applications.sections.'.$group)];
                $kinds = $group === 'premises' ? array_intersect(['project_power_sources', 'materials'], $grids) : $sectionGrids($group);
            } else {
                $fields = array_diff_key($applicantGroups[$group] ?? [], $governed);
                $kinds = $sectionGrids($group);
                if ($fields === [] && $kinds === [] && $group !== 'family') {
                    continue;
                }
                [$key, $title] = [$group, __('applications.sections.'.$group)];
                $extra = $group === 'family' ? ['family_number'] : [];
            }
            $values = $type === 'person' ? $this->form['person'] : $this->form[$type];
            $filled = 0;
            $missing = [];
            foreach ($fields as $field => $spec) {
                $value = trim((string) ($values[$field] ?? ''));
                $filled += $value !== '' ? 1 : 0;
                $required = ($spec['required'] ?? false) || ($type === 'project' && $stage === 'full' && in_array($field, ['fund_type_id', 'requested_amount'], true));
                if ($required && $value === '') {
                    $missing[] = __(($type === 'person' ? 'people.fields.' : 'applications.fields.').$field);
                }
            }
            $prefixes = array_merge(
                array_map(fn ($f) => 'form.'.($type === 'person' ? 'person' : $type).'.'.$f, array_keys($fields)),
                array_map(fn ($k) => 'form.grids.'.$k.'.', $kinds),
                $extra,
            );
            $errors = count(array_filter($errorKeys, function ($error) use ($prefixes) {
                foreach ($prefixes as $prefix) {
                    if ($error === $prefix || str_starts_with($error, rtrim($prefix, '.').'.')) {
                        return true;
                    }
                }

                return false;
            }));
            $steps[] = ['key' => $key, 'anchor' => 'step-'.$key, 'title' => $title, 'filled' => $filled, 'total' => count($fields), 'missing' => $missing, 'errors' => $errors];
        }

        return $steps;
    }

    public function render(): View
    {
        $this->guardState();
        $service = $this->service();
        $people = app(PeopleService::class);
        $account = auth()->user();
        $city = (int) $this->form['city'];
        $stage = $this->form['stage'];
        $projectFields = ApplicationFields::flat(ApplicationFields::PROJECT, 'full');
        // Person and project both have street_id: their options are built apart so each keeps its own value.
        $personOptions = $people->optionsFor(PersonFields::personFlat(), $city, $this->form['person']);
        $options = $people->optionsFor($projectFields, $city, $this->form['project']);
        $gridOptions = [];
        foreach (ApplicationFields::grids($stage) as $kind) {
            $gridOptions[$kind] = $people->optionsFor(ApplicationFields::grid($kind)['fields'], $city);
        }
        $memberList = $this->memberOptions();
        foreach (ApplicationFields::MEMBER_GRIDS as $kind) {
            if (isset($gridOptions[$kind])) {
                $gridOptions[$kind]['person_id'] = $kind === 'family_work' ? $memberList->reject(fn ($o) => $o->id === 'self')->prepend((object) ['id' => '', 'label' => __('people.choose'), 'relation' => '', 'group' => null])->values() : $memberList;
            }
        }
        $duplicates = $people->duplicates($account, $city, $this->form['person'], $this->form['person_id']);
        // The person's own current applications are not a duplicate warning on their own application.
        if ($this->projectId !== null) {
            $duplicates = array_values(array_filter($duplicates, fn ($d) => $d->id !== $this->form['person_id']));
        }

        $projectGroups = array_map(fn ($g) => array_filter($g, fn ($s) => $stage === 'full' || ! ($s['full'] ?? false)), ApplicationFields::PROJECT);
        $applicantGroups = array_map(fn ($g) => array_filter($g, fn ($s) => $stage === 'full' || ! ($s['full'] ?? false)), ApplicationFields::APPLICANT);
        $personGroups = array_map(fn ($g) => array_diff_key($g, $stage === 'full' ? [] : array_flip(ApplicationFields::PERSON_FULL_ONLY)), array_diff_key(PersonFields::PERSON, ['other' => 1]));
        $grids = ApplicationFields::grids($stage);

        return view('livewire.application-form', [
            'stage' => $stage, 'city' => DB::table('cities')->where('id', $city)->first(),
            'cities' => $this->projectId === null ? $people->cities($account)->whereIn('id', $service->cities($account))->values() : collect(),
            'projectGroups' => $projectGroups, 'applicantGroups' => $applicantGroups, 'personGroups' => $personGroups,
            'steps' => $this->steps($projectGroups, $applicantGroups, $personGroups, $grids),
            'options' => $options, 'personOptions' => $personOptions, 'gridOptions' => $gridOptions, 'grids' => $grids,
            'duplicates' => $duplicates, 'familyStats' => $this->familyStats(), 'goalOptions' => $people->options('goals'), 'budgetAttachments' => $this->budgetAttachments(), 'canAttachBudget' => app(AttachmentService::class)->uploadTypes(auth()->user(), $city)->contains('name_en', 'Budget proposal'),
            'holders' => $this->form['person_id'] ? collect() : $people->familyHolders($city, (string) $this->form['family_number']),
            'picks' => $this->form['person_id'] === null && $this->projectId === null ? $people->pick($account, $city, $this->personSearch) : collect(),
            'suggested' => $this->projectId === null ? app(ProjectNumberAllocator::class)->suggest($city) : null,
        ]);
    }
}
