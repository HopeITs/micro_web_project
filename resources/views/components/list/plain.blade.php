{{--
    X17.3 a list that keeps its own query (HasPlainListBar or HasVisitListBar, no registered dataset), drawn whole in the new list look:

        <x-list.plain :bar="$listBar" :all="__('families.all_title')" :noun="__('families.title')" :count="..." :rows="$rows" :columns="$columns" :sort="$sort" :dir="$direction">
            <x-slot:actions>  the page's main button (one <x-hc.button size="sm">), or leave it out </x-slot:actions>
            <tbody> <tr wire:key> <td class="is-title"> name <x-list.phone-card/> </td> <td class="num"> <td class="is-state"> <x-list.row-state/> ... </tbody>
        </x-list.plain>

    bar: plainBar(); its chips, cities, tabs, search and Excel right are drawn here. The title is a sentence made of them; count: the words of the number.
    columns: key => ['label' => , 'kind' => text | number | date | list | null, 'filter' => an entry as in <x-list.column-menu>, or left out]; no kind: no order.
    sort, dir: the column the rows are ordered by; the component answers sortTo('key' | '-key' | ''). toggle: the call that ticks a value of a column filter.
    search-model: the name of the search property ('': no search). rows: a paginator, or null for a list without pages (then give total).
    conditions: false for a list with no search and no filter: no row of conditions and no panel.
    Slots: actions, own (more buttons of a wide screen), menu (the same on a phone, role="menuitem"), lead (a <th> before the columns), last (a <th> after them, for the next action),
    views (a switch before the chips, as `hc-ss-modes`), above (inside the card, before the table: a calendar), tools (beside the search: columns), notes (lines under the conditions), empty, filters (the panel's sections; left out: <x-hc.plain-filters>), totals, foot, windows.
    tab-in-title: false when the page's own title already says which tab is open.
    row-actions: rowActions() of App\Livewire\Concerns\ActsOnRows: the rows get tick boxes (<x-list.tick> first in `lead` and in every row) and the bar
    of the picked rows; pick-total: how many rows "select all" means, when it is not the whole list; what the action did is said above the list.
    Leave the default slot out of a list that is not a table and give `body` instead (cards, a board): the card then holds only that.
--}}
@props(['bar', 'all', 'noun', 'count', 'rows' => null, 'total' => null, 'columns' => [], 'sort' => '', 'dir' => 'asc', 'toggle' => 'togglePick', 'searchModel' => 'search',
    'hint' => null, 'perPage' => [], 'table' => '', 'tabsLabel' => null, 'emptyTitle' => null, 'emptyText' => null, 'emptyIcon' => 'search', 'conditions' => true, 'tabInTitle' => true, 'rowActions' => [], 'pickTotal' => null])
@php
    $total ??= $rows?->total() ?? 0;
    $comma = app()->isLocale('en') ? ', ' : '، ';
    $words = trim((string) ($bar['search'] ?? ''));
    $cities = array_map(fn ($name) => trim(explode(' · ', (string) $name)[0]), array_values(array_intersect_key($bar['cities'], array_flip($bar['chosen_cities']))));
    $tab = collect($bar['tabs'])->first(fn ($t) => $t['active'] && ! in_array($t['key'], ['', 'all'], true));
    $tails = array_map(fn ($c) => $c['label'].': '.$c['summary'], $bar['chips']);
    $title = \App\Support\Datasets\ListTitle::plain($all, $noun, $cities, [...($tab && $tabInTitle ? [$tab['label']] : []), ...$tails], $words);
    // One chip per condition; the tab is shown by the tabs themselves.
    $chips = [
        ...($words !== '' && $searchModel ? [['key' => 'search', 'label' => __('lists.search_chip'), 'summary' => $words, 'remove' => "\$set('{$searchModel}', '')", 'edit' => '']] : []),
        ...($cities !== [] ? [['key' => 'city', 'label' => __('hc.city'), 'summary' => implode($comma, $cities), 'remove' => "\$set('cities', [])", 'edit' => '']] : []),
        ...array_map(fn ($c) => [...$c, 'remove' => "removeFilter('{$c['key']}')", 'edit' => $c['edit'] ?? ''], $bar['chips']),
    ];
    $orders = array_filter($columns, fn ($c) => ($c['kind'] ?? null) !== null && ($c['sortable'] ?? true));
    $paste = "const t = (\$event.clipboardData || window.clipboardData).getData('text'); if (/[\\r\\n]/.test(t)) { \$event.preventDefault(); \$el.setRangeText(t.split(/[\\r\\n]+/).map(s => s.trim()).filter(Boolean).join(', '), \$el.selectionStart, \$el.selectionEnd, 'end'); \$el.dispatchEvent(new Event('input', { bubbles: true })); }";
    $id = $bar['id'];
    $sections = isset($filters) || ! method_exists($this, 'plainFilterSections') ? [] : $this->plainFilterSections();
    $adds = isset($filters) || $sections !== [] || count($bar['cities']) > 1;
    $ask = method_exists($this, 'askSearch') ? '$wire.askSearch()' : '';
@endphp
<x-list.frame :total="$rowActions !== [] && $pickTotal !== null ? $pickTotal : $total" :picks="$rowActions !== []" :pick-rows="$rowActions !== []" :pick-max="$rowActions !== [] ? 100 : \App\Support\Datasets\QuerySpec::MAX_VALUES" :tabs-label="$tabsLabel" {{ $attributes->merge(['data-list-plain' => true]) }}>
    <x-slot:head>
        @if($this->acted ?? null)<x-list.acted :acted="$this->acted"/>@endif
        <x-list.title :title="$title" :count="$count">
            <div class="hc-l-acts" role="group" aria-label="{{ __('lists.actions') }}">
                {{ $actions ?? '' }}
                <div class="hc-l-own hc-l-desk" x-show="n() === 0">
                    @if($bar['can_export'])
                        <button type="button" class="hc-l-btn" wire:click="exportTable('xlsx')" wire:loading.attr="disabled" wire:target="exportTable" data-export="xlsx"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>
                    @endif
                    {{ $own ?? '' }}
                </div>
                @if($bar['can_export'] || $rowActions !== [] || (isset($menu) && $menu->hasActualContent()))
                    <div class="hc-l-more hc-l-phone" x-on:click.outside="moreOpen = false" x-on:keydown.escape.stop="moreOpen = false; $refs.more.focus()">
                        <button type="button" class="hc-l-btn is-icon" x-ref="more" x-on:click="moreOpen = ! moreOpen" aria-haspopup="menu" :aria-expanded="moreOpen ? 'true' : 'false'" aria-label="{{ __('lists.more_actions') }}" title="{{ __('lists.more_actions') }}" data-open="more"><span aria-hidden="true">⋮</span></button>
                        <div class="hc-l-menu is-more" x-show="moreOpen" x-cloak role="menu" x-on:click="moreOpen = false">
                            @if($rowActions !== [])<button type="button" role="menuitem" x-on:click="selecting = true" data-select-rows><x-hc.icon name="check" :size="18"/>{{ __('lists.select') }}</button>@endif
                            @if($bar['can_export'])<button type="button" role="menuitem" wire:click="exportTable('xlsx')"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>@endif
                            {{ $menu ?? '' }}
                        </div>
                    </div>
                @endif
            </div>
        </x-list.title>

        {{-- Nothing to choose (no filters, one city, no search): no "+ condition" and no panel button. --}}
        @if($conditions)
        <x-list.conditions :chips="$chips" :add="$adds">
            @isset($views)<x-slot:lead>{{ $views }}</x-slot:lead> @endisset
            @if($orders !== [])
                <x-slot:sort>
                    <label class="hc-l-btn hc-l-order hc-l-phone"><span aria-hidden="true">⇅</span><span class="sr-only">{{ __('lists.sort') }}</span>
                        <select wire:change="sortTo($event.target.value)">
                            <option value="">{{ __('lists.sort') }}</option>
                            @foreach($orders as $key => $c)
                                <option value="{{ $key }}" @selected($sort === $key && $dir === 'asc')>{{ $c['label'] }}: {{ __('lists.sort_up.'.$c['kind']) }}</option>
                                <option value="-{{ $key }}" @selected($sort === $key && $dir === 'desc')>{{ $c['label'] }}: {{ __('lists.sort_down.'.$c['kind']) }}</option>
                            @endforeach
                        </select>
                    </label>
                </x-slot:sort>
            @endif
            @if($searchModel)
                <x-slot:search>
                    {{-- Typing searches the list; Enter reads the words as conditions. A column pasted from Excel becomes commas (any of them). --}}
                    <form class="hc-l-search" role="search" x-on:submit.prevent="{{ $ask }}">
                        <x-hc.icon name="search" :size="18"/>
                        <label class="sr-only" for="{{ $id }}-q">{{ __('lists.search_here') }}</label>
                        <input id="{{ $id }}-q" type="search" wire:model.live.debounce.300ms="{{ $searchModel }}" placeholder="{{ __('lists.search_here') }}" title="{{ $hint ?? $bar['placeholder'] ?? '' }}" maxlength="200" autocomplete="off" x-on:paste="{{ $paste }}" data-ask="search">
                    </form>
                </x-slot:search>
            @endif
            @isset($tools)<x-slot:tail>{{ $tools }}</x-slot:tail> @endisset
        </x-list.conditions>
        @endif

        @if(($this->askNote ?? '') !== '')<p class="hc-l-note" role="status" data-ask-note>{{ $this->askNote }}</p>@endif
        <x-list.last/>
        {{ $notes ?? '' }}
    </x-slot:head>

    @if($bar['tabs'] !== [])
        <x-slot:tabs>
            @foreach($bar['tabs'] as $t)
                <button type="button" class="hc-l-tab" wire:key="tab-{{ $t['key'] }}" wire:click="selectTab('{{ $t['key'] }}')" aria-pressed="{{ $t['active'] ? 'true' : 'false' }}" data-tab="{{ $t['key'] }}">{{ $t['label'] }} <b>{{ number_format($t['count']) }}</b></button>
            @endforeach
        </x-slot:tabs>
    @endif

    {{ $above ?? '' }}
    @if($rowActions !== [])<x-list.selection-bar :row-actions="$rowActions" :max="100"/>@endif
    @isset($body)
        {{ $body }}
    @else
        <div class="hc-l-scroll" x-ref="scroll" wire:loading.class="is-busy">
            {{-- Server-side search, order and pages: the client-side table tools stay off. An empty list keeps its column names, so a filter can be taken off there. --}}
            <table class="hc-table hc-l-table {{ $table }}" data-smart="off">
                <thead><tr>
                    {{ $lead ?? '' }}
                    @foreach($columns as $key => $c)
                        @php $on = $sort === $key; @endphp
                        <th scope="col" @class(['num' => ($c['kind'] ?? null) === 'number']) @if(isset($orders[$key])) aria-sort="{{ $on ? ($dir === 'desc' ? 'descending' : 'ascending') : 'none' }}" @endif wire:key="th-{{ $key }}">
                            @if(isset($orders[$key]) || isset($c['filter']))
                                <x-list.column-menu :col="['key' => $key, 'label' => $c['label'], 'kind' => $c['kind'] ?? 'text', 'sortable' => isset($orders[$key]), 'dir' => $on ? ($dir === 'desc' ? 'desc' : 'asc') : null]" :filter="$c['filter'] ?? null" :toggle="$toggle"/>
                            @else
                                <span class="hc-l-th">{{ $c['label'] }}</span>
                            @endif
                        </th>
                    @endforeach
                    {{ $last ?? '' }}
                </tr></thead>
                @if($total === 0)
                    <tbody><tr class="hc-l-empty"><td colspan="{{ count($columns) + (isset($lead) ? 1 : 0) + (isset($last) ? 1 : 0) }}">
                        @isset($empty){{ $empty }}@else<x-hc.empty :title="$emptyTitle ?? __('hc.no_results')" :icon="$emptyIcon">{{ $emptyText }}</x-hc.empty>@endisset
                        @if(method_exists($this, 'withoutOne'))<x-list.without :without="$this->withoutOne($chips, $bar['tabs'])"/>@endif
                    </td></tr></tbody>
                @else
                    {{ $slot }}
                @endif
            </table>
        </div>
        <x-list.value-menu/>
    @endisset

    <x-slot:foot>
        @isset($totals)<div class="hc-l-totals" role="group" aria-label="{{ __('lists.totals') }}">{{ $totals }}</div>@endisset
        @if($rows !== null)
            <div class="hc-pagination">
                <span aria-live="polite">{{ __('hc.results', ['count' => number_format($total)]) }}@if($rows->lastPage() > 1) · {{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}@endif</span>
                @if($perPage !== [] && $total > min($perPage))
                    <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span>
                        <select class="hc-select" wire:model.live="perPage">@foreach($perPage as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach</select>
                    </label>
                @endif
                @if($rows->lastPage() > 1)
                    <nav aria-label="pagination">
                        <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rows->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                        <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rows->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
                    </nav>
                @endif
            </div>
        @endif
        {{ $foot ?? '' }}
    </x-slot:foot>

    <x-slot:windows>
        {{-- The conditions, closed until asked for: the search on a phone, the cities and the filters of the list. --}}
        @if($conditions)
        <div class="hc-drawer-root" x-show="panelOpen" x-cloak x-on:keydown.escape.window="panelOpen = false" data-conditions-panel>
            <div class="hc-overlay" x-on:click="panelOpen = false" aria-hidden="true"></div>
            <section class="hc-drawer" role="dialog" aria-modal="true" aria-label="{{ __('lists.conditions') }}" x-trap.noscroll="panelOpen">
                <header>
                    <h2>{{ __('lists.conditions') }}</h2>
                    <button type="button" class="hc-icon-btn" x-on:click="panelOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
                </header>
                <div class="hc-drawer-body">
                    <div class="hc-l-panel">
                        @if($searchModel)
                            <form class="hc-l-search hc-l-phone" role="search" x-on:submit.prevent="{{ $ask === '' ? '' : $ask.'; ' }}panelOpen = false">
                                <x-hc.icon name="search" :size="18"/>
                                <label class="sr-only" for="{{ $id }}-qp">{{ __('lists.search_here') }}</label>
                                <input id="{{ $id }}-qp" type="search" wire:model.live.debounce.300ms="{{ $searchModel }}" placeholder="{{ __('lists.search_here') }}" maxlength="200" autocomplete="off">
                            </form>
                        @endif
                        @if(count($bar['cities']) > 1)
                            <fieldset class="hc-l-cities" data-cities>
                                <legend>{{ __('hc.cities') }}</legend>
                                @foreach($bar['cities'] as $cid => $label)
                                    <label class="hc-city-check" wire:key="city-{{ $cid }}">
                                        <input type="checkbox" @checked(in_array((string) $cid, $bar['chosen_cities'], true)) wire:click="toggleCity({{ (int) $cid }})"> <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </fieldset>
                        @endif
                        @isset($filters){{ $filters }}@elseif($sections !== [])<x-hc.plain-filters :filters="$sections"/>@endisset
                    </div>
                </div>
                <footer>
                    <x-hc.button x-on:click="panelOpen = false">{{ __('hc.list_bar.show_results', ['count' => number_format($total)]) }}</x-hc.button>
                    @if($chips !== [])
                        <x-hc.button variant="ghost" wire:click="clearFilters">{{ __('lists.clear_all') }}</x-hc.button>
                    @endif
                </footer>
            </section>
        </div>
        @endif
        {{ $windows ?? '' }}
    </x-slot:windows>
</x-list.frame>
