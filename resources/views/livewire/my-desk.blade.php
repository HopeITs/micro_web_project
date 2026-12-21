{{-- My desk (X3, X6.2, X11): the actions and one alert for the most pressing thing, then the account's own arrangement of cards.
     Editing shows on each card: drag handle, up, down, hide; hidden cards wait in the strip above. --}}
@php
    $locale = app()->getLocale();
    $name = function (string $key) use ($saved, $followed) {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, 0);

        return match ($kind) {
            'saved' => $saved[(int) $id]->name,
            'project' => isset($followed[(int) $id]) ? $followed[(int) $id]->city->code.'-'.$followed[(int) $id]->project_number : __('hc.not_set'),
            default => __('desk.card.'.$kind),
        };
    };
    $when = fn (?string $date, string $key) => $date === null ? '' : __('desk.item.'.$key, ['date' => "\u{2066}{$date}\u{2069}"]); // isolated, or Arabic shows it reversed
    // How long ago, or how soon: "3 weeks ago", "in 2 days".
    $age = fn (?string $date) => $date === null ? '' : (\Illuminate\Support\Carbon::parse($date)->isToday() ? __('desk.today')
        : \Illuminate\Support\Carbon::parse($date)->locale($locale)->diffForHumans(today(), \Carbon\CarbonInterface::DIFF_RELATIVE_TO_NOW));
    $dateKey = ['decisions' => 'requested', 'no_loan' => 'requested', 'installments' => 'due', 'visits' => 'visit', 'executive' => 'expires', 'story_returns' => 'returned'];
    $note = function (array $item, string $key) use ($when, $dateKey, $age) {
        $parts = [$age($item['date']), $when($item['date'], $dateKey[$key])];
        if ($item['amount'] !== null) {
            $parts[] = number_format($item['amount'], fmod($item['amount'], 1.0) === 0.0 ? 0 : 2).' '.$item['currency'];
        }

        return implode(' · ', array_filter($parts));
    };
@endphp
<div class="hc-desk" wire:init="loadCards">
    <header class="hc-home-head">
        <div>
            <h1>{{ __('desk.title') }}</h1>
            <p class="muted">{{ __('hc.home_title', ['name' => auth()->user()->username]) }} · {{ now()->translatedFormat('l j F Y') }}</p>
        </div>
        <div class="hc-home-tools">
        @if($actions !== [])
            <nav class="hc-home-actions" aria-label="{{ __('desk.actions') }}">
                @foreach($actions as $action)
                    <x-hc.button :href="$action['href']" :icon="$action['icon']" :variant="$loop->first ? 'primary' : 'secondary'" wire:key="qa-{{ $action['key'] }}" data-action="{{ $action['key'] }}">{{ __('desk.action.'.$action['key']) }}</x-hc.button>
                @endforeach
            </nav>
        @endif
            <x-hc.button variant="ghost" icon="edit" wire:click="edit({{ $editing ? 'false' : 'true' }})" aria-pressed="{{ $editing ? 'true' : 'false' }}" data-desk-edit>{{ __($editing ? 'desk.done' : 'desk.edit') }}</x-hc.button>
        </div>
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

    @if($editing)
        <section class="hc-desk-editbar" aria-label="{{ __('desk.edit') }}">
            <p class="muted">{{ __('desk.edit_hint') }}</p>
            <div class="hc-desk-chips">
                <span>{{ __('desk.presets') }}</span>
                @foreach(array_keys(\App\Services\Desk\DeskArrangement::PRESETS) as $preset)
                    <x-hc.button size="sm" variant="secondary" wire:click="preset('{{ $preset }}')" data-desk-preset="{{ $preset }}">{{ __('desk.preset.'.$preset) }}</x-hc.button>
                @endforeach
                <x-hc.button size="sm" variant="ghost" wire:click="resetLayout" data-desk-reset>{{ __('desk.reset') }}</x-hc.button>
            </div>
            @if($hidden !== [])
                <div class="hc-desk-chips">
                    <span>{{ __('desk.hidden_cards') }}</span>
                    @foreach($hidden as $key)
                        <x-hc.button size="sm" variant="secondary" icon="plus" wire:key="add-{{ $key }}" wire:click="show('{{ $key }}')" data-desk-show="{{ $key }}">{{ $name($key) }}</x-hc.button>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    <div @class(['hc-desk-grid', 'is-editing' => $editing]) x-data="deskSort">
        @foreach($shown as $key)
            @php([$kind, $id] = array_pad(explode(':', $key, 2), 2, 0))
            <div class="hc-desk-item is-{{ $kind }}" wire:key="desk-{{ $key }}" data-key="{{ $key }}">
                @if($editing)
                    <div class="hc-desk-controls">
                        <span class="hc-desk-handle" aria-hidden="true">⠿</span>
                        <strong>{{ $name($key) }}</strong>
                        <button type="button" wire:click="move('{{ $key }}', -1)" @disabled($loop->first) aria-label="{{ __('desk.move_up') }}: {{ $name($key) }}">↑</button>
                        <button type="button" wire:click="move('{{ $key }}', 1)" @disabled($loop->last) aria-label="{{ __('desk.move_down') }}: {{ $name($key) }}">↓</button>
                        <button type="button" wire:click="hide('{{ $key }}')" aria-label="{{ __('desk.hide') }}: {{ $name($key) }}" data-desk-hide="{{ $key }}"><x-hc.icon name="x" :size="16"/></button>
                    </div>
                @endif
                @if($kind === 'waiting')
                    @include('desk.waiting')
                @elseif($kind === 'files')
                    @include('desk.files')
                @elseif($kind === 'agenda')
                    @if($agenda !== null)@include('desk.agenda')@endif
                @elseif($kind === 'facts')
                    @include('desk.facts')
                @elseif($kind === 'cities')
                    @include('desk.cities')
                @elseif($kind === 'states')
                    @include('desk.states')
                @elseif($kind === 'recent')
                    @include('desk.recent')
                @elseif($kind === 'project' && isset($followed[(int) $id]))
                    @include('desk.project', ['project' => $followed[(int) $id]])
                @elseif($kind === 'saved')
                    @if(isset($cards[(int) $id]))
                        @include('desk.card', ['card' => $cards[(int) $id]])
                    @else
                        <x-hc.card :title="$name($key)"><p class="muted" role="status">{{ __('desk.loading') }}</p></x-hc.card>
                    @endif
                @endif
            </div>
        @endforeach
    </div>
    @if($shown === [])
        <x-hc.empty :title="__('desk.all_hidden')" icon="eye-off">{{ __('desk.all_hidden_hint') }}</x-hc.empty>
    @endif
    @if($savedTotal > $saved->count())
        <p class="muted">{{ __('desk.views_more', ['count' => $savedTotal - $saved->count()]) }}
            <a href="{{ route('projects.index', ['locale' => $locale]) }}">{{ __('desk.views_all') }}</a> · <a href="{{ route('reports.documents', ['locale' => $locale]) }}">{{ __('desk.reports_all') }}</a></p>
    @endif
</div>
