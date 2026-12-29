{{-- The account's own open activities of today; the late ones are a kind of "asked of you". --}}
@if($today['agenda'] !== null)
    <section class="hc-card hc-td-pad" aria-labelledby="td-agenda" data-agenda="{{ count($today['agenda']['rows']) }}">
        <div class="hc-td-head"><h2 id="td-agenda">{{ __('desk.agenda.title') }}</h2><a class="hc-td-link" href="{{ $today['agenda']['href'] }}">{{ __('desk.agenda.open') }}</a></div>
        @if($today['agenda']['rows'] === [])
            <p class="muted" style="margin:0">{{ __('desk.agenda.none') }}</p>
        @else
            <ul class="hc-td-day">
                @foreach($today['agenda']['rows'] as $row)
                    <li data-activity="{{ $row['id'] }}"><b class="num">{{ $row['time'] ?? '—' }}</b><span>{{ $row['kind'] }}@if($row['who'])<small><bdi>{{ $row['who'] }}</bdi></small>@endif</span><small>{{ $row['city'] }}</small></li>
                @endforeach
            </ul>
        @endif
    </section>
@endif
