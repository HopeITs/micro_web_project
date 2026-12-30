{{-- A member list of the checklist: key persons (k: name, role, notes) or team/committee (t/c: opinion and reason). Without $editable the values are text. --}}
@php($rows = $form['members'][$location] ?? [])
@php($key = $location === 'k')
@php($heads = ['member' => $key ? __('checklists.position') : __('checklists.member'), 'notes' => $key ? __('checklists.opinion_k') : __('checklists.reason')])
@isset($dateField)
    <div class="fm-grid">
        <x-form.field :label="__('checklists.fields.'.$dateField)" :for="'cl-'.$dateField" size="s" :error="$errors->first('form.header.'.$dateField)" :read="! $editable" :value="$form['header'][$dateField]">
            <input class="hc-input ltr" type="date" id="cl-{{ $dateField }}" wire:model="form.header.{{ $dateField }}" min="1900-01-01">
        </x-form.field>
    </div>
@endisset
@if($rows !== [])
<div class="hc-table-wrap"><table class="hc-table stack fm-table" data-smart="off">
    <thead><tr>
        <th>{{ $heads['member'] }}</th>
        @if($key)<th>{{ __('checklists.name_notes') }}</th><th>{{ __('checklists.role_notes') }}</th>@else<th>{{ __('checklists.opinion') }}</th>@endif
        <th>{{ $heads['notes'] }}</th>@if($editable)<th></th>@endif
    </tr></thead>
    <tbody>
    @foreach($rows as $i => $row)
        <tr wire:key="m-{{ $location }}-{{ $row['id'] ?? 'n' }}-{{ $i }}">
        @if(! $editable)
            <td data-label="{{ $heads['member'] }}">{{ $memberOptions[$location]->first(fn ($o) => (string) $o->id === (string) $row['checklist_member_id'])?->label ?? '—' }}</td>
            @if($key)<td data-label="{{ __('checklists.name_notes') }}">{{ $row['name_notes'] ?: '—' }}</td><td data-label="{{ __('checklists.role_notes') }}">{{ $row['role_notes'] ?: '—' }}</td>
            @else<td data-label="{{ __('checklists.opinion') }}">{{ collect($opinions)->first(fn ($o) => (string) $o->id === (string) $row['checklist_opinion_id'])?->label ?? '—' }}</td>@endif
            <td data-label="{{ $heads['notes'] }}">{{ $row['notes'] ?: '—' }}</td>
        @else
            <td data-label="{{ $heads['member'] }}" class="fm-wide">
                @include('people._input', ['model' => "form.members.$location.$i.checklist_member_id", 'id' => "m-$location-$i", 'field' => 'member', 'spec' => ['kind' => 'lookup'], 'options' => $memberOptions[$location]])
                @error("form.members.$location.$i.checklist_member_id")<p class="hc-error">{{ $message }}</p>@enderror
            </td>
            @if($key)
                <td data-label="{{ __('checklists.name_notes') }}"><input class="hc-input" wire:model="form.members.{{ $location }}.{{ $i }}.name_notes" maxlength="255" aria-label="{{ __('checklists.name_notes') }}"></td>
                <td data-label="{{ __('checklists.role_notes') }}"><input class="hc-input" wire:model="form.members.{{ $location }}.{{ $i }}.role_notes" maxlength="255" aria-label="{{ __('checklists.role_notes') }}"></td>
            @else
                <td data-label="{{ __('checklists.opinion') }}">
                    <div class="hc-choice fm-tight" role="radiogroup" aria-label="{{ __('checklists.opinion') }}">
                        @foreach($opinions as $o)<label><input type="radio" value="{{ $o->id }}" wire:model="form.members.{{ $location }}.{{ $i }}.checklist_opinion_id">{{ $o->label }}</label>@endforeach
                    </div>
                </td>
            @endif
            <td data-label="{{ $heads['notes'] }}" class="fm-wide"><input class="hc-input" wire:model="form.members.{{ $location }}.{{ $i }}.notes" aria-label="{{ $heads['notes'] }}"></td>
            <td class="fm-x"><button type="button" class="hc-icon-btn" data-changes wire:click="removeMember('{{ $location }}', {{ $i }})" wire:confirm="{{ __('people.confirm_delete_row') }}" aria-label="{{ __('applications.remove_row') }}"><x-hc.icon name="x" :size="16"/></button></td>
        @endif
        </tr>
    @endforeach
    </tbody>
</table></div>
@elseif(! $editable)
    <p class="muted">—</p>
@endif
@if(count($memberOptions[$location]) === 0)
    {{-- Desktop: key persons are picked from the city list (AddNewChecklistMember); an empty list leaves nothing to pick. --}}
    <p class="hc-hint">{{ $key ? __('checklists.no_key_people') : __('checklists.no_members') }}</p>
@endif
@if($editable)
<div class="fm-inline"><x-hc.button size="sm" variant="secondary" icon="plus" wire:click="addMember('{{ $location }}')" data-changes>{{ __('checklists.add_member') }}</x-hc.button>
    @if($manageMembers)<a class="hc-pf-link" href="{{ route('lookups.show', ['locale' => app()->getLocale(), 'list' => 'checklist_members']) }}" target="_blank">{{ __('checklists.manage_list') }}</a>@endif
</div>
@endif
