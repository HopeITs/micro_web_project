{{-- My desk (X3, simplified in X6.2): three actions, one alert for the most pressing thing, what waits on the account with the items
     themselves (kinds with nothing share one line), and its saved views and reports when it has any. The parts are placed by .hc-home. --}}
@php
    $locale = app()->getLocale();
    $when = fn (?string $date, string $key) => $date === null ? '' : __('desk.item.'.$key, ['date' => $date]);
    // How long ago, or how soon: "3 weeks ago", "in 2 days".
    $age = fn (?string $date) => $date === null ? '' : (\Illuminate\Support\Carbon::parse($date)->isToday() ? __('desk.today')
        : \Illuminate\Support\Carbon::parse($date)->locale($locale)->diffForHumans(today(), \Carbon\CarbonInterface::DIFF_RELATIVE_TO_NOW));
    $dateKey = ['decisions' => 'requested', 'no_loan' => 'requested', 'installments' => 'due', 'visits' => 'visit', 'executive' => 'expires'];
    $note = function (array $item, string $key) use ($when, $dateKey, $age) {
        $parts = [$age($item['date']), $when($item['date'], $dateKey[$key])];
        if ($item['amount'] !== null) {
            $parts[] = number_format($item['amount'], fmod($item['amount'], 1.0) === 0.0 ? 0 : 2).' '.$item['currency'];
        }

        return implode(' · ', array_filter($parts));
    };
@endphp
<div class="hc-desk">
    <header class="hc-home-head">
        <div>
            <h1>{{ __('desk.title') }}</h1>
            <p class="muted">{{ __('hc.home_title', ['name' => auth()->user()->username]) }} · {{ now()->translatedFormat('l j F Y') }}</p>
        </div>
        @if($actions !== [])
            <nav class="hc-home-actions" aria-label="{{ __('desk.actions') }}">
                @foreach($actions as $action)
                    <x-hc.button :href="$action['href']" :icon="$action['icon']" :variant="$loop->first ? 'primary' : 'secondary'" wire:key="qa-{{ $action['key'] }}" data-action="{{ $action['key'] }}">{{ __('desk.action.'.$action['key']) }}</x-hc.button>
                @endforeach
            </nav>
        @endif
    </header>

    @if($alert = $board['alert'])
        <section class="hc-home-alert" role="status" data-desk-alert="{{ $alert['key'] }}">
            <x-hc.icon name="warning" :size="22"/>
            <div>
                <p><strong class="num">{{ number_format($alert['count']) }}</strong> <strong>{{ __('desk.tile.'.$alert['key']) }}</strong></p>
                @if($first = $alert['first'])
                    <p class="muted">{{ __('desk.first.'.$alert['key']) }}: <bdi class="ltr">{{ $first['date'] }}</bdi> ({{ $age($first['date']) }}) · <x-hc.project-number :code="$first['code']" :number="$first['number']"/> · {{ $first['title'] }}</p>
                @endif
            </div>
            <div class="hc-home-alert-actions">
                @if($alert['first'])<x-hc.button :href="$alert['first']['href']" size="sm">{{ __('desk.open_first') }}</x-hc.button>@endif
                <x-hc.button :href="$alert['href']" size="sm" variant="secondary" data-desk-tile="{{ $alert['key'] }}">{{ __('desk.show_all') }}</x-hc.button>
            </div>
        </section>
    @endif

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

    <div class="hc-home-views" wire:init="loadCards">
        @if($cards === null)
            <p class="muted" role="status">{{ __('desk.loading') }}</p>
        @elseif($cards !== [])
            <section aria-labelledby="desk-views">
                <h2 id="desk-views">{{ __('desk.views') }}</h2>
                <div class="hc-grid" style="grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr))">
                    @foreach($cards as $card)
                        @include('desk.card', ['card' => $card])
                    @endforeach
                </div>
                @if($savedTotal > count($cards))
                    <p class="muted" style="margin-block-start:8px">{{ __('desk.views_more', ['count' => $savedTotal - count($cards)]) }}
                        <a href="{{ route('projects.index', ['locale' => $locale]) }}">{{ __('desk.views_all') }}</a> · <a href="{{ route('reports.documents', ['locale' => $locale]) }}">{{ __('desk.reports_all') }}</a></p>
                @endif
            </section>
        @endif
    </div>
</div>
