{{--
    X17.2 (Stitch 4, 9, 11): a list screen of the data sources, drawn with the shared list pieces (resources/views/components/list; the
    contract is at the top of its frame). Top to bottom: the sentence of the conditions with the count and the page's buttons; the switch
    «قائمة / إحصاء ورسم», the condition chips, the small search and the columns; the state tabs with the table; the totals and the pages.
    The conditions panel stays closed until a chip, a tab of the phone or «+ شرط» opens it.
    X6.4: this page only searches, filters and downloads; statistics are the workbench, opened by the switch with the same state (X16).
--}}
@php
    $chips = $list['chips'];
    $canDownload = $downloads['seen'] || $downloads['all'] || $downloads['forms'];
    $canExcel = $downloads['seen'] === 'list';
    $total = $rowsPage->total();
    $mix = route('explore.index', array_filter(['locale' => app()->getLocale(), 'ds' => 'all', 'g' => $source, 'sf' => $chosenCities !== [] ? ['city' => array_values($chosenCities)] : null]));
    $inSection = \App\Support\Sections::has($section);
    // The same three actions for the picked rows; each only for who may do it on the whole list.
    $pickedActions = array_values(array_filter([
        $canExcel ? ['key' => 'excel', 'icon' => 'download', 'label' => __('lists.excel_picked'), 'short' => __('lists.excel'), 'click' => "exportTable('xlsx')"] : null,
        $reportMenu !== null ? ['key' => 'report', 'icon' => 'file', 'label' => __('lists.add_picked'), 'short' => __('lists.to_report'), 'click' => 'addToBasket'] : null,
        ['key' => 'stat', 'icon' => 'chart', 'label' => __('lists.stat_picked'), 'short' => __('lists.stat'), 'click' => 'toSummary'],
    ]));
    $orders = array_filter($table['columns'], fn ($c) => $c['sortable']);
    $orderKind = fn ($field) => $field->hasOptions() ? 'list' : (in_array($field->type, ['number', 'money'], true) ? 'number' : $field->type);
    $paste = "const t = (\$event.clipboardData || window.clipboardData).getData('text'); if (/[\\r\\n]/.test(t)) { \$event.preventDefault(); \$el.setRangeText(t.split(/[\\r\\n]+/).map(s => s.trim()).filter(Boolean).join(', '), \$el.selectionStart, \$el.selectionEnd, 'end'); \$el.dispatchEvent(new Event('input', { bubbles: true })); }";
@endphp
<x-list.frame :total="$total">
    <x-slot:head>
        @if(! $inSection)
            <div class="hc-l-want" data-want="top"><span>{{ __('lists.want') }}</span> @include('explore.partials.sources', ['pages' => $list['pages']])</div>
        @endif
        <x-list.title :title="$list['title']" :count="$list['count']">
            <div class="hc-l-acts" role="group" aria-label="{{ __('lists.actions') }}">
                @if($canAddRequest)
                    <x-hc.button size="sm" icon="plus" :href="route('applications.create', ['locale' => app()->getLocale()])" data-new-request><span>{{ __('hc.nav_new_application') }}</span></x-hc.button>
                @endif
                @if($canAddPerson)
                    <x-hc.button size="sm" icon="users" :href="route('people.create', ['locale' => app()->getLocale()])" data-new-person><span>{{ __('people.new') }}</span></x-hc.button>
                @endif
                <div class="hc-l-own hc-l-desk" x-show="n() === 0">
                    @if($reportMenu !== null)
                        <button type="button" class="hc-l-btn" wire:click="addToBasket" wire:loading.attr="disabled" wire:target="addToBasket" title="{{ __('data.add_to_report_hint') }}" data-add-report data-add-basket><x-hc.icon name="file" :size="18"/>{{ __('lists.add_to_report') }}</button>
                        @if($reportMenu['target'] !== null)
                            <button type="button" class="hc-l-btn" wire:click="addToReport({{ $reportMenu['target']['id'] }})" data-add-target>{{ __('data.add_to_target', ['name' => $reportMenu['target']['name']]) }}</button>
                        @endif
                    @endif
                    @if($canExcel)
                        <button type="button" class="hc-l-btn" wire:click="exportTable('xlsx')" wire:loading.attr="disabled" wire:target="exportTable" title="{{ __('data.download_seen') }}" data-export="list"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>
                    @endif
                    <button type="button" class="hc-l-btn" x-on:click="saveOpen = true" aria-haspopup="dialog" data-open="save"><x-hc.icon name="pin" :size="18"/>{{ __('lists.save') }}</button>
                </div>
                <div class="hc-l-more" x-show="n() === 0" x-on:click.outside="moreOpen = false" x-on:keydown.escape.stop="moreOpen = false; $refs.more.focus()">
                    <button type="button" class="hc-l-btn is-icon" x-ref="more" x-on:click="moreOpen = ! moreOpen" aria-haspopup="menu" :aria-expanded="moreOpen ? 'true' : 'false'" aria-label="{{ __('lists.more_actions') }}" title="{{ __('lists.more_actions') }}" data-open="more"><span aria-hidden="true">⋮</span></button>
                    <div class="hc-l-menu is-more" x-show="moreOpen" x-cloak role="menu" x-on:click="moreOpen = false">
                        <button type="button" role="menuitem" class="hc-l-phone" x-on:click="selecting = true" data-select-rows><x-hc.icon name="check" :size="18"/>{{ __('lists.select') }}</button>
                        @if($canExcel)
                            <button type="button" role="menuitem" class="hc-l-phone" wire:click="exportTable('xlsx')"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>
                        @endif
                        @if($reportMenu !== null)
                            <button type="button" role="menuitem" class="hc-l-phone" wire:click="addToBasket"><x-hc.icon name="file" :size="18"/>{{ __('lists.add_to_report') }}</button>
                        @endif
                        <button type="button" role="menuitem" class="hc-l-phone" x-on:click="saveOpen = true"><x-hc.icon name="pin" :size="18"/>{{ __('lists.save') }}</button>
                        <button type="button" role="menuitem" class="hc-l-phone" x-on:click="setTimeout(() => $root.querySelector('.hc-column-picker > button').click())"><x-hc.icon name="table" :size="18"/>{{ __('lists.columns') }}</button>
                        <button type="button" role="menuitem" x-on:click="savedOpen = true" aria-haspopup="dialog" data-open="saved"><x-hc.icon name="layers" :size="18"/>{{ __('lists.saved') }}</button>
                        @if($canDownload)
                            <button type="button" role="menuitem" x-on:click="downloadOpen = true" aria-haspopup="dialog" data-open="download"><x-hc.icon name="download" :size="18"/>{{ __('lists.other_downloads') }}</button>
                        @endif
                        @if(($reportMenu['basket'] ?? 0) > 0)
                            <a role="menuitem" href="{{ route('reports.basket', ['locale' => app()->getLocale()]) }}" data-basket-link><x-hc.icon name="file" :size="18"/>{{ __('basket.mine') }}: <strong>{{ $reportMenu['basket'] }}</strong></a>
                        @endif
                    </div>
                </div>
            </div>
        </x-list.title>

        @if($list['funded'] !== null)
            <p class="hc-l-explain" x-data="{ seen: false, init() { try { this.seen = localStorage.getItem('hc.funded-explained') === '1' } catch (_) {} } }" x-show="! seen" data-funded-explain>
                <span>{{ __('smart.funded_explain') }}</span>
                <button type="button" class="hc-l-link" wire:click="fundedStateOnly({{ $list['funded'] === 'all' ? 'true' : 'false' }})" data-funded-toggle>{{ $list['funded'] === 'all' ? __('smart.funded_state_only') : __('smart.funded_all') }}</button>
                <button type="button" class="hc-l-link" x-on:click="seen = true; try { localStorage.setItem('hc.funded-explained', '1') } catch (_) {}">{{ __('smart.got_it') }}</button>
            </p>
        @endif

        <x-list.conditions :chips="$chips">
            <x-slot:lead>@include('smart-search.switch', ['current' => 'records'])</x-slot:lead>
            <x-slot:sort>
                <label class="hc-l-btn hc-l-order hc-l-phone"><span aria-hidden="true">⇅</span><span class="sr-only">{{ __('lists.sort') }}</span>
                    <select wire:change="sortTo($event.target.value)" wire:key="order-{{ $source }}-{{ $table['columns'][0]['key'] }}">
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
                    <label class="sr-only" for="q">{{ __('lists.search_here') }}</label>
                    <input id="q" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('lists.search_here') }}" title="{{ $canAsk ? __('lists.search_hint') : __('hc.search_multi_hint') }}" maxlength="1000" autocomplete="off" x-on:paste="{{ $paste }}" data-ask="search">
                </form>
            </x-slot:search>
            <x-slot:tail><x-hc.column-picker :picker="$columnPicker" :export="false"/></x-slot:tail>
        </x-list.conditions>

        @if($list['read'] !== '')<p class="hc-l-note" role="status" data-ask-read>{{ __('lists.read_as') }} {{ $list['read'] }}</p>@endif
        @if($askNote !== '')<p class="hc-l-note" role="status" data-ask-note>{{ $askNote }}</p>@endif
        @if($error)<x-hc.alert type="warning">{{ $error }}</x-hc.alert>@endif
        <p class="hc-l-note" role="status" aria-live="polite" x-data="{ said: '', t: null }" x-on:basket-added.window="said = $event.detail.text; clearTimeout(t); t = setTimeout(() => said = '', 6000)" x-show="said !== ''" x-cloak>
            <span x-text="said"></span> <a class="hc-l-link" href="{{ route('reports.basket', ['locale' => app()->getLocale()]) }}">{{ __('basket.mine') }}</a>
        </p>
    </x-slot:head>

    @if($source === 'projects' || $projectTabs !== [])
        <x-slot:tabs>
            @if($source === 'projects')
                {{-- The numbers follow every condition except the state itself; a state with no project is left out, the chosen one never. --}}
                <button type="button" class="hc-l-tab" wire:key="stage-all" wire:click="removeFilter('state')" aria-pressed="{{ isset($this->filters['state']) ? 'false' : 'true' }}">{{ __('data.stage_all') }} <b>{{ number_format($stageTotal) }}</b></button>
                @foreach($stageTiles as $tile)
                    @continue($tile['count'] === 0 && ! $tile['active'])
                    <button type="button" class="hc-l-tab" wire:key="stage-{{ $tile['key'] }}" wire:click="toggleStage('{{ $tile['key'] }}')" aria-pressed="{{ $tile['active'] ? 'true' : 'false' }}" data-stage="{{ $tile['key'] }}">{{ __('hc.path_group_'.$tile['key']) }} <b>{{ number_format($tile['count']) }}</b></button>
                @endforeach
            @else
                <button type="button" class="hc-l-tab" wire:key="has-all" wire:click="selectProjectTab('all')" aria-pressed="{{ isset($this->filters['has_projects']) ? 'false' : 'true' }}">{{ __('data.stage_all') }} <b>{{ number_format(array_sum(array_column($projectTabs, 'count'))) }}</b></button>
                @foreach($projectTabs as $tab)
                    <button type="button" class="hc-l-tab" wire:key="has-{{ $tab['key'] }}" wire:click="selectProjectTab('{{ $tab['key'] }}')" aria-pressed="{{ $tab['active'] ? 'true' : 'false' }}" data-project-tab="{{ $tab['key'] }}">{{ __('people.'.$tab['key'].'_projects') }} <b>{{ number_format($tab['count']) }}</b></button>
                @endforeach
            @endif
        </x-slot:tabs>
    @endif

    <x-list.selection-bar :actions="$pickedActions"/>
    {{-- The table stays when nothing matches, so the menus of its columns stay in reach. --}}
    <x-list.table :rows="$rowsPage" :table="$table" :filters="$columnFilters" :currency="$list['currency']" :card="$list['card']" :narrowed="$chips !== []"/>

    <x-slot:foot>
        {{-- The totals follow every condition; while rows are picked their own totals stand first. Money is never added across currencies. --}}
        <div class="hc-l-totals" role="group" aria-label="{{ __('lists.totals') }}">
            <p x-show="n() > 0" x-cloak role="status" data-picked><strong>{{ __('lists.picked_totals') }}</strong>
                <template x-for="f in figures ?? []" :key="f.label + f.value"><span><b class="num" x-text="f.value"></b> <span x-text="f.label"></span></span></template></p>
            <p :class="n() > 0 && 'is-small'" data-figures><strong x-show="n() > 0" x-cloak>{{ __('lists.whole_list') }}</strong>
                @foreach($list['figures'] as $f)
                    <span @if($f['hint']) title="{{ $f['hint'] }}" @endif><b class="num" @if($f['key']) data-reach="{{ $f['key'] }}" @endif>{{ $f['value'] }}</b> {{ $f['label'] }}</span>
                @endforeach</p>
        </div>
        <div class="hc-pagination">
            <span aria-live="polite">{{ __('hc.results', ['count' => number_format($total)]) }}@if($rowsPage->lastPage() > 1) · {{ __('hc.page', ['page' => $rowsPage->currentPage(), 'pages' => $rowsPage->lastPage()]) }}@endif</span>
            <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span>
                <select class="hc-select" wire:model.live="perPage">
                    @foreach($table['per_page_choices'] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
                </select>
            </label>
            @if($rowsPage->lastPage() > 1)
                <nav aria-label="pagination">
                    <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rowsPage->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                    <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rowsPage->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
                </nav>
            @endif
        </div>
        {{-- X4 W2: how the numbers are made, in plain words (source, cities, every condition, what is never dropped). --}}
        <details class="hc-calc" wire:ignore.self>
            <summary><x-hc.icon name="info" :size="16"/>{{ __('data.how_calc') }}</summary>
            <dl data-calc>
                <dt>{{ __('data.calc_source') }}</dt><dd>{{ $calc['source'] }}</dd>
                <dt>{{ __('data.calc_cities') }}</dt><dd>{{ $calc['cities'] !== '' ? $calc['cities'] : '—' }}</dd>
                <dt>{{ __('data.calc_filters') }}</dt>
                <dd>@if($calc['filters'] === []){{ __('data.calc_no_filters') }}@else<ul>@foreach($calc['filters'] as $f)<li>{{ $f }}</li>@endforeach</ul>@endif</dd>
                <dt>{{ __('data.calc_view') }}</dt><dd>{{ $calc['view'] }}</dd>
                @foreach($calc['notes'] as $note)<dt aria-hidden="true">·</dt><dd>{{ $note }}</dd>@endforeach
            </dl>
        </details>
    </x-slot:foot>

    <x-slot:windows>
        {{-- The conditions, closed until asked for: what to see, the cities, the filters and the AND / OR builder. The focus returns to what opened it. --}}
        <div class="hc-drawer-root" x-show="panelOpen" x-cloak x-on:keydown.escape.window="panelOpen = false" data-conditions-panel>
            <div class="hc-overlay" x-on:click="panelOpen = false" aria-hidden="true"></div>
            <section class="hc-drawer" role="dialog" aria-modal="true" aria-label="{{ __('lists.conditions') }}" x-trap.noscroll="panelOpen">
                <header>
                    <h2>{{ __('lists.conditions') }}</h2>
                    <button type="button" class="hc-icon-btn" x-on:click="panelOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
                </header>
                <div class="hc-drawer-body">
                    <div class="hc-l-panel">
                        @if($inSection)
                            <div class="hc-l-want" data-want="panel"><span>{{ __('lists.want') }}</span> @include('explore.partials.sources', ['pages' => $list['pages']])</div>
                        @endif
                        <form class="hc-l-search hc-l-phone" role="search" x-on:submit.prevent="$wire.askSearch(); panelOpen = false">
                            <x-hc.icon name="search" :size="18"/>
                            <label class="sr-only" for="q-panel">{{ __('lists.search_here') }}</label>
                            <input id="q-panel" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('lists.search_here') }}" maxlength="1000" autocomplete="off">
                        </form>
                        @if(count($cityChips) > 1)
                            <fieldset class="hc-l-cities" data-cities>
                                <legend>{{ __('hc.cities') }}</legend>
                                @foreach($cityChips as $id => $label)
                                    <label class="hc-city-check" wire:key="city-{{ $source }}-{{ $id }}">
                                        <input type="checkbox" @checked(in_array((string) $id, $chosenCities, true)) wire:click="toggleCity({{ (int) $id }})"> <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </fieldset>
                        @endif
                    </div>
                    <x-hc.filter-bar :bar="[...$filterBar, 'ask' => null, 'views' => null]"/>
                    @include('livewire.partials.pivot-conditions')
                </div>
                <footer>
                    <x-hc.button x-on:click="panelOpen = false">{{ __('data.show_results', ['count' => number_format($total)]) }}</x-hc.button>
                    @if($chips !== [])
                        <x-hc.button variant="ghost" wire:click="clearFilters">{{ __('lists.clear_all') }}</x-hc.button>
                    @endif
                </footer>
            </section>
        </div>

        @include('smart-search.windows')
        {{-- X5.5: every download of the source on screen, in one dialog. --}}
        @if($canDownload)
            <div class="hc-modal-root" x-show="downloadOpen" x-cloak x-on:keydown.escape.window="downloadOpen = false">
                <div class="hc-overlay" x-on:click="downloadOpen = false" aria-hidden="true"></div>
                <section class="hc-modal" role="dialog" aria-modal="true" aria-label="{{ __('data.download_title') }}" x-trap.noscroll="downloadOpen">
                    <header>
                        <h2>{{ __('data.download_title') }}</h2>
                        <button type="button" class="hc-icon-btn" x-on:click="downloadOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
                    </header>
                    <div class="hc-downbar">
                        @if($downloads['seen'])
                            <div class="hc-downbar-item" data-download="seen" wire:key="down-seen-{{ $source }}">
                                <span>{{ __('data.download_seen') }}@if($downloads['seen_rows'] !== null) <small>{{ __('data.rows', ['count' => number_format($downloads['seen_rows'])]) }}</small>@endif</span>
                                <div class="hc-export" role="group" aria-label="{{ __('data.download_seen') }}">
                                    <x-hc.button variant="secondary" size="sm" wire:click="exportTable('xlsx')">{{ __('hc.export_xlsx') }}</x-hc.button>
                                    <x-hc.button variant="secondary" size="sm" wire:click="exportTable('csv')">{{ __('hc.export_csv') }}</x-hc.button>
                                </div>
                            </div>
                        @endif
                        @if($downloads['all'])
                            <div class="hc-downbar-item" data-download="all" wire:key="down-all-{{ $source }}">
                                <span>{{ __('data.download_all') }} <small>{{ __('data.rows', ['count' => number_format($downloads['all']['rows'])]) }}</small></span>
                                @if($downloads['all']['extract'])
                                    <form class="hc-export" method="POST" action="{{ route('data.download', ['locale' => app()->getLocale(), 'extract' => $downloads['all']['extract']]) }}">
                                        @csrf
                                        <x-hc.button type="submit" name="format" value="xlsx" variant="secondary" size="sm">{{ __('hc.export_xlsx') }}</x-hc.button>
                                        <x-hc.button type="submit" name="format" value="csv" variant="secondary" size="sm">{{ __('hc.export_csv') }}</x-hc.button>
                                    </form>
                                @else
                                    <div class="hc-export" role="group" aria-label="{{ __('data.download_all') }}">
                                        <x-hc.button variant="secondary" size="sm" wire:click="exportAll('xlsx')">{{ __('hc.export_xlsx') }}</x-hc.button>
                                        <x-hc.button variant="secondary" size="sm" wire:click="exportAll('csv')">{{ __('hc.export_csv') }}</x-hc.button>
                                    </div>
                                @endif
                            </div>
                        @endif
                        @if($downloads['forms'])
                            <div class="hc-downbar-item" data-download="forms" wire:key="down-forms">
                                <span title="{{ __('data.extract_hint.applications') }}">{{ __('data.extract.applications') }}</span>
                                <form class="hc-export" method="POST" action="{{ route('data.download', ['locale' => app()->getLocale(), 'extract' => 'applications']) }}">
                                    @csrf
                                    <x-hc.button type="submit" name="format" value="xlsx" variant="secondary" size="sm">{{ __('hc.export_xlsx') }}</x-hc.button>
                                    <x-hc.button type="submit" name="format" value="csv" variant="secondary" size="sm">{{ __('hc.export_csv') }}</x-hc.button>
                                </form>
                            </div>
                        @endif
                        {{-- X5.6: any mix of the groups, on the "All data" page, with this source and these cities already chosen. --}}
                        <div class="hc-downbar-item" data-download="mix">
                            <span>{{ __('data.download_mix') }}</span>
                            <x-hc.button variant="secondary" size="sm" :href="$mix">{{ __('data.download_mix_button') }}</x-hc.button>
                        </div>
                        <p class="hc-hint">{{ __('data.download_note') }}</p>
                    </div>
                </section>
            </div>
        @endif
    </x-slot:windows>
</x-list.frame>
