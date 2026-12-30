{{-- The fields of one group of the beneficiary (PersonFields) on the application form. Expects $fields. --}}
<div class="fm-grid">
@foreach($fields as $field => $spec)
    <x-form.field :label="__('people.fields.'.$field)" :for="'ap-'.$field" :spec="$spec" :size="$sizes[$field] ?? null" :required="$spec['required'] ?? false" :error="$errors->first('form.person.'.$field)" :hint="$field === 'birth_date' ? __('forms.year_hint') : null">
        @if($field === 'birth_date')
            {{-- The desktop takes the year only (P_DOB_textBox, MaxLength 4). --}}
            <input class="hc-input ltr" id="ap-birth_date" type="text" data-digits="date" inputmode="numeric" dir="ltr" maxlength="10" placeholder="YYYY" wire:model="form.person.birth_date" autocomplete="off">
        @else
            @include('people._input', ['model' => 'form.person.'.$field, 'id' => 'ap-'.$field, 'options' => $personOptions[$field] ?? collect(), 'live' => in_array($field, ['first_name', 'last_name', 'father_name', 'national_number'], true)])
        @endif
        {{-- X7 T2: a registered person is named while typing, under the field that matched. --}}
        @foreach(in_array($field, ['national_number', 'father_name'], true) ? $duplicates : [] as $d)
            @if($d->reason === ($field === 'national_number' ? 'national' : 'name'))
            <p class="hc-dup-note" data-duplicate="{{ $d->id }}"><x-hc.icon name="warning" :size="14"/> {{ __('applications.guide.registered', ['name' => $d->name]) }}@if($d->projects) <span class="ltr num">{{ implode('، ', $d->projects) }}</span>@endif ·
                <a class="row-link" href="{{ route('people.show', ['locale' => $locale, 'person' => $d->id]) }}" target="_blank">{{ __('applications.guide.open_file') }}</a></p>
            @endif
        @endforeach
    </x-form.field>
@endforeach
</div>
