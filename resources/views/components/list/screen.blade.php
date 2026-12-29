{{--
    X17.2.4 a list that is a page of its own (loans, instalments, purchases), drawn whole with the pieces of this folder, for a component on
    App\Livewire\Concerns\HasListScreen:

        <x-list.screen :rows="$rows" :table="$table" :bar="$listBar" :picker="$columnPicker" :screen="$screen" :add="..." :analyze="..."/>

    bar: listBar(); screen: listScreen(); add: addButton() or null; analyze: the address of the statistics of the same source, or null;
    notes: lines under the conditions; tabs-label: what the tabs are; link, link-title and late: see <x-list.table>.
    :picks="false": no tick boxes (and no totals line when the number of rows is all it would say).
    pick-actions: more actions on the picked rows (see <x-list.selection-bar>), only those the account may use. above: a slot inside the card, before the table (a calendar); found: the rows of the list when the table
    shows a part of them (one day); empty: the words of an empty table then. Slots: actions (the page's main
    button when it is not `add`), own and menu (more buttons of a wide screen; the same on a phone, role="menuitem"), foot (lines under the pager).
    Excel shows only for who may export, the tick boxes for who may do something with picked rows; «احفظ» and «المحفوظة» open the saved views of the list.
--}}
@props(['rows', 'table', 'bar', 'picker', 'screen', 'add' => null, 'analyze' => null, 'notes' => [], 'tabsLabel' => null, 'link' => null, 'linkTitle' => null, 'late' => null, 'error' => null, 'pickActions' => [], 'picks' => true, 'found' => null, 'empty' => null])
@php
    $chips = $screen['chips'];
    $total = $rows->total();
    $excel = $bar['can_export'];
    $ticks = $picks && ($excel || $pickActions !== []);
    $orders = array_filter($table['columns'], fn ($c) => $c['sortable']);
    $orderKind = fn ($field) => $field->hasOptions() ? 'list' : (in_array($field->type, ['number', 'money'], true) ? 'number' : $field->type);
    $paste = "const t = (\$event.clipboardData || window.clipboardData).getData('text'); if (/[\\r\\n]/.test(t)) { \$event.preventDefault(); \$el.setRangeText(t.split(/[\\r\\n]+/).map(s => s.trim()).filter(Boolean).join(', '), \$el.selectionStart, \$el.selectionEnd, 'end'); \$el.dispatchEvent(new Event('input', { bubbles: true })); }";
    $views = $bar['filter_bar']['views'];
@endphp
<x-list.frame :total="$total" :picks="$ticks" :tabs-label="$tabsLabel" data-list-screen>
    <x-slot:head>
        <x-list.title :title="$screen['title']" :count="$screen['count']">
            <div class="hc-l-acts" role="group" aria-label="{{ __('lists.actions') }}">
                @if($add)
                    <livewire:project-picker :target="$add['target']" :capability="$add['capability']" :label="$add['label']" key="list-add"/>
                @endif
                {{ $actions ?? '' }}
                <div class="hc-l-own hc-l-desk" x-show="n() === 0">
                    @if($analyze)
                        <a class="hc-l-btn" href="{{ $analyze['url'] }}" title="{{ __('smart.analyze_hint') }}" data-analyze="{{ $analyze['source'] }}"><x-hc.icon name="chart" :size="18"/>{{ __('smart.analyze') }}</a>
                    @endif
                    @if($excel)
                        <button type="button" class="hc-l-btn" wire:click="exportTable('xlsx')" wire:loading.attr="disabled" wire:target="exportTable" title="{{ __('hc.export_hint') }}" data-export="xlsx"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>
                    @endif
                    <button type="button" class="hc-l-btn" x-on:click="savedOpen = true" aria-haspopup="dialog" data-open="save"><x-hc.icon name="pin" :size="18"/>{{ __('lists.save') }}</button>
                    {{ $own ?? '' }}
                </div>
                <div class="hc-l-more" x-show="n() === 0" x-on:click.outside="moreOpen = false" x-on:keydown.escape.stop="moreOpen = false; $refs.more.focus()">
                    <button type="button" class="hc-l-btn is-icon" x-ref="more" x-on:click="moreOpen = ! moreOpen" aria-haspopup="menu" :aria-expanded="moreOpen ? 'true' : 'false'" aria-label="{{ __('lists.more_actions') }}" title="{{ __('lists.more_actions') }}" data-open="more"><span aria-hidden="true">⋮</span></button>
                    <div class="hc-l-menu is-more" x-show="moreOpen" x-cloak role="menu" x-on:click="moreOpen = false">
                        @if($ticks)
                            <button type="button" role="menuitem" class="hc-l-phone" x-on:click="selecting = true" data-select-rows><x-hc.icon name="check" :size="18"/>{{ __('lists.select') }}</button>
                        @endif
                        @if($excel)
                            <button type="button" role="menuitem" class="hc-l-phone" wire:click="exportTable('xlsx')"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>
                        @endif
                        @if($analyze)
                            <a role="menuitem" class="hc-l-phone" href="{{ $analyze['url'] }}"><x-hc.icon name="chart" :size="18"/>{{ __('smart.analyze') }}</a>
                        @endif
                        <button type="button" role="menuitem" class="hc-l-phone" x-on:click="setTimeout(() => $root.querySelector('.hc-column-picker > button').click())"><x-hc.icon name="table" :size="18"/>{{ __('lists.columns') }}</button>
                        <button type="button" role="menuitem" x-on:click="savedOpen = true" aria-haspopup="dialog" data-open="saved"><x-hc.icon name="layers" :size="18"/>{{ __('lists.saved') }}</button>
                        {{ $menu ?? '' }}
                    </div>
                </div>
            </div>
        </x-list.title>

        <x-list.conditions :chips="$chips">
            <x-slot:sort>
                <label class="hc-l-btn hc-l-order hc-l-phone"><span aria-hidden="true">⇅</span><span class="sr-only">{{ __('lists.sort') }}</span>
                    <select wire:change="sortTo($event.target.value)" wire:key="order-{{ $table['columns'][0]['key'] }}">
                        <option value="">{{ __('lists.sort') }}</option>
                        @foreach($orders as $col)
                            <option value="{{ $col['key'] }}" @selected($col['dir'] === 'asc')>{{ $col['label'] }}: {{ __('lists.sort_up.'.$orderKind($col['field'])) }}</option>
                            <option value="-{{ $col['key'] }}" @selected($col['dir'] === 'desc')>{{ $col['label'] }}: {{ __('lists.sort_down.'.$orderKind($col['field'])) }}</option>
                        @endforeach
                    </select>
                </label>
            </x-slot:sort>
            <x-slot:search>
                {{-- Typing searches the list; Enter reads the words as conditions. A column pasted from Excel becomes commas (any of them). --}}
                <form class="hc-l-search" role="search" x-on:submit.prevent="$wire.askSearch()">
                    <x-hc.icon name="search" :size="18"/>
                    <label class="sr-only" for="q">{{ $bar['placeholder'] }}</label>
                    <input id="q" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('lists.search_here') }}" title="{{ __('hc.search_multi_hint') }}@if($bar['can_ask']) {{ __('lists.search_hint') }}@endif" maxlength="1000" autocomplete="off" x-on:paste="{{ $paste }}" data-ask="search">
                </form>
            </x-slot:search>
            <x-slot:tail><x-hc.column-picker :picker="$picker" :export="false"/></x-slot:tail>
        </x-list.conditions>

        @if($bar['ask_note'] !== '')<p class="hc-l-note" role="status" data-ask-note>{{ $bar['ask_note'] }}</p>@endif
        <x-list.last/>
        @foreach($notes as $note)<p class="hc-l-note" data-list-note>{{ $note }}</p>@endforeach
        @if($error)<x-hc.alert type="warning">{{ $error }}</x-hc.alert>@endif
    </x-slot:head>

    @if($bar['tabs'] !== [])
        <x-slot:tabs>
            @foreach($bar['tabs'] as $tab)
                <button type="button" class="hc-l-tab" wire:key="tab-{{ $tab['key'] }}" wire:click="selectTab({{ \Illuminate\Support\Js::from($tab['key']) }})" aria-pressed="{{ $tab['active'] ? 'true' : 'false' }}" data-tab="{{ $tab['key'] }}">{{ $tab['label'] }} <b>{{ number_format($tab['count']) }}</b></button>
            @endforeach
        </x-slot:tabs>
    @endif

    {{ $above ?? '' }}
    @if($ticks)
        <x-list.selection-bar :actions="[...($excel ? [['key' => 'excel', 'icon' => 'download', 'label' => __('lists.excel_picked'), 'short' => __('lists.excel'), 'click' => 'exportTable(\'xlsx\')']] : []), ...$pickActions]"/>
    @endif
    {{-- The table stays when nothing matches, so the menus of its columns stay in reach. --}}
    <x-list.table :rows="$rows" :table="$table" :filters="$screen['filters']" toggle="toggleColumnValue" :selectable="$ticks" :currency="$screen['currency']" :card="$screen['card']" :narrowed="$chips !== []" :link="$link" :link-title="$linkTitle" :late="$late" :empty="$empty" :without="$screen['without']"/>

    <x-slot:foot>
        @if($ticks || count($screen['figures']) > 1)
        <div class="hc-l-totals" role="group" aria-label="{{ __('lists.totals') }}">
            <p x-show="n() > 0" x-cloak role="status" data-picked><strong>{{ __('lists.picked_totals') }}</strong>
                <template x-for="f in figures ?? []" :key="f.label + f.value"><span><b class="num" x-text="f.value"></b> <span x-text="f.label"></span></span></template></p>
            <p :class="n() > 0 && 'is-small'" data-figures><strong x-show="n() > 0" x-cloak>{{ __('lists.whole_list') }}</strong>
                @foreach($screen['figures'] as $f)<span><b class="num">{{ $f['value'] }}</b> {{ $f['label'] }}</span>@endforeach</p>
        </div>
        @endif
        <div class="hc-pagination">
            <span aria-live="polite">{{ __('hc.results', ['count' => number_format($total)]) }}@if($rows->lastPage() > 1) · {{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}@endif</span>
            <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span>
                <select class="hc-select" wire:model.live="perPage">
                    @foreach($table['per_page_choices'] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
                </select>
            </label>
            @if($rows->lastPage() > 1)
                <nav aria-label="pagination">
                    <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rows->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                    <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rows->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
                </nav>
            @endif
        </div>
        {{ $foot ?? '' }}
    </x-slot:foot>

    <x-slot:windows>
        @include('smart-search.conditions-panel', ['want' => false, 'cities' => $bar['cities'], 'chosen' => $bar['chosen_cities'], 'source' => $bar['id'], 'filterBar' => $bar['filter_bar'], 'clearable' => $chips !== [], 'total' => $found ?? $total])

        {{-- The saved views of this list: open, save, rename, share, make the default, delete. --}}
        <div class="hc-modal-root" x-show="savedOpen" x-cloak x-on:keydown.escape.window="savedOpen = false">
            <div class="hc-overlay" x-on:click="savedOpen = false" aria-hidden="true"></div>
            <section class="hc-modal hc-ss-save" role="dialog" aria-modal="true" aria-label="{{ __('hc.views_mine') }}" x-trap.noscroll="savedOpen" data-save-dialog>
                <header>
                    <h2>{{ __('hc.views_mine') }}</h2>
                    <button type="button" class="hc-icon-btn" x-on:click="savedOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
                </header>
                <div class="hc-ss-save-body">
                    @if($views['list'] !== [] || $views['can_save'])<x-hc.filter-bar :bar="$bar['filter_bar']" :views-only="true"/>@endif
                    @unless($views['can_save'])<p class="hc-hint">{{ __('hc.view_nothing_to_save') }}</p>@endunless
                </div>
            </section>
        </div>
    </x-slot:windows>
</x-list.frame>
