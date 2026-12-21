{{-- One person found by the national number check, from MicroLookup or ReliefLookup (shared between the two projects). --}}
@props(['match'])
<div {{ $attributes->merge(['style' => 'padding:14px 20px;border-block-end:1px solid var(--line, #e5e5e8)']) }}>
    <div>
        @if($match['href'] ?? null)<a class="row-link" href="{{ $match['href'] }}"><strong>{{ $match['name'] }}</strong></a>@else<strong>{{ $match['name'] }}</strong>@endif
        @if($match['note'] ?? null)<x-hc.badge title="{{ $match['note_hint'] ?? '' }}">{{ $match['note'] }}</x-hc.badge>@endif
    </div>
    <div class="muted" style="font-size:.85em"><span class="num ltr">{{ $match['national_number'] }}</span>@if($match['place'] ?? null) · {{ $match['place'] }}@endif</div>
    @foreach($match['memberships'] as $membership)
        <div style="margin-block-start:10px">
            <x-hc.badge :tone="$membership['tone']">{{ $membership['badge'] }}</x-hc.badge>
            @if($membership['role'] !== '')<span>{{ $membership['role'] }}</span>@endif
            @foreach($membership['lines'] as $line)
                <div class="muted" style="font-size:.9em;margin-block-start:4px">
                    @if($line['href'] ?? null)<a class="row-link ltr" href="{{ $line['href'] }}">{{ $line['text'] }}</a>@else<span>{{ $line['text'] }}</span>@endif
                    @if($line['badge'] ?? null)<x-hc.badge>{{ $line['badge'] }}</x-hc.badge>@endif
                </div>
            @endforeach
        </div>
    @endforeach
</div>
