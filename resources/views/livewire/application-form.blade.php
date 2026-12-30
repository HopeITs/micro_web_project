{{--
    The application form (M4.5) in the look of X17.5: the number and stage, the sections of the paper as a list with one open at a time, and one
    save bar. The fields, their order, names and rules are those of ApplicationFields / PersonFields; nothing is written before "Save".
--}}
<div wire:poll.20s="autosave" x-data="formPage({ draft: true })" class="fm-form">
    @php
        $en = app()->getLocale() === 'en';
        $locale = app()->getLocale();
        $sectionGrids = fn (string $section) => array_values(array_filter($grids, fn ($k) => \App\Services\Applications\ApplicationFields::GRIDS[$k]['section'] === $section));
        $switches = \App\Services\Applications\ApplicationFields::SWITCHES;
        $gridSwitches = \App\Services\Applications\ApplicationFields::gridSwitches();
        $governedFields = collect($switches)->pluck('fields')->flatten()->filter()->all();
        $parentFields = collect(\App\Services\Applications\ApplicationFields::flat(\App\Services\Applications\ApplicationFields::PROJECT, 'full'))->pluck('parent')->filter()->unique()->all();
        $missingAll = collect($steps)->sum(fn ($s) => count($s['missing']));
        $errorsAll = collect($steps)->sum('errors') + count($readinessIssues);
        // A full application is saved only after its readiness check (ApplicationService::readiness).
        $needsCheck = $stage === 'full' && ! ($readinessChecked && $readinessIssues === []);
        // Fields that belong together keep one line (12 columns): only where the kind of the field does not already say it.
        $sizes = ['project_subcategory_id' => 'm', 'career_id' => 'm', 'speciality' => 'm', 'project_type_id' => 'm', 'project_subtype_id' => 'm', 'request_date' => 'm', 'name' => 'w', 'requested_amount' => 'm', 'fund_type_id' => 'm',
            'full_name_en' => 'l', 'parish_id' => 'm', 'home_state_note' => 'l', 'profit_description' => 'w', 'lives_with_family_note' => 'l', 'aid_source_note' => 'w', 'work_years' => 'm'];
        $filledOf = fn (array $fields) => __('forms.page.filled', ['filled' => count(array_filter(array_keys($fields), fn ($f) => trim((string) ($form['person'][$f] ?? '')) !== '')), 'total' => count($fields)]);
        $first = $steps[0]['anchor'] ?? '';
    @endphp
    <div class="fm-body">
    {{-- X7 T2: the steps of the form in paper order, what each still needs, and a short review before saving. --}}
    <x-form.steps :steps="$steps" :label="__('applications.guide.title')">
        <div class="fm-review" data-review>
            @if($missingAll === 0 && $errorsAll === 0 && $needsCheck)
                <p>{{ __('applications.guide.ready_full') }}</p>
            @elseif($missingAll === 0 && $errorsAll === 0)
                <p class="is-ready"><x-hc.icon name="check" :size="16"/> {{ __('applications.guide.ready') }}</p>
            @else
                <p><strong>{{ __('applications.guide.before_save', ['count' => $missingAll + $errorsAll]) }}</strong></p>
                <ul>
                @foreach($steps as $s)
                    @foreach($s['missing'] as $label)<li><a href="#{{ $s['anchor'] }}">{{ $label }}</a> <span class="muted">· {{ $s['title'] }}</span></li>@endforeach
                    @if($s['errors'])<li><a href="#{{ $s['anchor'] }}">{{ trans_choice('applications.guide.errors', $s['errors'], ['count' => $s['errors']]) }}</a> <span class="muted">· {{ $s['title'] }}</span></li>@endif
                @endforeach
                @if($readinessIssues !== [])<li><button type="button" class="hc-pf-link" @click="list = false; reveal('readiness')">{{ __('applications.guide.readiness', ['count' => count($readinessIssues)]) }}</button></li>@endif
                </ul>
            @endif
        </div>
    </x-form.steps>
    <form wire:submit="save" class="fm-main">
        @if($pendingDraftAt !== '')
            <x-hc.alert type="info" :title="__('applications.drafts.pending_title')">
                {{ __('applications.drafts.pending', ['time' => $pendingDraftAt]) }}
                <span class="fm-alert-acts"><x-hc.button size="sm" variant="secondary" wire:click="restoreDraft">{{ __('applications.drafts.restore') }}</x-hc.button><x-hc.button size="sm" variant="ghost" wire:click="discardDraft">{{ __('applications.drafts.discard') }}</x-hc.button></span>
            </x-hc.alert>
        @endif
        @if($readinessIssues !== [] || ($readinessChecked && $stage === 'full'))
            <div id="readiness">
            @if($readinessIssues === [])
                <x-hc.alert type="success">{{ __('applications.ready') }}</x-hc.alert>
            @else
                <x-hc.alert type="danger" :title="__('fullapp.title').' ('.count($readinessIssues).')'">
                    <span style="display:block;max-height:220px;overflow:auto">@foreach($readinessIssues as $issue)• {{ $issue }}<br>@endforeach</span>
                </x-hc.alert>
            @endif
            </div>
        @endif
        @if($errors->any() && ! $errors->has('confirm'))<x-form.errors :count="count($errors->all())"/>@endif

        {{-- City, stage and project number, with the first section. Of a saved full application they are settled: folded in one line. --}}
        <div data-with-section="{{ $first }}" wire:ignore.self wire:key="strip">
        <x-form.fold class="fm-panel" :title="__('hc.city').' · '.__('applications.number').' · '.__('applications.stage')" :open="$savedStage !== 'full'"
            :note="($en ? $city->name_en : $city->name_ar).' · '.$city->code.'-'.$form['number'].' · '.__('hc.stage_'.$stage)">
            <div class="fm-grid">
                @if($cities->isNotEmpty())
                <x-form.field :label="__('hc.city')" for="a-city" :required="true" size="m">
                    <select class="hc-select" id="a-city" wire:model.live="form.city">@foreach($cities as $c)<option value="{{ $c->id }}">{{ $en ? $c->name_en : $c->name_ar }}</option>@endforeach</select>
                </x-form.field>
                @else
                <x-form.field :label="__('hc.city')" size="m" read :value="$en ? $city->name_en : $city->name_ar"/>
                @endif
                <x-form.field :label="__('applications.number')" for="a-number" size="m" :error="$errors->first('number')" :hint="$suggested ? __('applications.number_hint', ['number' => $suggested]) : __('applications.number_edit_hint')">
                    <div class="fm-prefix" dir="ltr"><span>{{ $city->code }}-</span><input class="hc-input ltr" id="a-number" wire:model="form.number" inputmode="numeric" dir="ltr" maxlength="10"></div>
                </x-form.field>
                <div class="hc-field fm-m">
                    <span class="hc-label">{{ __('applications.stage') }}</span>
                    <div class="fm-two" role="group" aria-label="{{ __('applications.stage') }}">
                        <button type="button" data-changes wire:click="setStage('preliminary')" aria-pressed="{{ $stage === 'preliminary' ? 'true' : 'false' }}" @disabled($savedStage === 'full')>{{ __('hc.stage_preliminary') }}</button>
                        <button type="button" data-changes wire:click="setStage('full')" aria-pressed="{{ $stage === 'full' ? 'true' : 'false' }}">{{ __('hc.stage_full') }}</button>
                    </div>
                    <p class="hc-hint">{{ $stage === 'full' ? ($savedStage === 'full' ? __('applications.stage_full_saved') : __('applications.stage_full_hint')) : __('applications.stage_preliminary_hint') }}</p>
                </div>
            </div>
        </x-form.fold>
        </div>

        {{-- Sections in the paper order of the desktop Application_New_Form (ApplicationForm::BLOCKS). --}}
        @foreach(\App\Livewire\ApplicationForm::BLOCKS as [$type, $group])
        @if($type === 'person')
        {{-- Beneficiary --}}
        <x-form.section id="step-person" wire:key="step-person" :title="__('applications.sections.beneficiary')" :first="$first === 'step-person'">
            @if($form['person_id'] === null && $projectId === null)
                <x-hc.field :label="__('applications.pick_beneficiary')" for="a-pick" :hint="__('applications.pick_hint')" class="fm-pick" data-form-skip>
                    <input class="hc-input" id="a-pick" type="search" wire:model.live.debounce.300ms="personSearch" placeholder="{{ __('people.pick_placeholder') }}" autocomplete="off">
                </x-hc.field>
                @if($picks->isNotEmpty())
                <div class="hc-chips">@foreach($picks as $p)<button type="button" class="hc-chip" data-changes wire:click="pickPerson({{ $p->id }})">{{ $p->name }} @if($p->national_number)<span class="muted ltr num">{{ $p->national_number }}</span>@endif</button>@endforeach</div>
                @endif
            @elseif($form['person_id'] !== null)
                <p class="fm-inline"><x-hc.icon name="check" :size="16"/> {{ __('applications.registered_person') }}
                    <a class="hc-pf-link" href="{{ route('people.show', ['locale' => $locale, 'person' => $form['person_id']]) }}" target="_blank">{{ __('applications.open_person') }}</a>
                    @if($projectId === null)<x-hc.button size="sm" variant="ghost" icon="x" wire:click="newPerson" data-changes>{{ __('applications.other_person') }}</x-hc.button>@endif</p>
            @endif

            @if($duplicates || $holders->isNotEmpty())
            <x-hc.alert type="warning" :title="__('people.duplicates_title')">
                @foreach($duplicates as $d)
                    <a class="row-link" href="{{ route('people.show', ['locale' => $locale, 'person' => $d->id]) }}" target="_blank">{{ $d->name }}</a> — {{ $d->city }} · {{ __('people.dup_'.$d->reason) }}@if($d->projects) · <span class="ltr">{{ implode('، ', $d->projects) }}</span>@endif
                    @if($form['person_id'] === null && $d->city === ($en ? $city->name_en : $city->name_ar))<x-hc.button size="sm" variant="ghost" wire:click="pickPerson({{ $d->id }})" data-changes>{{ __('applications.use_this_person') }}</x-hc.button>@endif<br>
                @endforeach
                @foreach($holders as $h)<a class="row-link" href="{{ route('people.show', ['locale' => $locale, 'person' => $h->id]) }}" target="_blank">{{ $h->name }}</a> — {{ __('people.dup_family') }}<br>@endforeach
                <span class="hc-choice fm-checks" style="margin-block-start:8px"><label><input type="checkbox" wire:model.live="confirmed">{{ __('people.not_same_person') }}</label></span>
            </x-hc.alert>
            @endif
            @error('confirm')<x-hc.alert type="danger"><span class="hc-error">{{ $message }}</span></x-hc.alert>@enderror
            @include('people._id-scan', ['target' => 'beneficiary'])

            @foreach($personGroups as $pgroup => $fields)
                @continue($pgroup === 'military' && ($form['person']['sex'] ?? '') !== 'male')
                @continue($fields === [])
                {{-- The document and the military service are extras: one line each, saying whether anything is filled. --}}
                @php($folded = in_array($pgroup, ['document', 'military'], true))
                @if($folded)
                <x-form.fold wire:key="pg-{{ $pgroup }}" data-group="{{ $pgroup }}" :title="__('people.groups.'.$pgroup)" :note="$filledOf($fields)">
                    @include('applications._person-fields', ['fields' => $fields])
                </x-form.fold>
                @else
                @if($pgroup !== 'identity')<h3>{{ __('people.groups.'.$pgroup) }}</h3>@endif
                @include('applications._person-fields', ['fields' => $fields])
                @endif
            @endforeach
        </x-form.section>

        @elseif($type === 'project')
        {{-- Project groups --}}
        @php($fields = $projectGroups[$group] ?? [])
        @continue($fields === [])
        @if($group === 'premises')
        {{-- Project-specific information (desktop t20): premises, project power sources, capacity, approvals, then the proposed budget. --}}
        <x-form.section id="step-premises" wire:key="step-premises" :title="__('applications.sections.premises')" :first="$first === 'step-premises'">
            <div class="fm-grid">
            @foreach(array_intersect_key($fields, array_flip(['place_type_id', 'place_address', 'place_note'])) as $field => $spec)
                <x-form.field :label="__('applications.fields.'.$field)" :for="'pr-'.$field" size="m" :error="$errors->first('form.project.'.$field)">
                    @include('people._input', ['model' => 'form.project.'.$field, 'id' => 'pr-'.$field, 'options' => $options[$field] ?? collect()])
                </x-form.field>
            @endforeach
            </div>
            @if(in_array('project_power_sources', $grids, true))
                @include('applications._grid', ['kind' => 'project_power_sources', 'options' => $gridOptions['project_power_sources']])
            @endif
            <div class="hc-field">
                <span class="hc-label">{{ __('applications.fields.amper_number') }}</span>
                <div class="fm-inline">
                    <input class="hc-input ltr" style="max-width:140px" type="text" inputmode="numeric" dir="ltr" id="pr-amper_number" wire:model="form.project.amper_number" aria-label="{{ __('applications.fields.amper_number') }}">
                    <div class="hc-choice" role="radiogroup" aria-label="{{ __('applications.fields.amper_type') }}">
                        @foreach(['1', '0'] as $unit)<label><input type="radio" value="{{ $unit }}" wire:model="form.project.amper_type">{{ __('applications.amper_units.'.$unit) }}</label>@endforeach
                    </div>
                </div>
                @error('form.project.amper_number')<p class="hc-error">{{ $message }}</p>@enderror @error('form.project.amper_type')<p class="hc-error">{{ $message }}</p>@enderror
            </div>
            <div>
            <h3>{{ __('applications.approvals') }}</h3>
            @foreach(['agreement_1', 'agreement_2', 'agreement_3', 'agreement_4', 'agreement_5'] as $agreement)
                <x-form.question :label="__('applications.fields.'.$agreement)" :model="'form.project.'.$agreement" :live="false" :error="$errors->first('form.project.'.$agreement)"/>
            @endforeach
            </div>
            @if(in_array('materials', $grids, true))
                <?php
                    $budgetTotal = '0';
                $budgetLocal = '0';
                $num = fn ($v) => is_numeric(str_replace(',', '', (string) $v)) ? str_replace(',', '', (string) $v) : '0';
                foreach ($form['grids']['materials'] ?? [] as $m) {
                    $budgetTotal = bcadd($budgetTotal, bcmul($num($m['quantity'] ?? ''), $num($m['price'] ?? ''), 4), 4);
                    $budgetLocal = bcadd($budgetLocal, $num($m['local_contribution'] ?? ''), 4);
                }
                $money = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ','), '0'), '.');
                ?>
                <div>
                <div class="fm-inline">
                    @if($canAttachBudget)<label class="hc-btn hc-btn-secondary hc-btn-sm" style="cursor:pointer;margin:0"><x-hc.icon name="clip" :size="16"/> {{ __('applications.budget.attach') }}<input type="file" class="sr-only" wire:model="budgetFile" accept=".pdf,.jpg,.jpeg,.png,.xlsx,.xls,.doc,.docx"></label>@endif
                    <span wire:loading wire:target="budgetFile" class="muted">…</span>
                    @if($budgetFile)<span>{{ __('applications.budget.pending', ['name' => $budgetFile->getClientOriginalName()]) }}</span>@endif
                    @if($budgetAttachments !== [])
                        <span>{{ __('applications.budget.attached') }}</span>
                        @foreach($budgetAttachments as $att)<a class="hc-pf-link" href="{{ route('attachments.file', ['locale' => $locale, 'attachment' => $att->id]) }}" target="_blank">{{ __('applications.budget.view') }}: {{ $att->original_name }}</a>@endforeach
                    @endif
                    @error('budgetFile')<span class="hc-error">{{ $message }}</span>@enderror
                </div>
                <p class="hc-hint">{{ __('applications.budget.hint') }}</p>
                </div>
                @include('applications._grid', ['kind' => 'materials', 'options' => $gridOptions['materials']])
                <p class="fm-sums">
                    <span>{{ __('applications.budget.total') }}: <strong class="num">{{ $money($budgetTotal) }}</strong></span>
                    <span>{{ __('applications.budget.local') }}: <strong class="num">{{ $money($budgetLocal) }}</strong></span>
                    <span>{{ __('applications.budget.remaining') }}: <strong class="num">{{ $money(bcsub($budgetTotal, $budgetLocal, 4)) }}</strong></span>
                </p>
            @endif
        </x-form.section>
        @else
        <x-form.section :id="'step-'.$group" wire:key="step-{{ $group }}" :title="__('applications.sections.'.$group)" :first="$first === 'step-'.$group">
            <div class="fm-grid">
            @foreach($fields as $field => $spec)
                <x-form.field :label="__('applications.fields.'.$field)" :for="'pr-'.$field" :spec="$spec" :size="$sizes[$field] ?? null" :required="($spec['required'] ?? false) || ($stage === 'full' && in_array($field, ['fund_type_id', 'requested_amount'], true))" :error="$errors->first('form.project.'.$field)"
                    :hint="isset($spec['parent']) && ($form['project'][$spec['parent']] ?? '') !== '' ? __('applications.filtered_by', ['parent' => __('applications.fields.'.$spec['parent'])]) : null">
                    @include('people._input', ['model' => 'form.project.'.$field, 'id' => 'pr-'.$field, 'options' => $options[$field] ?? collect(), 'parents' => in_array($field, $parentFields, true)])
                </x-form.field>
            @endforeach
            </div>
            @foreach($sectionGrids($group) as $kind)
                @include('applications._grid', ['kind' => $kind, 'options' => $gridOptions[$kind]])
            @endforeach
        </x-form.section>

        @endif
        @else
        {{-- The beneficiary's story, work, family and support, each with its grids --}}
        @php($fields = $applicantGroups[$group] ?? [])
        @continue($fields === [] && $sectionGrids($group) === [] && $group !== 'family')
        <x-form.section :id="'step-'.$group" wire:key="step-{{ $group }}" :title="__('applications.sections.'.$group)" :first="$first === 'step-'.$group">
            @if(array_intersect_key($switches, $fields) !== [])<p class="hc-hint">{{ __('forms.page.yes_opens') }}</p>@endif
            {{-- Desktop family block (t21): the family number comes first, then "lives with family" and the family table. --}}
            @if($group === 'family')
            <div class="fm-grid">
                <x-form.field :label="__('people.family_number')" for="a-family" size="m" :error="$errors->first('family_number')" :hint="$form['person_id'] ? __('applications.family_from_person') : __('people.family_number_hint')">
                    <input class="hc-input ltr" id="a-family" wire:model.live.debounce.400ms="form.family_number" maxlength="50" autocomplete="off" @disabled($form['person_id'] !== null && $form['family_number'] !== '')>
                </x-form.field>
            </div>
            @endif
            {{-- Plain fields of the section (fields governed by a question appear under that question instead). --}}
            @php($plain = array_diff_key($fields, $switches, array_flip($governedFields)))
            {{-- Story (desktop t2): story, goal, the goal checkboxes, how it is reached, applicant notes. --}}
            @php($chunks = $group === 'story' ? [array_intersect_key($plain, array_flip(['loss_story', 'goal'])), 'goals', array_diff_key($plain, array_flip(['loss_story', 'goal']))] : [$plain])
            @foreach($chunks as $chunk)
            @if($chunk === 'goals')
                @if(in_array('goals', $grids, true))
                @php($chosen = collect($form['grids']['goals'] ?? [])->pluck('goal_id')->map(fn ($g) => (string) $g)->all())
                <div class="hc-choice fm-checks" role="group" aria-label="{{ __('applications.grids.goals') }}">
                    @foreach($goalOptions as $g)
                        <label><input type="checkbox" wire:key="goal-{{ $g->id }}" wire:click="toggleGoal({{ $g->id }})" @checked(in_array((string) $g->id, $chosen, true))>{{ $g->label }}</label>
                    @endforeach
                </div>
                @endif
            @elseif($chunk !== [] && $group !== 'work')
            <div class="fm-grid">
            @foreach($chunk as $field => $spec)
                <x-form.field :label="__('applications.fields.'.$field)" :for="'af-'.$field" :spec="$spec" :size="$group === 'story' ? 'w' : ($sizes[$field] ?? null)" :error="$errors->first('form.applicant.'.$field)">
                    @include('people._input', ['model' => 'form.applicant.'.$field, 'id' => 'af-'.$field, 'options' => collect()])
                </x-form.field>
            @endforeach
            </div>
            @endif
            @endforeach

            {{-- Desktop family block: the family table comes before the loss, illness and property questions. --}}
            @if($group === 'family')
                @foreach(array_diff($sectionGrids($group), array_keys($gridSwitches)) as $kind)
                    @include('applications._grid', ['kind' => $kind, 'options' => $gridOptions[$kind]])
                    @if($kind === 'family')
                    <div aria-label="{{ __('applications.family_stats.title') }}">
                        <p class="fm-sums"><b>{{ __('applications.family_stats.title') }}</b>
                            @foreach(['total', 'active', 'inactive', 'working', 'not_working', 'studying', 'not_studying'] as $stat)
                                <span>{{ __('applications.family_stats.'.$stat) }}: <strong class="num">{{ $familyStats[$stat] }}</strong></span>
                            @endforeach
                        </p>
                        <p class="hc-hint">{{ __('applications.family_stats.hint') }}</p>
                    </div>
                    @endif
                @endforeach
            @endif

            {{-- Each yes/no question with what it opens, right under it. --}}
            <div>
            @foreach(array_intersect_key($switches, $fields) as $switch => $rule)
                @php($yes = ($form['applicant'][$switch] ?? '') === '1')
                @php($grid = isset($rule['grid']) && in_array($rule['grid'], $grids, true) && ($yes || isset($rule['only'])) ? $rule['grid'] : null)
                @php($opens = $yes && ($rule['fields'] ?? []) !== [])
                <x-form.question wire:key="q-{{ $switch }}" :label="__('applications.fields.'.$switch)" :model="'form.applicant.'.$switch" :id="'af-'.$switch" :error="$errors->first('form.applicant.'.$switch)">
                    @if(isset($undo[$switch]))
                        <x-hc.alert type="info">{{ __('applications.gate.taken', ['count' => count($undo[$switch]['rows']) + count($undo[$switch]['fields'])]) }}
                            <x-hc.button size="sm" variant="ghost" wire:click="undoSwitch('{{ $switch }}')" data-changes>{{ __('applications.gate.undo') }}</x-hc.button></x-hc.alert>
                    @endif
                    @if($opens)
                        <div class="fm-grid">
                        @foreach(array_intersect_key($fields, array_flip($rule['fields'])) as $field => $spec)
                            <x-form.field :label="__('applications.fields.'.$field)" :for="'af-'.$field" :spec="$spec" :size="$sizes[$field] ?? null" :error="$errors->first('form.applicant.'.$field)">
                                @include('people._input', ['model' => 'form.applicant.'.$field, 'id' => 'af-'.$field, 'options' => collect()])
                            </x-form.field>
                        @endforeach
                        </div>
                    @endif
                    @if($grid)@include('applications._grid', ['kind' => $grid, 'options' => $gridOptions[$grid], 'previousOnly' => ! $yes && isset($rule['only'])])@endif
                </x-form.question>
                {{-- Desktop work block: "works now", its table, then the years of experience, then education and courses. --}}
                @if($plain !== [] && $group === 'work' && $switch === 'has_work')
                <div class="fm-grid fm-between">
                @foreach($plain as $field => $spec)
                    <x-form.field :label="__('applications.fields.'.$field)" :for="'af-'.$field" :spec="$spec" :size="$sizes[$field] ?? null" :error="$errors->first('form.applicant.'.$field)">
                        @include('people._input', ['model' => 'form.applicant.'.$field, 'id' => 'af-'.$field, 'options' => collect()])
                    </x-form.field>
                @endforeach
                </div>
                @endif
            @endforeach
            </div>

            {{-- Tables of the section that no question governs. --}}
            @foreach($group === 'family' ? [] : array_diff($sectionGrids($group), array_keys($gridSwitches), ['goals']) as $kind)
                @include('applications._grid', ['kind' => $kind, 'options' => $gridOptions[$kind]])
            @endforeach
        </x-form.section>
        @endif
        @endforeach
        <x-form.pager/>

    <x-form.bar :unsaved="__('applications.guide.unsaved')">
        <x-slot:state>
            <span title="{{ __('applications.drafts.autosave_hint') }}">
                @if($dirty){{ __('applications.guide.unsaved') }}
                @elseif($draftSavedAt !== '')<x-hc.icon name="check" :size="16"/>{{ __('applications.drafts.saved_at', ['time' => $draftSavedAt]) }}
                @else{{ __('applications.guide.draft_auto') }}@endif
            </span>
        </x-slot:state>
        <x-slot:more>
            <a class="hc-btn hc-btn-ghost" href="{{ $projectId ? route('projects.show', ['locale' => $locale, 'project' => $projectId]) : route('projects.index', ['locale' => $locale]) }}">{{ __('people.cancel') }}</a>
            @if($stage === 'full')<x-hc.button variant="secondary" icon="check" wire:click="checkReadiness" x-on:click="pending = 'readiness'">{{ __('applications.check_ready') }}</x-hc.button>@endif
        </x-slot:more>
        <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="save"><span wire:loading.remove wire:target="save">{{ $projectId ? __('applications.save') : __('applications.save_new') }}</span><span wire:loading wire:target="save">{{ __('people.saving') }}</span></x-hc.button>
    </x-form.bar>
    </form>
    </div>
</div>
