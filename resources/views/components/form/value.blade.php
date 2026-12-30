{{-- X17.5 the words of a stored form value, for a person who only reads. :spec the kind, :options the list of a lookup, :field its name (choices). --}}
@props(['value', 'spec' => [], 'options' => [], 'field' => ''])
@php($value = trim((string) $value))
{{ $value === '' ? '' : match ($spec['kind'] ?? 'text') {
    'bool' => __($value === '1' ? 'people.yes' : 'people.no'),
    'sex' => __('people.'.$value),
    'choice' => __('people.choices.'.$field.'.'.$value),
    'lookup', 'member', 'account' => (string) (collect($options)->first(fn ($o) => (string) $o->id === $value)?->label ?? ''),
    default => $value,
} }}
