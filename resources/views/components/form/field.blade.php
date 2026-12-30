{{--
    X17.5 one field inside .fm-grid: the label above, a width that fits what is written in it, the error under it (x-hc.field).
    :size s (date, number, yes/no) · m (name, choice) · l (sentence) · w (the whole line); left out, it follows the kind of the field (:spec, as
    in PersonFields / ApplicationFields / ChecklistService). With :read the value is plain text (:value, see x-form.value) and the slot is not drawn.
--}}
@props(['label', 'for' => null, 'hint' => null, 'error' => null, 'required' => false, 'spec' => [], 'size' => null, 'read' => false, 'value' => ''])
@php($size ??= match ($spec['kind'] ?? 'text') {
    'date', 'int', 'decimal', 'bool', 'sex', 'choice' => 's',
    'textarea' => 'l',
    'lookup', 'member', 'account' => 'm',
    default => ($spec['max'] ?? 255) <= 100 ? 's' : 'm',
})
@if($read)
<div {{ $attributes->class(['hc-field fm-read', 'fm-'.$size]) }}><span class="hc-label">{{ $label }}</span><span class="fm-value" dir="auto">{{ $value !== '' && $value !== null ? $value : '—' }}</span></div>
@else
<x-hc.field :label="$label" :for="$for" :hint="$hint" :error="$error" :required="$required" {{ $attributes->class('fm-'.$size) }}>{{ $slot }}</x-hc.field>
@endif
