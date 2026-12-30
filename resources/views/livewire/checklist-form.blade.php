{{--
    The checklist and assessment of an application (M4.7) in the look of X17.5: its eight sections as a list with one open at a time and one
    save bar. Fields, order and rules are those of ChecklistService. Without assessments.manage every value is text.
--}}
<div x-data="formPage()" class="fm-form">
    @php
        $fields = \App\Services\Assessments\ChecklistService::fields();
        $h = $form['header'];
        $opts = fn (string $field) => match ($fields[$field]['kind']) {
            'member' => ($fields[$field]['members'] ?? null) === null ? $allMembers : $memberOptions[$fields[$field]['members']],
            'account' => $senders,
            default => collect(),
        };
        // One field, rendered with the shared inputs (members and accounts are long, searchable lists).
        $input = function (string $field) use ($fields, $opts) {
            $spec = $fields[$field];
            return ['model' => 'form.header.'.$field, 'id' => 'cl-'.$field, 'field' => $field, 'options' => $opts($field),
                'spec' => in_array($spec['kind'], ['member', 'account'], true) ? ['kind' => 'lookup'] : $spec];
        };
        // The yes/no blocks: a question with the fields it opens right under it.
        $blocks = [
            'visits' => ['has_home_visit', 'has_project_visit'],
            'experience' => ['needs_professional_test', 'has_professional_test', 'has_professional_training', 'has_management_training', 'has_social_media_training'],
            'decision' => ['rejection_message'],
        ];
        $opened = fn (string $switch) => array_keys(array_filter($fields, fn ($s) => ($s['when'] ?? null) === $switch));
        $said = fn (string $field) => trim(view('components.form.value', ['value' => $h[$field] ?? '', 'spec' => $fields[$field], 'options' => $opts($field), 'field' => $field])->render());
        $sections = ['people' => __('checklists.lists.key_people'), 'visits' => __('checklists.sections.visits'), 'experience' => __('checklists.sections.experience'), 'team' => __('checklists.lists.team'),
            'committee' => __('checklists.lists.committee'), 'need' => __('checklists.sections.need'), 'strength' => __('strength.title'), 'decision' => __('checklists.sections.decision')];
        $lists = ['people' => ['k', null], 'team' => ['t', 'team_date'], 'committee' => ['c', 'committee_date']];
        $plain = ['visits' => ['visits_report'], 'team' => ['team_date'], 'committee' => ['committee_date'], 'decision' => ['notes']];
        // The list of the sections: what each holds, what a "yes" still needs and its errors.
        $steps = [];
        foreach ($sections as $key => $title) {
            $asked = $blocks[$key] ?? [];
            $names = [...$asked, ...($plain[$key] ?? [])];
            $missing = [];
            foreach ($asked as $switch) {
                foreach (($h[$switch] ?? '') === '1' ? $opened($switch) : [] as $field) {
                    $names[] = $field;
                    if (($fields[$field]['needed'] ?? false) && trim((string) ($h[$field] ?? '')) === '') {
                        $missing[] = __('checklists.fields.'.$field);
                    }
                }
            }
            $rows = isset($lists[$key]) ? ($form['members'][$lists[$key][0]] ?? []) : [];
            $errorsIn = collect($errors->keys())->filter(fn ($e) => in_array(substr($e, strlen('form.header.')), $names, true) || (isset($lists[$key]) && str_starts_with($e, 'form.members.'.$lists[$key][0].'.')))->count();
            $steps[] = ['key' => $key, 'anchor' => 'step-'.$key, 'title' => $title.(isset($lists[$key]) && $rows !== [] ? ' ('.count($rows).')' : ''), 'filled' => count(array_filter($names, fn ($f) => trim((string) ($h[$f] ?? '')) !== '')) + count($rows),
                'total' => count($names), 'missing' => $missing, 'errors' => $errorsIn, 'read' => in_array($key, ['need', 'strength'], true)];
        }
    @endphp

    @if($teamAdded !== [])<x-hc.alert type="info" data-team-added>{{ __('checklists.team_added', ['names' => implode('، ', $teamAdded)]) }}</x-hc.alert>@endif

    @if($applicants->count() > 1)
        <nav class="fm-people" aria-label="{{ __('checklists.applicants') }}">
            <span class="hc-label">{{ __('checklists.applicants') }}</span>
            @foreach($applicants as $applicant)
                <a @if($applicant->id === $personId) aria-current="true" @endif
                    href="{{ route('checklists.show', ['locale' => app()->getLocale(), 'project' => $projectId, 'person' => $applicant->id]) }}">
                    {{ $applicant->name }}@if($applicant->role) · {{ $applicant->role }}@endif · {{ __($applicant->has_checklist ? 'checklists.has_checklist' : 'checklists.no_checklist') }}
                </a>
            @endforeach
        </nav>
    @endif
    @unless($editable)<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('checklists.read_only') }}</p>@endunless
    @if(! $form['person_id'])<x-hc.alert type="warning">{{ __('checklists.errors.no_beneficiary') }}</x-hc.alert>@endif

    <div class="fm-body">
    <x-form.steps :steps="$steps" :label="__('forms.page.sections')"/>
    <form wire:submit="save" class="fm-main">
        @if($errors->any())<x-form.errors :count="count($errors->all())"/>@endif
        @foreach($sections as $key => $title)
        <x-form.section :id="'step-'.$key" wire:key="step-{{ $key }}" :title="$title" :first="$loop->first">
            {{-- Key persons, then the visits; team and committee opinions, each with its meeting date --}}
            @isset($lists[$key])
                @include('checklists._members', array_filter(['location' => $lists[$key][0], 'dateField' => $lists[$key][1]]))
            @endisset
            {{-- Notes and the rejection message --}}
            @if($key === 'decision')
                <div class="fm-grid"><x-form.field :label="__('checklists.fields.notes')" for="cl-notes" size="w" :error="$errors->first('form.header.notes')" :read="! $editable" :value="$h['notes']">@include('people._input', $input('notes'))</x-form.field></div>
            @endif
            @isset($blocks[$key])
            <div>
            @foreach($blocks[$key] as $switch)
                <x-form.question wire:key="cq-{{ $switch }}" :label="__('checklists.fields.'.$switch)" :model="'form.header.'.$switch" :error="$errors->first('form.header.'.$switch)" :read="! $editable" :value="$h[$switch] ?? ''">
                    @if(($h[$switch] ?? '') === '1')
                    <div class="fm-grid">
                        @foreach($opened($switch) as $field)
                            <x-form.field :label="__('checklists.fields.'.$field)" :for="'cl-'.$field" :spec="$fields[$field]" :required="$fields[$field]['needed'] ?? false" :error="$errors->first('form.header.'.$field)" :read="! $editable" :value="$editable ? '' : $said($field)">
                                @include('people._input', $input($field))
                            </x-form.field>
                        @endforeach
                    </div>
                    @endif
                </x-form.question>
            @endforeach
            </div>
            @endisset
            @if($key === 'visits')
                <div class="fm-grid"><x-form.field :label="__('checklists.fields.visits_report')" for="cl-visits_report" size="w" :error="$errors->first('form.header.visits_report')" :read="! $editable" :value="$h['visits_report']">
                    @include('people._input', $input('visits_report'))
                </x-form.field></div>
            @endif
            {{-- The need assessment: computed from the application data, read only (desktop view need_evaluation) --}}
            @if($key === 'need')
                <p class="hc-hint">{{ __('checklists.need.hint') }}</p>
                @if($need === null)
                    <p class="muted">{{ __('checklists.errors.no_beneficiary') }}</p>
                @else
                {{-- A fixed score sheet, read in its own order. --}}
                <div class="hc-table-wrap"><table class="hc-table stack fm-sheet" data-smart="off" aria-label="{{ __('checklists.sections.need') }}">
                    <thead><tr><th>{{ __('checklists.criterion') }}</th><th>{{ __('checklists.need.indicator') }}</th><th class="num">{{ __('checklists.need.mark') }}</th></tr></thead>
                    <tbody>
                    @foreach($need['rows'] as $row)
                        <tr wire:key="need-{{ $row['key'] }}">
                            <th scope="row" data-label="{{ __('checklists.criterion') }}">{{ __('checklists.need.criteria.'.$row['key']) }}</th>
                            <td data-label="{{ __('checklists.need.indicator') }}" style="white-space:pre-line">{{ $row['indicator'] !== '' ? $row['indicator'] : '—' }}</td>
                            <td data-label="{{ __('checklists.need.mark') }}" class="num">{{ $row['mark'] ?? '—' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot><tr><th scope="row" colspan="2">{{ __('checklists.need.total') }}</th><td class="num" data-label="{{ __('checklists.need.total') }}"><strong>{{ $need['total'] }}</strong></td></tr></tfoot>
                </table></div>
                @endif
            @endif
            {{-- The project strength score with its axes, read only (Fadi's notes) --}}
            @if($key === 'strength')
                @if($strength === null)
                    <p class="muted">{{ __('strength.tile.none') }}</p>
                @else
                    <div class="fm-sheet">@include('checklists._strength', ['strength' => $strength, 'screen' => true])</div>
                @endif
                <p><a class="hc-pf-link" href="{{ route('strength.show', ['locale' => app()->getLocale(), 'project' => $projectId]) }}">{{ __('forms.page.open', ['page' => __('strength.title')]) }}</a></p>
            @endif
        </x-form.section>
        @endforeach
        <x-form.pager/>

    {{-- A reader has nothing to save: the way back stands over the page. --}}
    @if($editable)
    <x-form.bar>
        <x-slot:state>@if($message !== '')<x-hc.icon name="check" :size="16"/>{{ $message }}@elseif($form['exists']){{ __('forms.page.saved') }}@endif</x-slot:state>
        <x-slot:more>
            <a class="hc-btn hc-btn-ghost" href="{{ $backUrl }}">{{ __('hc.back') }}</a>
            @if($form['exists'])
                <x-hc.button variant="ghost" class="fm-danger" wire:click="remove" wire:confirm="{{ __('checklists.confirm_delete') }}">{{ __('checklists.delete') }}</x-hc.button>
                <a class="hc-btn hc-btn-secondary" href="{{ route('checklists.print', ['locale' => app()->getLocale(), 'project' => $projectId, 'person' => $personId]) }}" target="_blank"><x-hc.icon name="printer" :size="18"/>{{ __('checklists.print') }}</a>
            @endif
        </x-slot:more>
        <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="save" :disabled="! $form['person_id']"><span wire:loading.remove wire:target="save">{{ __('checklists.save') }}</span><span wire:loading wire:target="save">{{ __('people.saving') }}</span></x-hc.button>
    </x-form.bar>
    @endif
    </form>
    </div>
</div>
