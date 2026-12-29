{{--
    X17.2: the conditions panel of the list and of the statistics (the frame's panelOpen): what to see ($want, with the variables of
    explore/partials/sources and $pages), the search on a phone, the cities ($cities by id, $chosen ids as text), the filters ($filterBar) and
    the AND / OR builder ($builder; left out: a list without it). $total: the rows found; $clearable: some condition is in force.
--}}
<div class="hc-drawer-root" x-show="panelOpen" x-cloak x-on:keydown.escape.window="panelOpen = false" data-conditions-panel>
    <div class="hc-overlay" x-on:click="panelOpen = false" aria-hidden="true"></div>
    <section class="hc-drawer" role="dialog" aria-modal="true" aria-label="{{ __('lists.conditions') }}" x-trap.noscroll="panelOpen">
        <header>
            <h2>{{ __('lists.conditions') }}</h2>
            <button type="button" class="hc-icon-btn" x-on:click="panelOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
        </header>
        <div class="hc-drawer-body">
            <div class="hc-l-panel">
                @if($want)
                    <div class="hc-l-want" data-want="panel"><span>{{ __('lists.want') }}</span> @include('explore.partials.sources', ['pages' => $pages])</div>
                @endif
                <form class="hc-l-search hc-l-phone" role="search" x-on:submit.prevent="$wire.askSearch(); panelOpen = false">
                    <x-hc.icon name="search" :size="18"/>
                    <label class="sr-only" for="q-panel">{{ __('lists.search_here') }}</label>
                    <input id="q-panel" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('lists.search_here') }}" maxlength="1000" autocomplete="off">
                </form>
                @if(count($cities) > 1)
                    <fieldset class="hc-l-cities" data-cities>
                        <legend>{{ __('hc.cities') }}</legend>
                        @foreach($cities as $id => $label)
                            <label class="hc-city-check" wire:key="city-{{ $source }}-{{ $id }}">
                                <input type="checkbox" @checked(in_array((string) $id, $chosen, true)) wire:click="toggleCity({{ (int) $id }})"> <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                @endif
            </div>
            <x-hc.filter-bar :bar="[...$filterBar, 'ask' => null, 'views' => null]"/>
            @isset($builder)
                @include('livewire.partials.pivot-conditions')
            @endisset
        </div>
        <footer>
            <x-hc.button x-on:click="panelOpen = false">{{ __('data.show_results', ['count' => number_format($total)]) }}</x-hc.button>
            @if($clearable)
                <x-hc.button variant="ghost" wire:click="clearFilters">{{ __('lists.clear_all') }}</x-hc.button>
            @endif
        </footer>
    </section>
</div>
