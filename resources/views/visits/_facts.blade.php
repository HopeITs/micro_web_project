{{-- X17.5 what a visit page says about the project besides the facts of x-form.head. $facts: [label, value, left to right?]. --}}
@foreach($facts as [$label, $value, $ltr])
    <li><span class="fm-of">{{ $label }}:</span> <bdi @class(['ltr' => $ltr, 'num' => $ltr])>{{ $value === null || $value === '' ? '—' : $value }}</bdi></li>
@endforeach
