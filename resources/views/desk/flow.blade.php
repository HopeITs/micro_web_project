{{-- Where the files stand now: the three phases, and the steps of each where most of them wait. --}}
@if($today['flow'] !== null)
    <section class="hc-card hc-td-pad" aria-labelledby="td-flow">
        <div class="hc-td-head"><h2 id="td-flow">{{ __('desk.flow') }}</h2><a class="hc-td-link" href="{{ route('follow.index', ['locale' => app()->getLocale(), 'tab' => 'team']) }}">{{ __('desk.flow_all') }}</a></div>
        <div class="hc-td-phases">
            @foreach($today['flow'] as $key => $phase)
                <div data-phase="{{ $key }}">
                    <a class="hc-td-link" href="{{ $phase['href'] }}"><b>{{ $loop->iteration }}. {{ __('follow.phase.'.$key) }}: <span class="num">{{ number_format($phase['count']) }}</span></b></a>
                    @foreach($phase['steps'] as $step)
                        <a class="hc-td-step" href="{{ $step['href'] }}" data-step><span>{{ $step['name'] }}</span><b class="num">{{ number_format($step['count']) }}</b></a>
                    @endforeach
                </div>
            @endforeach
        </div>
    </section>
@endif
