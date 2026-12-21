@php
    $en = app()->getLocale() === 'en';
    $dis = ! $canManage;
    $number = fn ($q) => $q->number;
@endphp
<div
    x-data="{
        panel: 'survey',
        savedState: JSON.stringify($wire.state),
        leavingWithPermission: false,
        hasUnsavedChanges() {
            return !this.leavingWithPermission && JSON.stringify(this.$wire.state) !== this.savedState;
        },
        saveMessage: '',
        saveMessageIsInfo: false,
        saveMessageTimer: null,
        saveMessageY: null,
        alignSaveMessage() {
            if (!this.saveMessage) return;
            const panel = this.$refs.savePanel?.getBoundingClientRect();
            if (!panel) return;
            this.saveMessageY = panel.top + panel.height / 2;
        },
        showSaveMessage(detail) {
            const duration = 3000;
            if (detail.url) window.history.replaceState(window.history.state, '', detail.url);
            if (detail.languageUrl) document.querySelector('[data-language-switch]')?.setAttribute('href', detail.languageUrl);
            if (detail.savedState) this.savedState = JSON.stringify(detail.savedState);
            this.saveMessageIsInfo = detail.info ?? false;
            this.saveMessage = detail.message;
            this.alignSaveMessage();
            window.clearTimeout(this.saveMessageTimer);
            this.saveMessageTimer = window.setTimeout(() => { this.saveMessage = ''; }, duration);
            this.$nextTick(() => {
                this.alignSaveMessage();
                const line = document.getElementById('meeting-save-progress');
                if (!line) return;
                line.getAnimations().forEach(animation => animation.cancel());
                if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                    line.animate([{ transform: 'scaleX(1)' }, { transform: 'scaleX(0)' }], { duration, fill: 'forwards' });
                }
            });
        },
        saveIfChanged(final, noChangesMessage) {
            if (this.$wire.meetingId !== null && !this.hasUnsavedChanges()) {
                this.showSaveMessage({ message: noChangesMessage, info: true });
                return;
            }
            return final ? this.$wire.saveFinal() : this.$wire.saveDraft();
        },
        destroy() {
            window.clearTimeout(this.saveMessageTimer);
        },
        confirmationMessage: '',
        confirmationLabel: '',
        confirmationCancelLabel: '',
        confirmationAction: null,
        confirmAction(message, action, label = null, cancelLabel = null) {
            this.confirmationMessage = message;
            this.confirmationLabel = label ?? this.$refs.surveyConfirmation.dataset.defaultLabel;
            this.confirmationCancelLabel = cancelLabel ?? this.$refs.surveyConfirmation.dataset.defaultCancelLabel;
            this.confirmationAction = action;
            this.$refs.surveyConfirmation.showModal();
        },
        proceed() {
            const action = this.confirmationAction;
            this.confirmationAction = null;
            this.$refs.surveyConfirmation.close();
            action?.();
        }
    }"
    x-on:meeting-attachment-notice.window="showSaveMessage($event.detail)"
    x-on:scroll.window.passive="alignSaveMessage()"
    x-on:resize.window="alignSaveMessage()"
    @if($canManage)
        x-on:meeting-saved="showSaveMessage($event.detail)"
        data-language-confirm="{{ __('field.meeting.language_unsaved') }}"
        data-leave-confirm="{{ __('field.meeting.leave_unsaved') }}"
        data-discard-label="{{ __('field.meeting.discard_changes') }}"
        data-stay-label="{{ __('field.meeting.stay_on_page') }}"
        x-on:input.capture="
            const field = $event.target;
            if (field.hasAttribute('data-meeting-count')) {
                field.value = field.value
                    .replace(/[٠-٩۰-۹]/g, digit => String(digit.charCodeAt(0) & 15))
                    .replace(/[^0-9]/g, '')
                    .slice(0, 6);
            }
        "
        x-on:meeting-validation-failed="$nextTick(() => {
            const error = $el.querySelector('[data-meeting-error]');
            if (error) {
                if (error.closest('#meeting-survey')) panel = 'survey';
                $nextTick(() => {
                    error.focus({ preventScroll: true });
                    error.scrollIntoView({ block: 'center' });
                });
            }
        })"
        x-on:click.window.capture="
            const link = $event.target.closest('a[href]');
            if (!link || !hasUnsavedChanges() || $event.defaultPrevented || $event.button !== 0
                || $event.ctrlKey || $event.metaKey || $event.shiftKey || $event.altKey
                || (link.target && link.target !== '_self') || link.hasAttribute('download')) return;
            const destination = new URL(link.href);
            const current = window.location;
            if (!['http:', 'https:'].includes(destination.protocol) || destination.searchParams.get('download') === '1'
                || (destination.origin === current.origin && destination.pathname === current.pathname
                    && destination.search === current.search && destination.hash !== current.hash)) return;
            $event.preventDefault();
            $event.stopPropagation();
            const message = link.hasAttribute('data-language-switch') ? $el.dataset.languageConfirm : $el.dataset.leaveConfirm;
            confirmAction(message, () => {
                leavingWithPermission = true;
                window.location.assign(destination.href);
            }, $el.dataset.discardLabel, $el.dataset.stayLabel);
        "
        x-on:beforeunload.window="
            if (hasUnsavedChanges()) {
                $event.preventDefault();
                $event.returnValue = '';
            }
        "
    @endif
>
    <dialog class="hc-meeting-delete-dialog" x-ref="surveyConfirmation" data-default-label="{{ __('field.meeting.confirm_continue') }}"
        data-default-cancel-label="{{ __('people.cancel') }}" wire:ignore.self
        x-on:close="confirmationAction = null"
        aria-labelledby="survey-confirmation-title" aria-describedby="survey-confirmation-message">
        <div class="hc-meeting-delete-heading">
            <span class="hc-meeting-delete-icon" aria-hidden="true"><x-hc.icon name="warning" :size="24"/></span>
            <div>
                <h2 class="hc-h2" id="survey-confirmation-title">{{ __('field.meeting.confirm_action') }}</h2>
                <p id="survey-confirmation-message" x-text="confirmationMessage"></p>
            </div>
        </div>
        <div class="hc-meeting-delete-actions">
            <x-hc.button type="button" variant="secondary" autofocus x-on:click="$refs.surveyConfirmation.close()"><span x-text="confirmationCancelLabel"></span></x-hc.button>
            <x-hc.button type="button" x-on:click="proceed()"><span x-text="confirmationLabel"></span></x-hc.button>
        </div>
    </dialog>
    <span class="sr-only" role="status" x-text="saveMessage"></span>
    {{-- Suggestions for every specialization box: the values already stored in projects and earlier meetings. --}}
    <script type="application/json" id="meeting-specialities">@json($specialities)</script>
    <script type="application/json" id="meeting-option-texts">@json((object) $optionTexts)</script>
    <template x-teleport="body">
        <div class="hc-meeting-save-toast" x-show="saveMessage" x-cloak aria-hidden="true"
            x-bind:style="saveMessageY === null ? {} : { '--meeting-toast-y': saveMessageY + 'px' }">
            <span class="hc-meeting-save-icon" x-show="!saveMessageIsInfo"><x-hc.icon name="check" :size="18"/></span>
            <span class="hc-meeting-save-icon" x-show="saveMessageIsInfo"><x-hc.icon name="info" :size="18"/></span>
            <span x-text="saveMessage"></span>
            <span class="hc-meeting-save-progress" id="meeting-save-progress"></span>
        </div>
    </template>
    @if($notice)<x-hc.alert type="success" style="margin-block-end:16px">{{ $notice }}</x-hc.alert>@endif
    @if($locked && $meetingId)
        <div class="hc-toolbar hc-meeting-export-actions">
            <x-hc.button variant="secondary" size="sm" icon="file" :href="route('meetings.print', ['locale' => app()->getLocale(), 'meeting' => $meetingId, 'kind' => 'minutes'])" target="_blank">{{ __('paper_meeting.print_minutes') }}</x-hc.button>
            <x-hc.button variant="secondary" size="sm" icon="file" :href="route('meetings.print', ['locale' => app()->getLocale(), 'meeting' => $meetingId, 'kind' => 'survey'])" target="_blank">{{ __('paper_meeting.print_survey') }}</x-hc.button>
            <x-hc.button variant="secondary" size="sm" icon="file" :href="route('meetings.word', ['locale' => app()->getLocale(), 'meeting' => $meetingId, 'kind' => 'minutes'])">{{ __('paper_meeting.word_minutes') }}</x-hc.button>
            <x-hc.button variant="secondary" size="sm" icon="file" :href="route('meetings.word', ['locale' => app()->getLocale(), 'meeting' => $meetingId, 'kind' => 'survey'])">{{ __('paper_meeting.word_survey') }}</x-hc.button>
        </div>
    @endif
    @if($locked)<x-hc.alert type="info" style="margin-block-end:16px">{{ __($canManage ? 'field.meeting.final_edit_hint' : 'field.meeting.state_final') }}
        @if($canReopen)<x-hc.button size="sm" variant="secondary" data-confirm-message="{{ __('field.meeting.reopen_confirm') }}" x-on:click="confirmAction($el.dataset.confirmMessage, () => $wire.reopen())">{{ __('field.meeting.reopen') }}</x-hc.button>@endif</x-hc.alert>@endif
    @if($errors->has('state'))
        <x-hc.alert type="danger" data-meeting-error tabindex="-1">{{ $errors->first('state') }}</x-hc.alert>
    @endif

    <x-hc.card style="margin-block-end:16px">
        <h2 class="hc-h2">{{ __('field.meeting.header') }} · {{ $en ? $cityRow->name_en : $cityRow->name_ar }}
            @if($meetingId)<x-hc.badge>{{ $locked ? __('field.meeting.state_final') : __('field.meeting.state_draft') }}</x-hc.badge>@endif</h2>
        @php($chosenIds = array_map('intval', $state['careerIds'] ?? []))
        @php($selectedCareers = $careers->whereIn('id', $chosenIds))
        @php($selectableCareers = $careers->reject(fn ($career) => in_array(trim($career->label), ['-', '–', '—'], true)))
        <div class="hc-meeting-header-grid hc-meeting-details">
            <div class="hc-field">
                <label class="hc-label" for="meeting-career-category">{{ __('field.meeting.career_category') }}</label>
                @if(! $dis)
                <div wire:ignore x-data="meetingProfessionSelect">
                    <select id="meeting-career-category" class="hc-select" x-ref="profession" data-category-picker
                        aria-label="{{ __('field.meeting.career_category') }}"
                        data-no-results="{{ __('hc.no_results') }}">
                        <option value="all">{{ __('field.meeting.all_career_categories') }}</option>
                        @foreach($selectableCareers->whereNotNull('category_id')->unique('category_id')->sortBy('sub') as $category)
                            <option value="{{ $category->category_id }}" @selected($professionCategory === (string) $category->category_id)>{{ $category->sub }}</option>
                        @endforeach
                    </select>
                </div>
                @else
                    <input id="meeting-career-category" class="hc-input" value="{{ $selectedCareers->pluck('sub')->filter()->unique()->implode('، ') ?: '—' }}" readonly>
                @endif
            </div>
            <div class="hc-field" @if($errors->has('careerIds')) data-meeting-error tabindex="-1" aria-describedby="meeting-error-careerIds" @endif>
                <label class="hc-label" for="meeting-career">{{ __('field.meeting.career') }}<span class="req" aria-hidden="true">*</span></label>
                @if(! $dis)
                <div wire:key="meeting-professions-{{ $professionCategory }}-{{ implode('-', $chosenIds) }}">
                    <div wire:ignore x-data="meetingProfessionSelect">
                        <select id="meeting-career" aria-required="true" class="hc-select" x-ref="profession" aria-label="{{ __('field.meeting.add_career') }}"
                            data-placeholder="{{ __('field.meeting.add_career') }}" data-no-results="{{ __('hc.no_results') }}">
                            <option value="">{{ __('field.meeting.add_career') }}</option>
                            @foreach($selectableCareers->whereNotIn('id', $chosenIds) as $c)
                                @continue(! in_array($professionCategory, ['', 'all'], true) && (string) $c->category_id !== $professionCategory)
                                <option value="{{ $c->id }}" data-search="{{ implode(' ', [$c->name_ar, $c->name_en, $c->sub_ar, $c->sub_en]) }}">{{ $c->label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                    @if($selectedCareers->isNotEmpty())
                        <div class="hc-chips" role="group" aria-label="{{ __('field.meeting.career') }}">
                            @foreach($selectedCareers as $c)
                                <button type="button" class="hc-chip" wire:click="toggleCareer({{ $c->id }})" aria-pressed="true" title="{{ __('field.meeting.remove') }}">{{ $c->label }} <x-hc.icon name="x" :size="14"/></button>
                            @endforeach
                        </div>
                    @endif
                @else
                    <input id="meeting-career" class="hc-input" value="{{ $selectedCareers->pluck('label')->implode('، ') ?: '—' }}" readonly>
                @endif
                @include('livewire.partials.meeting-field-error', ['field' => 'careerIds'])
            </div>
            <div class="hc-field" @if($errors->has('date')) data-meeting-error tabindex="-1" aria-describedby="meeting-error-date" @endif><label class="hc-label" for="m-date">{{ __('field.meeting.date') }}<span class="req" aria-hidden="true">*</span></label><input id="m-date" aria-required="true" class="hc-input num ltr" type="date" wire:model.live="state.date" @disabled($dis)>@include('livewire.partials.meeting-field-error', ['field' => 'date'])</div>
            <div class="hc-field grow" @if($errors->has('place')) data-meeting-error tabindex="-1" aria-describedby="meeting-error-place" @endif><label class="hc-label" for="m-place">{{ __('field.meeting.place') }}<span class="req" aria-hidden="true">*</span></label><input id="m-place" aria-required="true" class="hc-input" maxlength="200" wire:model.live.debounce.300ms="state.place" @disabled($dis)>@include('livewire.partials.meeting-field-error', ['field' => 'place'])</div>
            <div class="hc-field" @if($errors->has('invited')) data-meeting-error tabindex="-1" aria-describedby="meeting-error-invited" @endif><label class="hc-label" for="m-inv">{{ __('field.meeting.invited') }}</label><input id="m-inv" class="hc-input num ltr" inputmode="numeric" data-meeting-count placeholder="{{ __('field.meeting.count') }}" wire:model.live.debounce.300ms="state.invited" @disabled($dis)>@include('livewire.partials.meeting-field-error', ['field' => 'invited'])</div>
            <div class="hc-field" @if($errors->has('attendance')) data-meeting-error tabindex="-1" aria-describedby="meeting-error-attendance" @endif><label class="hc-label" for="m-att">{{ __('field.meeting.attendance') }}</label><input id="m-att" class="hc-input num ltr" inputmode="numeric" data-meeting-count placeholder="{{ __('field.meeting.count') }}" wire:model.live.debounce.300ms="state.attendance" @disabled($dis)>@include('livewire.partials.meeting-field-error', ['field' => 'attendance'])</div>
        </div>
        @php($inv = (int) ($state['invited'] ?: 0))@php($att = (int) ($state['attendance'] ?: 0))
        <p class="muted" style="margin-block:8px 0">{{ __('field.meeting.absent') }}: <strong class="num">{{ $inv >= $att ? $inv - $att : '—' }}</strong> · {{ __('field.meeting.totals_hint') }}</p>
        <div class="hc-meeting-header-grid hc-meeting-recorders">
            <div class="hc-field" @if($errors->has('paperRegistrar')) data-meeting-error tabindex="-1" aria-describedby="meeting-error-paperRegistrar" @endif>
                <label class="hc-label" for="meeting-paper-registrar">{{ __('paper_meeting.paper_registrar') }}</label>
                @if($canManage)
                    @php($registrarId = (string) ($state['paperRegistrar'] ?? ''))
                    <div wire:ignore x-data="meetingProfessionSelect">
                        <select id="meeting-paper-registrar" class="hc-select" x-ref="profession" data-paper-registrar-picker data-no-results="{{ __('hc.no_results') }}">
                            <option value="none">—</option>
                            @if($registrarId !== '' && ! $paperRegistrars->has((int) $registrarId) && $paperRegistrar !== null)
                                <option value="{{ $registrarId }}" selected>{{ $paperRegistrar }}</option>
                            @endif
                            @foreach($paperRegistrars as $id => $username)
                                <option value="{{ $id }}" @selected($registrarId === (string) $id)>{{ $username }}</option>
                            @endforeach
                        </select>
                    </div>
                @else
                    <input id="meeting-paper-registrar" class="hc-input" value="{{ $paperRegistrar ?? '—' }}" readonly>
                @endif
                @include('livewire.partials.meeting-field-error', ['field' => 'paperRegistrar'])
            </div>
            <div class="hc-field">
                <label class="hc-label" for="meeting-program-registrar">{{ __('paper_meeting.program_registrar') }}</label>
                <input id="meeting-program-registrar" class="hc-input" value="{{ $programRegistrar ?? '—' }}" readonly>
            </div>
            <div class="hc-field">
                <label class="hc-label" for="meeting-last-editor">{{ __($canManage ? 'field.meeting.current_editor' : 'field.meeting.last_editor') }}</label>
                <input id="meeting-last-editor" class="hc-input" value="{{ $lastEditor ?? '—' }}" readonly>
            </div>
        </div>
    </x-hc.card>

    <div>
        <div class="hc-meeting-tabs" role="group" aria-label="{{ __('field.meeting.title') }}">
            <button type="button" class="hc-btn hc-btn-secondary" aria-controls="meeting-survey" :aria-pressed="panel === 'survey'" x-on:click="panel = 'survey'">{{ __('field.meeting.survey_tab') }}</button>
            <button type="button" class="hc-btn hc-btn-secondary" aria-controls="meeting-minutes" :aria-pressed="panel === 'minutes'" x-on:click="panel = 'minutes'">{{ __('field.meeting.minutes') }}</button>
        </div>
        <div id="meeting-survey" x-show="panel === 'survey'">
    @php($allQuestions = collect($catalog['sections'])->flatMap(fn ($section) => $section->questions))
    {{-- Section shortcuts with the answered count: a meeting is long, most of all on a phone. --}}
    <nav class="hc-meeting-jump" aria-label="{{ __('field.meeting.jump_to') }}">
        <span class="hc-meeting-progress" role="status">
            <span class="hc-meeting-progress-bar" aria-hidden="true"><span style="inline-size: {{ $allQuestions->isEmpty() ? 0 : round(count($answered) * 100 / $allQuestions->count()) }}%"></span></span>
            {{ __('field.meeting.answered_progress', ['done' => count($answered), 'total' => $allQuestions->count()]) }}
        </span>
        <div class="hc-meeting-jump-links">
            @foreach($catalog['sections'] as $section)
                @php($sectionIds = collect($section->questions)->pluck('id')->map(fn ($id) => (int) $id))
                @php($sectionDone = $sectionIds->filter(fn ($id) => isset($answered[$id]))->count())
                <a href="#meeting-section-{{ $loop->iteration }}" title="{{ $section->label }}" @class(['is-complete' => $sectionDone === $sectionIds->count() && $sectionIds->isNotEmpty()])>
                    {{ __('field.meeting.section_short', ['number' => $loop->iteration]) }} <span class="num ltr">{{ $sectionDone }}/{{ $sectionIds->count() }}</span>
                </a>
            @endforeach
            <a href="#meeting-attendees">{{ __('field.meeting.attendees') }} <span class="num ltr">{{ count($state['attendees'] ?? []) }}</span></a>
            <a href="#meeting-eligibility">{{ __('field.meeting.eligibility_short') }}</a>
        </div>
    </nav>
    @foreach($catalog['sections'] as $section)
    <x-hc.card id="meeting-section-{{ $loop->iteration }}" class="hc-meeting-anchor" style="margin-block-end:16px">
        <h2 class="hc-h2 hc-meeting-section-heading">{{ $section->label }}</h2>
        @foreach($section->questions as $q)
            @php($questionError = match ((int) $q->number) { 6 => 'competition', 8 => 'season', 10 => 'brands', 12 => 'equipment', 16 => 'challenge', default => 'question'.$q->id })
            <fieldset class="hc-meeting-question" @if($errors->has($questionError)) data-meeting-error tabindex="-1" aria-describedby="meeting-error-{{ $questionError }}" @endif>
                <legend class="hc-label" style="font-weight:600">{{ $q->number }}. {{ $q->label }}</legend>
                @if($q->answer_type === 'option_number')
                    @foreach($q->options as $o)
                        <div class="hc-toolbar" style="padding:4px 0;gap:8px;align-items:center" wire:key="meeting-count-option-{{ $o->id }}">
                            <input class="hc-input num ltr" style="width:6rem" inputmode="numeric" data-meeting-count placeholder="{{ __('field.meeting.count') }}" aria-label="{{ $en && $o->name_en ? $o->name_en : $o->name_ar }}" wire:model="state.opt.{{ $o->id }}.n"
                                x-on:blur="if ($wire.validateAsFinal !== null) $wire.$commit()" @disabled($dis)>
                            <span>{{ $en && $o->name_en ? $o->name_en : $o->name_ar }}</span>
                            @if($o->has_details || $o->is_other)@include('livewire.partials.meeting-speciality-input', ['path' => 'opt.'.$o->id.'.text', 'placeholder' => __('field.meeting.details'), 'boxStyle' => 'flex:1;min-width:10rem', 'source' => $o->id, 'max' => 255])@endif
                        </div>
                    @endforeach
                @elseif($q->answer_type === 'multi_option')
                    <div @class(['hc-meeting-choices', 'hc-meeting-choices-with-long-labels' => (int) $q->number === 9])>
                    @foreach($q->options as $o)
                        <div @class(['hc-meeting-choice-row', 'hc-meeting-choice-other' => (int) $q->number === 4 && $o->is_other])>
                            <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" wire:model.live="state.opt.{{ $o->id }}.on" @disabled($dis) style="width:20px;height:20px"> {{ $en && $o->name_en ? $o->name_en : $o->name_ar }}</label>
                            @if($o->has_details || $o->is_other)@include('livewire.partials.meeting-speciality-input', ['path' => 'opt.'.$o->id.'.text', 'placeholder' => __('field.meeting.details'), 'boxStyle' => 'width:100%', 'source' => $o->id, 'max' => 255])@endif
                        </div>
                    @endforeach
                    </div>
                @elseif($q->answer_type === 'text')
                    @include('livewire.partials.meeting-section-minutes', ['fieldId' => 'survey-answer-'.$q->id, 'notesLabel' => $q->label, 'notesField' => 'state.tx.'.$q->id, 'showLabel' => false, 'recheck' => true])
                @elseif($q->answer_type === 'competition')
                    <div class="hc-meeting-competition">
                        @foreach($levels as $order => $level)
                            <div class="hc-meeting-competition-row">
                                <span>{{ __('field.meeting.level.'.$order) }}</span>
                                <input class="hc-input num ltr" inputmode="numeric" data-meeting-count placeholder="{{ __('field.meeting.count') }}" aria-label="{{ __('field.meeting.count') }}" wire:model.live.debounce.300ms="state.comp.{{ $order }}.n" @disabled($dis)>
                                <input class="hc-input" placeholder="{{ __('field.meeting.reason') }}" wire:model.blur="state.comp.{{ $order }}.reason" @disabled($dis)>
                            </div>
                        @endforeach
                    </div>
                @elseif($q->answer_type === 'season_table')
                    @foreach($state['seasons'] ?? [] as $i => $row)
                        <div class="hc-toolbar hc-meeting-table-row" style="padding:4px 0;gap:8px;align-items:center;flex-wrap:wrap" wire:key="season-{{ $i }}">
                            <input class="hc-input num ltr" style="width:6rem" inputmode="numeric" data-meeting-count placeholder="{{ __('field.meeting.count') }}" aria-label="{{ __('field.meeting.count') }}" wire:model.live.debounce.300ms="state.seasons.{{ $i }}.n" @disabled($dis)>
                            <input class="hc-input" style="width:9rem" placeholder="{{ __('field.meeting.from') }}" wire:model.blur="state.seasons.{{ $i }}.from" @disabled($dis)>
                            <input class="hc-input" style="width:9rem" placeholder="{{ __('field.meeting.to') }}" wire:model.blur="state.seasons.{{ $i }}.to" @disabled($dis)>
                            <input class="hc-input" style="flex:1;min-width:10rem" placeholder="{{ __('field.meeting.reason') }}" wire:model.blur="state.seasons.{{ $i }}.reason" @disabled($dis)>
                            @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="x" data-confirm-message="{{ __('people.confirm_delete_row') }}" data-confirm-label="{{ __('field.meeting.confirm_delete_row_action') }}" x-on:click="confirmAction($el.dataset.confirmMessage, () => $wire.removeRow('seasons', {{ $i }}), $el.dataset.confirmLabel)" aria-label="{{ __('field.meeting.remove') }}"/>@endif
                        </div>
                    @endforeach
                    @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="plus" wire:click="addRow('seasons')">{{ __('field.meeting.add_row') }}</x-hc.button>@endif
                @elseif($q->answer_type === 'brand_table')
                    @include('livewire.partials.meeting-section-minutes', ['fieldId' => 'survey-brands-'.$q->id, 'notesLabel' => $q->label, 'notesField' => 'state.brands', 'showLabel' => false, 'recheck' => true, 'rows' => 4, 'placeholder' => __('field.meeting.brands_hint')])
                @elseif($q->answer_type === 'equipment_table')
                    @foreach($state['equipment'] ?? [] as $i => $row)
                        <div class="hc-toolbar hc-meeting-table-row" style="padding:4px 0;gap:8px;align-items:center" wire:key="equip-{{ $i }}">
                            @include('livewire.partials.meeting-speciality-input', ['path' => 'equipment.'.$i.'.spec', 'placeholder' => __('field.meeting.spec'), 'width' => '12rem'])
                            <input class="hc-input" style="flex:1;min-width:10rem" placeholder="{{ __('field.meeting.items') }}" wire:model.blur="state.equipment.{{ $i }}.items" @disabled($dis)>
                            @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="x" data-confirm-message="{{ __('people.confirm_delete_row') }}" data-confirm-label="{{ __('field.meeting.confirm_delete_row_action') }}" x-on:click="confirmAction($el.dataset.confirmMessage, () => $wire.removeRow('equipment', {{ $i }}), $el.dataset.confirmLabel)" aria-label="{{ __('field.meeting.remove') }}"/>@endif
                        </div>
                    @endforeach
                    @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="plus" wire:click="addRow('equipment')">{{ __('field.meeting.add_row') }}</x-hc.button>@endif
                @elseif($q->answer_type === 'challenge_table')
                    @foreach($state['challenges'] ?? [] as $i => $row)
                        <div class="hc-toolbar" style="padding:4px 0;gap:8px;align-items:center;flex-wrap:wrap" wire:key="chal-{{ $i }}">
                            <input class="hc-input" style="width:14rem" placeholder="{{ __('field.meeting.challenge') }}" wire:model.blur="state.challenges.{{ $i }}.name" @disabled($dis)>
                            <input class="hc-input num ltr" style="width:6rem" inputmode="numeric" data-meeting-count placeholder="{{ __('field.meeting.count') }}" aria-label="{{ __('field.meeting.count') }}" wire:model.live.debounce.300ms="state.challenges.{{ $i }}.n" @disabled($dis)>
                            <input class="hc-input" style="flex:1;min-width:10rem" placeholder="{{ __('field.meeting.solution') }}" wire:model.blur="state.challenges.{{ $i }}.solution" @disabled($dis)>
                            @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="x" data-confirm-message="{{ __('people.confirm_delete_row') }}" data-confirm-label="{{ __('field.meeting.confirm_delete_row_action') }}" x-on:click="confirmAction($el.dataset.confirmMessage, () => $wire.removeRow('challenges', {{ $i }}), $el.dataset.confirmLabel)" aria-label="{{ __('field.meeting.remove') }}"/>@endif
                        </div>
                    @endforeach
                    @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="plus" wire:click="addRow('challenges')">{{ __('field.meeting.add_row') }}</x-hc.button>@endif
                @elseif($q->answer_type === 'participant_table')
                    @foreach($state['part'][$q->id] ?? [] as $i => $row)
                        <div class="hc-toolbar hc-meeting-person-row" wire:key="part-{{ $q->id }}-{{ $i }}">
                            @include('livewire.partials.meeting-project-input', ['path' => 'part.'.$q->id.'.'.$i])
                            <input class="hc-input hc-meeting-person-name" placeholder="{{ __('field.meeting.name') }}" aria-label="{{ __('field.meeting.name') }}" wire:model.blur="state.part.{{ $q->id }}.{{ $i }}.name" @disabled($dis)>
                            @include('livewire.partials.meeting-speciality-input', ['path' => 'part.'.$q->id.'.'.$i.'.speciality', 'placeholder' => __('field.meeting.speciality'), 'width' => 'auto'])
                            @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="x" data-confirm-message="{{ __('people.confirm_delete_row') }}" data-confirm-label="{{ __('field.meeting.confirm_delete_row_action') }}" x-on:click="confirmAction($el.dataset.confirmMessage, () => $wire.removeRow('part', {{ $i }}, {{ $q->id }}), $el.dataset.confirmLabel)" aria-label="{{ __('field.meeting.remove') }}"/>@endif
                        </div>
                    @endforeach
                    @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="plus" wire:click="addRow('part', {{ $q->id }})">{{ __('field.meeting.add_row') }}</x-hc.button>@endif
                @endif
                @include('livewire.partials.meeting-field-error', ['field' => $questionError])
            </fieldset>
        @endforeach
        <details class="hc-section" wire:key="section-minutes-{{ $section->id }}" wire:ignore.self>
            <summary>
                @php($sectionMinuteLabel = __('field.meeting.section_minutes_ordinals.'.$loop->iteration))
                {{ $sectionMinuteLabel === 'field.meeting.section_minutes_ordinals.'.$loop->iteration ? __('field.meeting.section_minutes', ['number' => $loop->iteration]) : $sectionMinuteLabel }}
                <span class="chev" aria-hidden="true">⌄</span>
            </summary>
            <div class="hc-section-body">
                @include('livewire.partials.meeting-section-minutes', ['fieldId' => 'survey-minutes-'.$section->id, 'notesLabel' => $section->label, 'notesField' => 'state.minutes.'.$section->id, 'showLabel' => false])
            </div>
        </details>
    </x-hc.card>
    @endforeach

    <x-hc.card id="meeting-attendees" class="hc-meeting-anchor" style="margin-block-end:16px">
        <div @if($errors->has('attendees')) data-meeting-error tabindex="-1" aria-describedby="meeting-error-attendees" @endif>
        <h2 class="hc-h2">{{ __('field.meeting.attendees') }}</h2>
        <p class="muted">{{ __('field.meeting.attendees_hint') }} <strong class="num">{{ count($state['attendees'] ?? []) }}</strong></p>
        @foreach($state['attendees'] ?? [] as $i => $row)
            <div class="hc-toolbar hc-meeting-attendee-row hc-meeting-person-row" wire:key="att-{{ $i }}">
                @include('livewire.partials.meeting-project-input', ['path' => 'attendees.'.$i])
                <input class="hc-input hc-meeting-person-name" placeholder="{{ __('field.meeting.name') }}" aria-label="{{ __('field.meeting.name') }}" wire:model.blur="state.attendees.{{ $i }}.name" @disabled($dis)>
                @include('livewire.partials.meeting-speciality-input', ['path' => 'attendees.'.$i.'.speciality', 'placeholder' => __('field.meeting.speciality'), 'width' => 'auto'])
                @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="x" data-confirm-message="{{ __('people.confirm_delete_row') }}" data-confirm-label="{{ __('field.meeting.confirm_delete_row_action') }}" x-on:click="confirmAction($el.dataset.confirmMessage, () => $wire.removeRow('attendees', {{ $i }}), $el.dataset.confirmLabel)" aria-label="{{ __('field.meeting.remove') }}"/>@endif
            </div>
        @endforeach
        @if(! $dis)<x-hc.button type="button" variant="ghost" size="sm" icon="plus" wire:click="addRow('attendees')">{{ __('field.meeting.add_row') }}</x-hc.button>@endif

        @include('livewire.partials.meeting-field-error', ['field' => 'attendees'])
        </div>
    </x-hc.card>

    <x-hc.card id="meeting-eligibility" class="hc-meeting-anchor" style="margin-block-end:16px">
        <h2 class="hc-h2">{{ __('field.meeting.eligibility') }}</h2>
        <p class="muted">{{ __('field.meeting.eligibility_hint') }}</p>
        @if($beneficiaries->isEmpty())
            <p>{{ empty($state['careerIds']) ? __('field.meeting.eligibility_pick') : __('field.meeting.eligibility_none') }}</p>
        @else
            <div class="hc-field" style="max-width:420px;margin-block-end:12px"><label class="hc-label" for="ben-q">{{ __('tables.search') }}</label>
                <input id="ben-q" class="hc-input" type="search" maxlength="100" wire:model.live.debounce.400ms="beneficiarySearch" wire:keydown.enter.prevent placeholder="{{ __('tables.beneficiary_placeholder') }}" autocomplete="off"></div>
            @php($cut = $eligible->count() >= \App\Services\Field\ProfessionMeetingService::BENEFICIARY_LIMIT)
            @if($cut)<p class="hc-hint" style="margin-block-end:8px">{{ __('tables.beneficiaries_limit', ['count' => $eligible->count()]) }}</p>@endif
            @if($eligible->isEmpty())<p class="muted">{{ __('hc.no_results') }}</p>@endif
            {{-- Sorting in the browser only while every match is on the page. --}}
            @php($attendeeProjects = collect($state['attendees'] ?? [])->pluck('project')->map(fn ($project) => strtoupper(trim((string) $project)))->flip())
            <div class="hc-table-wrap hc-stack-on-phone" @if($eligible->isEmpty()) hidden @endif><table class="hc-table" data-smart="{{ $cut ? 'off' : 'sort' }}">
                <thead><tr><th>{{ __('field.meeting.project') }}</th><th>{{ __('field.meeting.name') }}</th><th>{{ __('staff.tasks.state') }}</th><th></th></tr></thead>
                <tbody>@foreach($eligible as $b)
                    @php($added = $attendeeProjects->has(strtoupper($b->project)))
                    <tr wire:key="ben-{{ $b->project }}" @class(['hc-meeting-beneficiary-added' => $added])><td class="ltr" style="font-variant-numeric:tabular-nums" data-label="{{ __('field.meeting.project') }}">{{ $b->project }}</td><td data-label="{{ __('field.meeting.name') }}">{{ $b->name ?: '—' }}</td><td data-label="{{ __('staff.tasks.state') }}">{{ $b->state }}</td>
                        <td class="hc-stack-action">
                            @if($added)
                                <x-hc.badge icon="check">{{ __('field.meeting.attendee_added') }}</x-hc.badge>
                            @elseif(! $dis)
                                <x-hc.button type="button" variant="ghost" size="sm" icon="plus"
                                    :data-project="$b->project" :data-name="$b->name" :data-speciality="$b->speciality"
                                    x-on:click="$wire.addAttendee($el.dataset.project, $el.dataset.name, $el.dataset.speciality)">
                                    {{ __('field.meeting.add_attendee') }}
                                </x-hc.button>
                            @endif
                        </td></tr>
                @endforeach</tbody>
            </table></div>
        @endif
    </x-hc.card>

    </div>
    <div id="meeting-minutes" x-show="panel === 'minutes'" x-cloak>
        <x-hc.card style="margin-block-end:16px">
            <div class="hc-meeting-minutes-review">
            @foreach($catalog['sections'] as $section)
                @include('livewire.partials.meeting-section-minutes', ['fieldId' => 'review-minutes-'.$section->id, 'notesLabel' => $section->label, 'notesField' => 'state.minutes.'.$section->id])
            @endforeach
                @include('livewire.partials.meeting-section-minutes', ['fieldId' => 'm-notes', 'notesLabel' => __('field.meeting.notes'), 'notesField' => 'state.notes'])
                @if($meetingId)
                    <livewire:attachments-panel owner="meeting" :owner-id="$meetingId" :key="'meeting-attachments-'.$meetingId" />
                @elseif($canManage)
                    <section>
                        <h3 class="hc-h2">{{ __('field.meeting.minutes_attachments') }}</h3>
                        <p class="hc-hint">{{ __('field.meeting.minutes_attachments_save_first') }}</p>
                    </section>
                @endif
            </div>
        </x-hc.card>
    </div>
    </div>

    <div class="hc-action-bar hc-meeting-action-bar" x-ref="savePanel">
        @if($canManage)
            @if(! $locked)
                <x-hc.button type="button" variant="secondary" icon="check" :data-no-changes="__('field.meeting.no_changes_to_save')"
                    x-on:click="saveIfChanged(false, $el.dataset.noChanges)" wire:loading.attr="disabled" wire:target="saveDraft,saveFinal">{{ __('field.meeting.save_draft') }}</x-hc.button>
            @endif
            @if($locked)
                <x-hc.button type="button" icon="check" :data-no-changes="__('field.meeting.no_changes_to_save')"
                    x-on:click="saveIfChanged(true, $el.dataset.noChanges)" wire:loading.attr="disabled" wire:target="saveFinal">{{ __('field.meeting.save_changes') }}</x-hc.button>
            @else
                <x-hc.button type="button" icon="check" data-confirm-message="{{ __('field.meeting.final_confirm') }}" x-on:click="confirmAction($el.dataset.confirmMessage, () => $wire.saveFinal())" wire:loading.attr="disabled">{{ __('field.meeting.save_final') }}</x-hc.button>
            @endif
        @endif
        @if($canDelete)
            <div class="hc-meeting-delete-action" x-data="{ deleting: false }">
                <x-hc.button type="button" variant="ghost" icon="x"
                    x-on:click="$refs.deleteMeeting.showModal()">{{ __('field.meeting.delete') }}</x-hc.button>
                <x-hc.delete-dialog id="meeting-delete" :title="__('field.meeting.delete')"
                    :message="__('field.meeting.delete_confirm')" x-ref="deleteMeeting" wire:ignore.self
                    x-on:cancel="if (deleting) $event.preventDefault()">
                    <x-hc.button type="button" variant="secondary" autofocus x-bind:disabled="deleting"
                        x-on:click="$refs.deleteMeeting.close()">{{ __('people.cancel') }}</x-hc.button>
                    <x-hc.button type="button" variant="primary" x-bind:disabled="deleting" x-on:click="
                        if (deleting) return;
                        deleting = true;
                        try {
                            await $wire.delete();
                            $refs.deleteMeeting.close();
                        } finally {
                            deleting = false;
                        }
                    ">{{ __('field.meeting.delete') }}</x-hc.button>
                </x-hc.delete-dialog>
            </div>
        @endif
    <div class="hc-meeting-scroll-controls"
        x-data="{
            up: false,
            updateDirection() {
                const page = document.scrollingElement;
                this.up = page.scrollTop > 0 && page.scrollTop * 2 >= page.scrollHeight - page.clientHeight;
            },
            jump() {
                this.updateDirection();
                window.scrollTo({
                    top: this.up ? 0 : document.scrollingElement.scrollHeight,
                    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth',
                });
            }
        }"
        x-init="updateDirection()" x-on:scroll.window.passive="updateDirection()" x-on:resize.window="updateDirection()">
        <button type="button" class="hc-icon-btn" x-bind:class="{ 'hc-meeting-scroll-up': up }"
            x-bind:title="up ? @js(__('field.meeting.scroll_top')) : @js(__('field.meeting.scroll_bottom'))"
            x-bind:aria-label="up ? @js(__('field.meeting.scroll_top')) : @js(__('field.meeting.scroll_bottom'))"
            x-on:click="jump()">
            <x-hc.icon name="chevron"/>
        </button>
    </div>
    </div>
</div>
