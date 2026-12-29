{{-- The funded projects of the last years, in greys; each bar opens the list of its year. Under it the figures of whoever is not a manager. --}}
@if($today['chart'] !== null)
    <section class="hc-card" aria-labelledby="td-chart">
        <div class="hc-td-pad">
            <div class="hc-td-head"><h2 id="td-chart">{{ __('desk.chart.title') }}</h2></div>
            <ul class="hc-td-bars">
                @foreach($today['chart'] as $bar)
                    <li><a href="{{ $bar['href'] }}" aria-label="{{ __('desk.chart.bar', ['year' => $bar['year'], 'n' => number_format($bar['count'])]) }}" data-year="{{ $bar['year'] }}" data-count="{{ $bar['count'] }}">
                        <span class="hc-td-bar"><b class="num">{{ number_format($bar['count']) }}</b><i style="--share: {{ $bar['share'] / 100 }}"></i></span><span class="num">{{ $bar['year'] }}</span></a></li>
                @endforeach
            </ul>
            <p class="hc-td-so-far">{{ __('desk.chart.so_far', ['year' => now()->year]) }}</p>
        </div>
        @if($figures)@include('desk.figures', ['wide' => false, 'card' => false])@endif
    </section>
@elseif($figures)
    @include('desk.figures', ['wide' => false])
@endif
