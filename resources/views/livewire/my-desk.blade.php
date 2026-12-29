{{-- The pins of "Today": followed projects and saved views and reports, in their saved order. The saved ones load after the first paint. --}}
<div class="hc-td-pins" data-pins @if($waiting) wire:init="loadCards" @endif>
    @foreach($pins as $pin)
        <div wire:key="pin-{{ $pin['key'] }}" data-key="{{ $pin['key'] }}">
            @if($pin['project'] !== null)
                @include('desk.project', ['project' => $pin['project']])
            @elseif($pin['card'] !== null)
                @include('desk.card', ['card' => $pin['card']])
            @else
                <x-hc.card :title="$pin['name']"><p class="muted" role="status">{{ __('desk.loading') }}</p></x-hc.card>
            @endif
        </div>
    @endforeach
    @if($more > 0)
        <p class="muted">{{ __('desk.views_more', ['count' => $more]) }}
            <a href="{{ route('projects.index', ['locale' => app()->getLocale()]) }}">{{ __('desk.views_all') }}</a> · <a href="{{ route('reports.documents', ['locale' => app()->getLocale()]) }}">{{ __('desk.reports_all') }}</a></p>
    @endif
</div>
