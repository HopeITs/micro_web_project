{{-- What waits on the account: the longest waiting items of one kind, the other kinds as numbers, the empty ones in one line. --}}
<x-hc.card class="hc-home-waiting" :title="__('desk.waiting')" :flush="true">
    @if($featured = $board['featured'])
        <div class="hc-wait-head">
            <h3>{{ __('desk.tile.'.$featured['key']) }} <span class="hc-count-dot">{{ number_format($featured['count']) }}</span></h3>
            <a href="{{ $featured['href'] }}" data-desk-tile="{{ $featured['key'] }}">{{ __('desk.show_all') }}</a>
        </div>
        <ul class="hc-wait-items">
            @foreach($featured['items'] as $item)
                <li wire:key="item-{{ $featured['key'] }}-{{ $item['id'] }}">
                    <div>
                        <p>{{ $item['title'] !== '' ? $item['title'] : __('hc.not_set') }}</p>
                        <p class="muted"><x-hc.project-number :code="$item['code']" :number="$item['number']"/> · {{ $note($item, $featured['key']) }}</p>
                    </div>
                    <x-hc.button :href="$item['href']" size="sm" variant="secondary" data-desk-item="{{ $item['id'] }}">{{ __('desk.open') }}</x-hc.button>
                </li>
            @endforeach
        </ul>
    @endif
    @if($board['others'] !== [])
        <ul class="hc-wait-others">
            @foreach($board['others'] as $tile)
                <li wire:key="tile-{{ $tile['key'] }}"><a href="{{ $tile['href'] }}" data-desk-tile="{{ $tile['key'] }}"><x-hc.icon :name="$tile['icon']" :size="18"/><span>{{ __('desk.tile.'.$tile['key']) }}</span><strong class="num">{{ number_format($tile['count']) }}</strong></a></li>
            @endforeach
        </ul>
    @endif
    @if($board['featured'] === null && $board['others'] === [] && $board['alert'] === null)
        <x-hc.empty :title="__('desk.waiting_none')" icon="check">{{ __('desk.waiting_none_hint') }}</x-hc.empty>
    @endif
    @if($board['zero'] !== [])
        <p class="hc-wait-zero muted">{{ __('desk.nothing_in') }}
            @foreach($board['zero'] as $key)<span data-desk-zero="{{ $key }}">{{ __('desk.tile.'.$key) }}</span>@if(! $loop->last){{ app()->isLocale('ar') ? '،' : ',' }} @endif @endforeach
        </p>
    @endif
</x-hc.card>
