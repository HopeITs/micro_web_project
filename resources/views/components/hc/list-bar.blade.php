{{--
    X7 T8a (owner, 4 Dec 2026): the one-row bar of the data page for every list, with the same markup and classes as livewire/explore-page.
    <x-hc.list-bar :bar="$listBar" :picker="$columnPicker" :export="true"/> where $listBar = $this->listBar($rows->total())
    (App\Livewire\Concerns\HasListBar). Draws, top to bottom: the tabs with counts (when the list has any), one row with the search box
    (several lines pasted become commas), «اسأل», the city menu, «فلاتر» with the count of filters, the columns and the row density,
    the ask note, the applied filters as chips, "N results" + Clear, and the side panel holding <x-hc.filter-bar> (without its own ask box).
    Its Alpine state is its own; ids and wire:keys carry the bar's id, so two bars never collide.
    Props: cityAction (default toggleCity), clearAction (default clearFilters), searchModel (default search), export (the one Excel button: the picker's, or alone when the list has no picker; shown only when bar.can_export; default on).
    tabsOnly draws the tabs alone. (T10c: bar.with_search / bar.with_filters = false hide the search box / the filters button and drawer for a tab that has none.) Slots: `columns` replaces the column picker; `actions` adds buttons at the end of the row. The window event `hc-open-filters` (dispatched by the column filters of the table header) opens the drawer. `can_ask` shows «اسأل» (HasListBar: datasets; AsksInWords: lists with their own query). Slot `drawer` replaces the drawer's <x-hc.filter-bar> for lists without a registered dataset (X7 T10b, App\Livewire\Concerns\HasPlainListBar).
--}}
@props(['bar', 'picker' => null, 'export' => true, 'showCityMenu' => true, 'cityAction' => 'toggleCity', 'clearAction' => 'clearFilters', 'searchModel' => 'search', 'columns' => null, 'actions' => null, 'drawer' => null, 'tabsOnly' => false, 'individualFilter' => null, 'singleChoiceFilter' => null])
@php
    $id = $bar['id'];
    $chips = $bar['chips'];
    $cities = $bar['cities'];
    $chosen = $bar['chosen_cities'];
    $selectedOptions = array_intersect_key($individualFilter['options'] ?? [], array_flip($individualFilter['selected'] ?? []));
    $extraOptions = count($selectedOptions) - 3;
    $filtered = $chips !== [] || $bar['search'] !== '' || $chosen !== [];
@endphp
<div class="hc-list-bar" x-data="{ filtersOpen: false }" x-on:hc-open-filters.window="filtersOpen = true" data-list-bar="{{ $id }}">
    @if($bar['tabs'] !== [])
        <div class="hc-stage-tabs" role="group" aria-label="{{ __('hc.list_bar.tabs') }}">
            @foreach($bar['tabs'] as $tab)
                <button type="button" class="hc-stage-tab" wire:key="{{ $id }}-tab-{{ $tab['key'] }}" wire:click="selectTab({{ \Illuminate\Support\Js::from($tab['key']) }})" aria-pressed="{{ $tab['active'] ? 'true' : 'false' }}" data-tab="{{ $tab['key'] }}">
                    @if($tab['key'] !== 'all')<i class="hc-stage-tab-dot @if($tab['tone'] ?? null) is-{{ $tab['tone'] }} @endif" aria-hidden="true"></i>@endif{{ $tab['label'] }} <b>{{ number_format($tab['count']) }}</b>
                </button>
            @endforeach
        </div>
    @endif

    @if(! $tabsOnly)
    <div class="hc-data-bar">
        @if($bar['with_search'] ?? true)
        <div class="hc-data-search">
            <label class="sr-only" for="{{ $id }}-q">{{ __('hc.search') }}</label>
            {{-- A column pasted from Excel arrives as lines and an input drops line breaks, so they become commas (OR). --}}
            <div class="hc-search-input" x-data>
                <x-hc.icon name="search" :size="18"/>
                <input id="{{ $id }}-q" class="hc-input" type="search" wire:model.live.debounce.300ms="{{ $searchModel }}" placeholder="{{ $bar['placeholder'] }}" title="{{ __('hc.search_multi_hint') }}" autocomplete="off"
                       x-on:paste="const t = ($event.clipboardData || window.clipboardData).getData('text'); if (/[\r\n]/.test(t)) { $event.preventDefault(); $el.setRangeText(t.split(/[\r\n]+/).map(s => s.trim()).filter(Boolean).join(', '), $el.selectionStart, $el.selectionEnd, 'end'); $el.dispatchEvent(new Event('input', { bubbles: true })); }">
            </div>
            @if($bar['can_ask'])
                <x-hc.button variant="secondary" size="sm" icon="spark" wire:click="askSearch" title="{{ __('hc.list_bar.ask_hint') }}" data-ask="search">{{ __('hc.list_bar.ask') }}</x-hc.button>
            @endif
        </div>
        @endif
        @if($showCityMenu && count($cities) > 1)
            <div class="hc-filter-add" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.stop="open = false">
                <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="true" aria-controls="{{ $id }}-cities" data-open="cities">
                    {{ $chosen === [] ? __('hc.list_bar.all_cities') : (count($chosen) === 1 ? ($cities[$chosen[0]] ?? __('hc.list_bar.cities_count', ['count' => 1])) : __('hc.list_bar.cities_count', ['count' => count($chosen)])) }} <span aria-hidden="true">▾</span>
                </button>
                <div id="{{ $id }}-cities" class="hc-dropdown hc-city-menu" x-show="open" x-cloak role="group" aria-label="{{ __('hc.cities') }}">
                    @foreach($cities as $cityId => $label)
                        <label class="hc-city-check" wire:key="{{ $id }}-city-{{ $cityId }}">
                            <input type="checkbox" @checked(in_array((string) $cityId, $chosen, true)) wire:click="{{ $cityAction }}({{ (int) $cityId }})"> <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        @endif
        @if($bar['with_filters'] ?? true)
        <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" x-on:click="filtersOpen = true" aria-haspopup="dialog" aria-controls="{{ $id }}-drawer" data-open="filters">
            <x-hc.icon name="filter" :size="16"/>{{ __('hc.list_bar.filters') }}@if($chips !== []) <b class="hc-count-dot">{{ count($chips) }}</b>@endif
        </button>
        @endif
        @if($columns)
            {{ $columns }}
        @elseif($picker)
            <x-hc.column-picker :picker="$picker" :export="$export" :excel-only="true"/>
        @elseif($export && ($bar['can_export'] ?? false))
            {{-- X7 T9a: a list without a column picker still exports everything it matches, as one Excel button (exportTable('xlsx')). --}}
            <div class="hc-export" role="group" aria-label="{{ __('hc.export') }}" title="{{ __('hc.export_hint') }}">
                <x-hc.button variant="secondary" size="sm" wire:click="exportTable('xlsx')" data-export="xlsx">{{ __('hc.export_xlsx') }}</x-hc.button>
            </div>
        @endif
        {{ $actions }}
    </div>

    @if($bar['ask_note'] !== '')
        <p class="hc-hint hc-data-note" role="status">{{ $bar['ask_note'] }}</p>
    @endif

    @if($filtered)
        <div class="hc-applied" role="group" aria-label="{{ __('hc.filters') }}" x-data="{ expanded: false }">
            @unless($showCityMenu)
                @foreach($chosen as $cityId)
                    @continue(! isset($cities[$cityId]))
                    @php($removeCityLabel = __('hc.filter_remove', ['field' => $cities[$cityId]]))
                    <span class="hc-filter-chip" wire:key="{{ $id }}-applied-city-{{ $cityId }}">
                        <span class="hc-filter-chip-main">
                            <span class="hc-filter-chip-field">{{ __('staff.tasks.city') }}:</span> <span>{{ $cities[$cityId] }}</span>
                        </span>
                        <button type="button" class="hc-filter-chip-x" wire:click="{{ $cityAction }}({{ (int) $cityId }})"
                            aria-label="{{ $removeCityLabel }}" title="{{ $removeCityLabel }}"><x-hc.icon name="x" :size="14"/></button>
                    </span>
                @endforeach
            @endunless
            @foreach($chips as $chip)
                @if($selectedOptions !== [] && $chip['key'] === $individualFilter['field'])
                    @foreach($selectedOptions as $value => $label)
                        @php($removeLabel = __('hc.filter_remove', ['field' => $label]))
                        <span class="hc-filter-chip" wire:key="{{ $id }}-applied-{{ $chip['key'] }}-{{ $value }}"
                            @if($loop->index >= 3) x-show="expanded" x-cloak @endif>
                            <span class="hc-filter-chip-main">
                                <span class="hc-filter-chip-field">{{ $chip['label'] }}:</span> <span>{{ $label }}</span>
                            </span>
                            <button type="button" class="hc-filter-chip-x"
                                wire:click="toggleColumnValue({{ \Illuminate\Support\Js::from($chip['key']) }}, {{ \Illuminate\Support\Js::from((string) $value) }})"
                                aria-label="{{ $removeLabel }}" title="{{ $removeLabel }}"><x-hc.icon name="x" :size="14"/></button>
                        </span>
                    @endforeach
                    @if($extraOptions > 0)
                        <button type="button" class="hc-chip" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded"
                            aria-label="{{ __('hc.list_bar.extra_filters', ['count' => $extraOptions, 'field' => $chip['label']]) }}">+{{ $extraOptions }}</button>
                    @endif
                    @continue
                @endif
                <span class="hc-filter-chip" wire:key="{{ $id }}-applied-{{ $chip['key'] }}">
                    <button type="button" class="hc-filter-chip-main" x-on:click="filtersOpen = true; $wire.openFilter({{ \Illuminate\Support\Js::from($chip['key']) }})">
                        <span class="hc-filter-chip-field">{{ $chip['label'] }}:</span> <span>{{ $chip['summary'] }}</span>
                    </button>
                    <button type="button" class="hc-filter-chip-x" wire:click="removeFilter({{ \Illuminate\Support\Js::from($chip['key']) }})" aria-label="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}" title="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}"><x-hc.icon name="x" :size="14"/></button>
                </span>
            @endforeach
            <span class="hc-list-bar-count muted" aria-live="polite">{{ __('hc.results', ['count' => number_format($bar['total'])]) }}</span>
            <x-hc.button variant="ghost" size="sm" icon="x" wire:click="{{ $clearAction }}">{{ __('hc.clear') }}</x-hc.button>
        </div>
    @endif

    {{-- Every condition and the saved views, in one side panel (the shared filter bar, without its own ask box: the search box asks). --}}
    @if($bar['with_filters'] ?? true)
    <div class="hc-drawer-root" x-show="filtersOpen" x-cloak x-on:keydown.escape.window="filtersOpen = false">
        <div class="hc-overlay" x-on:click="filtersOpen = false" aria-hidden="true"></div>
        <section id="{{ $id }}-drawer" class="hc-drawer" role="dialog" aria-modal="true" aria-label="{{ __('hc.list_bar.filters_title') }}" x-trap.noscroll="filtersOpen">
            <header>
                <h2>{{ __('hc.list_bar.filters_title') }}</h2>
                <button type="button" class="hc-icon-btn" x-on:click="filtersOpen = false" aria-label="{{ __('hc.list_bar.close') }}" title="{{ __('hc.list_bar.close') }}"><x-hc.icon name="x"/></button>
            </header>
            <div class="hc-drawer-body">
                @if($drawer){{ $drawer }}@else<x-hc.filter-bar :bar="$bar['filter_bar']" :single-choice-filter="$singleChoiceFilter"/>@endif
            </div>
            <footer>
                <x-hc.button x-on:click="filtersOpen = false">{{ __('hc.list_bar.show_results', ['count' => number_format($bar['total'])]) }}</x-hc.button>
                @if($filtered)
                    <x-hc.button variant="ghost" wire:click="{{ $clearAction }}">{{ __('hc.clear') }}</x-hc.button>
                @endif
            </footer>
        </section>
    </div>
    @endif
    @endif
</div>
