<li @class(['current' => $current && $current->id === $h->id])>
    <strong>{{ $name($h->state_ar, $h->state_en) }}</strong>
    <br><span class="muted num">{{ $h->changed_on ? \Illuminate\Support\Str::limit((string) $h->changed_on, 10, '') : __('hc.not_set') }}</span>
    @if($h->reason_ar)<br><span>{{ __('lifecycle.reason') }}: {{ $name($h->reason_ar, $h->reason_en) }}</span>@endif
    @if($h->note)<br><span class="muted">{{ $h->note }}</span>@endif
</li>
