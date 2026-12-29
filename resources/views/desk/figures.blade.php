{{-- The figures: the number opens its list, and so does the smaller number beneath it. --}}
@if($today['figures'] !== [])
    <section @class(['hc-td-figs', 'hc-card' => $card ?? true, 'is-wide' => $wide, 'is-two' => count($today['figures']) < 3]) aria-label="{{ __('desk.figures') }}">
        @foreach($today['figures'] as $figure)
            <div data-figure="{{ $figure['key'] }}">
                <a href="{{ $figure['href'] }}"><b class="num">{{ $figure['value'] }}</b> <span>{{ $figure['label'] }}</span></a>
                @if($figure['note'])<a class="hc-td-note" href="{{ $figure['note']['href'] }}" data-note>{{ $figure['note']['text'] }}</a>@endif
                @if($figure['uncounted'])<small data-uncounted>{{ $figure['uncounted'] }}</small>@endif
            </div>
        @endforeach
    </section>
@endif
