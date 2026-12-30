{{-- The fields of one group of the person form. Expects $fields, $options, $live, $nationalWarning. --}}
<div class="fm-grid">
@foreach($fields as $field => $spec)
    <x-form.field :label="__('people.fields.'.$field)" :for="'p-'.$field" :spec="$spec" :required="$spec['required'] ?? false" :error="$errors->first('person.'.$field)"
        :hint="$field === 'national_number' && $nationalWarning ? __('people.national_11') : null">
        @include('people._input', ['model' => 'person.'.$field, 'id' => 'p-'.$field, 'options' => $options[$field] ?? collect(), 'live' => in_array($field, $live, true)])
    </x-form.field>
@endforeach
</div>
