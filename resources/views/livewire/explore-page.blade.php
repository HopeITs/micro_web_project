{{--
    X6.1 (approved 30 Nov 2026): the "Data" page is one table. Head: the source as the title, the counts, "Report" and "Download".
    Then the application path as tabs, one box that searches and takes questions, the cities, the side panel of filters and the columns;
    every applied filter is a chip, and each column filters under its header. The pivot and the chart are under "Report" (X6.3 moves them).
--}}
@php
    $chips = $filterBar['chips'];
    $canDownload = $downloads['seen'] || $downloads['all'] || $downloads['forms'];
    $total = $show === 'list' ? $rowsPage->total() : (int) $kpis['count'];
    $mix = route('explore.index', array_filter(['locale' => app()->getLocale(), 'ds' => 'all', 'g' => $source, 'sf' => $chosenCities !== [] ? ['city' => array_values($chosenCities)] : null]));
@endphp
<div class="hc-data" x-data="{ filtersOpen: false, downloadOpen: false }">
    <div class="hc-data-head">
        @include('explore.partials.sources')

        {{-- X4/X6.2: projects show their count, with the three counting units of these results behind it (the overall ones are on the
             home page); the other sources show their count and money totals per currency (never added across currencies). --}}
        @if($reach !== null)
            <details class="hc-results" x-data @click.outside="$el.open = false" @keydown.escape="$el.open = false">
                <summary><strong>{{ number_format($reach['projects']) }}</strong> <span>{{ __('hc.reach_projects') }}</span><span class="hc-results-more"><x-hc.icon name="info" :size="15"/>{{ __('data.reach_more') }}</span></summary>
                <div class="hc-results-panel"><x-hc.reach :reach="$reach"/></div>
            </details>
        @else
            <p class="hc-data-totals" role="group" aria-label="{{ __('explore.kpis') }}">
                <span><strong>{{ number_format((int) $kpis['count']) }}</strong> {{ __('explore.kpi_count') }}</span>
                @foreach($kpis['money'] as $m)
                    <span><strong>{{ number_format($m['total'], 2) }}</strong> {{ $m['label'] }} · {{ $m['currency'] }}</span>
                @endforeach
            </p>
        @endif

        <div class="hc-data-actions">
            @if($show !== 'list')
                <x-hc.button variant="secondary" size="sm" icon="table" wire:click="setShow('list')" title="{{ __('data.back_to_table') }}"><span class="hc-act-text">{{ __('data.back_to_table') }}</span></x-hc.button>
            @endif
            <div class="hc-filter-add" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.stop="open = false">
                <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="menu">
                    <x-hc.icon name="chart" :size="16"/><span class="hc-act-text">{{ __('data.report_menu') }}</span> <span aria-hidden="true">▾</span>
                </button>
                <div class="hc-dropdown hc-report-menu" x-show="open" x-cloak>
                    <button type="button" wire:click="setShow('pivot')" @click="open = false" aria-pressed="{{ $show === 'pivot' ? 'true' : 'false' }}"><x-hc.icon name="table" :size="16"/>{{ __('data.report_pivot') }}</button>
                    <button type="button" wire:click="setShow('chart')" @click="open = false" aria-pressed="{{ $show === 'chart' ? 'true' : 'false' }}"><x-hc.icon name="chart" :size="16"/>{{ __('data.report_chart') }}</button>
                    {{-- X6.3 R3: the Reports page (paged reports to save, share, print and download). --}}
                    <a href="{{ route('reports.documents', ['locale' => app()->getLocale()]) }}" data-reports-page><x-hc.icon name="file" :size="16"/>{{ __('data.report_pages') }}</a>
                    @if($axes !== [])
                        {{-- X4 W2b: the statistics page's 15 axes, each one click away (same rules as StatisticsService). --}}
                        <div class="hc-report-group">
                            <span class="hc-label">{{ __('data.axes_title') }}</span>
                            <div class="hc-chips" role="group" aria-label="{{ __('data.axes_title') }}">
                                @foreach($axes as $q)
                                    <button type="button" class="hc-chip" wire:key="axis-{{ $q['key'] }}" wire:click="openQuestion('{{ $q['key'] }}')" @click="open = false" aria-pressed="{{ $rows === $q['rows'] && $show !== 'list' ? 'true' : 'false' }}">{{ __('statistics.axes.'.$q['axis']) }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                    @if($questions !== [])
                        <div class="hc-report-group">
                            <span class="hc-label">{{ __('explore.questions') }}</span>
                            <div class="hc-chips" role="group" aria-label="{{ __('explore.questions') }}">
                                @foreach($questions as $q)
                                    <button type="button" class="hc-chip" wire:key="q-{{ $source }}-{{ $q['key'] }}" wire:click="openQuestion('{{ $q['key'] }}')" @click="open = false">{{ __('explore.q.'.$source.'.'.$q['key']) }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            </div>
            @if($canDownload)
                <x-hc.button size="sm" icon="download" x-on:click="downloadOpen = true" aria-haspopup="dialog" data-open="download" title="{{ __('data.download_button') }}"><span class="hc-act-text">{{ __('data.download_button') }}</span></x-hc.button>
            @endif
        </div>
    </div>

    <x-hc.card :flush="true" class="hc-data-card">
        @if($source === 'projects')
            {{-- The application path as tabs: the numbers follow every filter except the state itself. --}}
            <div class="hc-stage-tabs" role="group" aria-label="{{ __('hc.path_title') }}">
                <button type="button" class="hc-stage-tab" wire:key="stage-all" wire:click="removeFilter('state')" aria-pressed="{{ isset($this->filters['state']) ? 'false' : 'true' }}">
                    {{ __('data.stage_all') }} <b>{{ number_format($stageTotal) }}</b>
                </button>
                @foreach($stageTiles as $tile)
                    <button type="button" class="hc-stage-tab" wire:key="stage-{{ $tile['key'] }}" wire:click="toggleStage('{{ $tile['key'] }}')" aria-pressed="{{ $tile['active'] ? 'true' : 'false' }}" data-stage="{{ $tile['key'] }}">
                        <i class="hc-stage-tab-dot is-{{ \App\Support\ProjectStatus::groupTone($tile['key']) }}" aria-hidden="true"></i>{{ __('hc.path_group_'.$tile['key']) }} <b>{{ number_format($tile['count']) }}</b>
                    </button>
                @endforeach
            </div>
        @endif

        <div class="hc-data-bar">
            <div class="hc-data-search">
                <label class="sr-only" for="q">{{ __('hc.search') }}</label>
                {{-- A column pasted from Excel arrives as lines and an input drops line breaks, so they become commas (OR). --}}
                <div class="hc-search-input" x-data>
                    <x-hc.icon name="search" :size="18"/>
                    <input id="q" class="hc-input" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ $source === 'projects' ? __('data.search_projects_ask') : __('data.search_any_ask') }}" title="{{ __('hc.search_multi_hint') }}" autocomplete="off"
                           x-on:paste="const t = ($event.clipboardData || window.clipboardData).getData('text'); if (/[\r\n]/.test(t)) { $event.preventDefault(); $el.setRangeText(t.split(/[\r\n]+/).map(s => s.trim()).filter(Boolean).join(', '), $el.selectionStart, $el.selectionEnd, 'end'); $el.dispatchEvent(new Event('input', { bubbles: true })); }">
                </div>
                @if($canAsk)
                    <x-hc.button variant="secondary" size="sm" icon="spark" wire:click="askSearch" title="{{ __('data.ask_hint') }}" data-ask="search">{{ __('data.ask_button') }}</x-hc.button>
                @endif
            </div>
            @if(count($cityChips) > 1)
                <div class="hc-filter-add" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.stop="open = false">
                    <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="true" data-open="cities">
                        {{ $chosenCities === [] ? __('data.all_cities') : (count($chosenCities) === 1 ? ($cityChips[$chosenCities[0]] ?? __('data.cities_count', ['count' => 1])) : __('data.cities_count', ['count' => count($chosenCities)])) }} <span aria-hidden="true">▾</span>
                    </button>
                    <div class="hc-dropdown hc-city-menu" x-show="open" x-cloak role="group" aria-label="{{ __('hc.cities') }}">
                        @foreach($cityChips as $id => $label)
                            <label class="hc-city-check" wire:key="city-{{ $source }}-{{ $id }}">
                                <input type="checkbox" @checked(in_array((string) $id, $chosenCities, true)) wire:click="toggleCity({{ (int) $id }})"> <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>
            @endif
            <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" x-on:click="filtersOpen = true" aria-haspopup="dialog" data-open="filters">
                <x-hc.icon name="filter" :size="16"/>{{ __('data.filters_button') }}@if($chips !== []) <b class="hc-count-dot">{{ count($chips) }}</b>@endif
            </button>
            @if($show === 'list')
                <x-hc.column-picker :picker="$columnPicker" :export="false"/>
            @endif
        </div>

        @if($askNote !== '')
            <p class="hc-hint hc-data-note" role="status">{{ $askNote }}</p>
        @endif

        @if($chips !== [] || $search !== '')
            <div class="hc-applied" role="group" aria-label="{{ __('hc.filters') }}">
                @foreach($chips as $chip)
                    <span class="hc-filter-chip" wire:key="applied-{{ $chip['key'] }}">
                        <button type="button" class="hc-filter-chip-main" x-on:click="filtersOpen = true; $wire.openFilter({{ \Illuminate\Support\Js::from($chip['key']) }})">
                            <span class="hc-filter-chip-field">{{ $chip['label'] }}:</span> <span>{{ $chip['summary'] }}</span>
                        </button>
                        <button type="button" class="hc-filter-chip-x" wire:click="removeFilter({{ \Illuminate\Support\Js::from($chip['key']) }})" aria-label="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}" title="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}"><x-hc.icon name="x" :size="14"/></button>
                    </span>
                @endforeach
                <x-hc.button variant="ghost" size="sm" icon="x" wire:click="clearAll">{{ __('hc.clear') }}</x-hc.button>
            </div>
        @endif

        @if($show !== 'list')
            <div class="hc-toolbar" role="group" aria-label="{{ __('report_builder.setup') }}">
                <x-hc.field :label="__('report_builder.rows')" for="ex-rows">
                    <select id="ex-rows" class="hc-select" wire:model.live="rows">
                        @foreach($groupable as $key => $g)<option value="{{ $key }}">{{ $g['label'] }}</option>@endforeach
                    </select>
                </x-hc.field>
                @if($groupable[$rows]['date'] ?? false)
                    <x-hc.field :label="__('report_builder.grain')" for="ex-rg">
                        <select id="ex-rg" class="hc-select" wire:model.live="rowGrain">
                            <option value="year">{{ __('report_builder.grain_year') }}</option><option value="month">{{ __('report_builder.grain_month') }}</option>
                        </select>
                    </x-hc.field>
                @endif
                <x-hc.field :label="__('report_builder.columns')" for="ex-cols">
                    <select id="ex-cols" class="hc-select" wire:model.live="columns">
                        <option value="">{{ __('report_builder.no_columns') }}</option>
                        @foreach($groupable as $key => $g)@if($key !== $rows)<option value="{{ $key }}">{{ $g['label'] }}</option>@endif @endforeach
                    </select>
                </x-hc.field>
                @if($columns !== '' && ($groupable[$columns]['date'] ?? false))
                    <x-hc.field :label="__('report_builder.grain')" for="ex-cg">
                        <select id="ex-cg" class="hc-select" wire:model.live="columnGrain">
                            <option value="year">{{ __('report_builder.grain_year') }}</option><option value="month">{{ __('report_builder.grain_month') }}</option>
                        </select>
                    </x-hc.field>
                @endif
                <x-hc.field :label="__('report_builder.measure')" for="ex-measure">
                    <select id="ex-measure" class="hc-select" wire:model.live="measure">
                        @foreach($measureTypes as $type)<option value="{{ $type }}">{{ __('report_builder.measure_'.$type) }}</option>@endforeach
                    </select>
                </x-hc.field>
                <x-hc.field :label="__('statistics.sort')" for="ex-order">
                    <select id="ex-order" class="hc-select" wire:model.live="order">
                        @foreach(\App\Services\Reports\ReportResult::ORDERS as $o)<option value="{{ $o }}">{{ __('statistics.sorts.'.$o) }}</option>@endforeach
                    </select>
                </x-hc.field>
                <x-hc.field :label="__('statistics.top')" for="ex-top">
                    <select id="ex-top" class="hc-select" wire:model.live="top">
                        @foreach(\App\Services\Reports\ReportResult::TOPS as $n)<option value="{{ $n }}">{{ $n === 0 ? __('report_builder.all_rows') : __('statistics.top_n', ['count' => $n]) }}</option>@endforeach
                    </select>
                </x-hc.field>
                @if(in_array($measure, \App\Support\Datasets\ReportSpec::FIELD_MEASURES, true))
                    <x-hc.field :label="__('report_builder.measure_field')" for="ex-mf">
                        <select id="ex-mf" class="hc-select" wire:model.live="measureField">
                            @foreach($measurable as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                    </x-hc.field>
                @endif
            </div>
        @endif

        @if($error)
            <x-hc.alert type="warning" class="hc-data-error">{{ $error }}</x-hc.alert>
        @endif

        @if($show === 'list')
            {{-- The table stays when nothing matches, so the filters under its headers stay in reach. --}}
            <div class="hc-table-wrap" wire:loading.class="opacity-60">
                <x-hc.data-table :rows="$rowsPage" :table="$table" :filters="$columnFilters"/>
            </div>
            <div class="hc-pagination">
                <span aria-live="polite">{{ __('hc.results', ['count' => number_format($rowsPage->total())]) }}@if($rowsPage->lastPage() > 1) · {{ __('hc.page', ['page' => $rowsPage->currentPage(), 'pages' => $rowsPage->lastPage()]) }}@endif</span>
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
        @endif
    </x-hc.card>

    {{-- X4 W2: how the numbers are made, in plain words (source, cities, every condition, grouping, formula, what is never dropped). --}}
    <details class="hc-calc" wire:ignore.self>
        <summary><x-hc.icon name="info" :size="16"/>{{ __('data.how_calc') }}</summary>
        <dl data-calc>
            <dt>{{ __('data.calc_source') }}</dt><dd>{{ $calc['source'] }}</dd>
            <dt>{{ __('data.calc_cities') }}</dt><dd>{{ $calc['cities'] !== '' ? $calc['cities'] : '—' }}</dd>
            <dt>{{ __('data.calc_filters') }}</dt>
            <dd>@if($calc['filters'] === []){{ __('data.calc_no_filters') }}@else<ul>@foreach($calc['filters'] as $f)<li>{{ $f }}</li>@endforeach</ul>@endif</dd>
            <dt>{{ __('data.calc_view') }}</dt><dd>{{ $calc['view'] }}</dd>
            @if($calc['measure'])<dt>{{ __('data.calc_measure') }}</dt><dd>{{ $calc['measure'] }}</dd>@endif
            @foreach($calc['notes'] as $note)<dt aria-hidden="true">·</dt><dd>{{ $note }}</dd>@endforeach
        </dl>
    </details>

    @if($show !== 'list')
        @php
            $format = function (?float $v) use ($result) {
                if ($v === null) {
                    return '—';
                }
                if ($result->isPercent()) {
                    return number_format($v, 1).'%';
                }

                return number_format($v, $result->isMoney() || fmod($v, 1.0) !== 0.0 ? 2 : 0);
            };
        @endphp
        @if($result === null || $result->isEmpty())
            <x-hc.empty :title="__('report_builder.no_data')" icon="chart">{{ __('report_builder.no_data_hint') }}</x-hc.empty>
        @else
            @if($show === 'chart')
                <div class="hc-chips hc-chart-types" role="group" aria-label="{{ __('report_builder.chart_type') }}">
                    @foreach(['bar', 'line', 'pie'] as $type)
                        <button type="button" class="hc-chip" wire:click="setChart('{{ $type }}')" aria-pressed="{{ $chart === $type ? 'true' : 'false' }}">{{ __('report_builder.chart_'.$type) }}</button>
                    @endforeach
                </div>
            @endif
            @if($result->byCurrency())
                <x-hc.alert type="info" style="margin-block-end:16px">{{ __('report_builder.currency_note') }}</x-hc.alert>
            @endif
            @if($show === 'pivot')
                <p class="hc-hint" style="margin-block-end:12px">{{ __('explore.drill_hint') }}</p>
            @endif

            @foreach($pivots as $i => $pivot)
                @php $cur = $pivot['currency'] !== null ? json_encode($pivot['currency']) : 'null'; @endphp
                <x-hc.card :title="$pivot['currency'] !== null ? __('report_builder.in_currency', ['currency' => $pivot['currency']]) : $result->measureLabel()" :subtitle="$pivot['currency'] !== null ? $result->measureLabel() : null" wire:key="slice-{{ $show }}-{{ $i }}" style="margin-block-end:16px">
                    @if($show === 'chart')
                        <x-hc.chart :type="$chart" :labels="$charts[$i]['labels']" :datasets="$charts[$i]['datasets']" :title="$result->measureLabel().($pivot['currency'] !== null ? ' - '.$pivot['currency'] : '')" :percent="$result->isPercent()"/>
                    @else
                        <div class="hc-table-wrap">
                            <table class="hc-table stack" data-smart="off">
                                <caption class="sr-only">{{ $result->measureLabel() }}{{ $pivot['currency'] !== null ? ' - '.$pivot['currency'] : '' }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ $dataset->field($spec->rows)->label() }}</th>
                                        @if($result->hasColumns)
                                            @foreach($pivot['cols'] as $col)<th scope="col" class="num">{{ $col['label'] }}</th>@endforeach
                                            <th scope="col" class="num">{{ __('report_builder.total') }}</th>
                                        @else
                                            <th scope="col" class="num">{{ $result->measureLabel() }}</th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($pivot['rows'] as $row)
                                        <tr wire:key="row-{{ $i }}-{{ $row['key'] }}">
                                            <th scope="row" data-label="{{ $dataset->field($spec->rows)->label() }}">{{ $row['label'] }}</th>
                                            @if($result->hasColumns)
                                                @foreach($pivot['cols'] as $col)
                                                    @php $v = $row['cells'][$col['key']] ?? null; @endphp
                                                    <td class="num" data-label="{{ $col['label'] }}">@if($v !== null)<button type="button" class="row-link" wire:click='drill({{ json_encode((string) $row['key']) }}, {{ json_encode((string) $col['key']) }}, {{ $cur }})'>{{ $format($v) }}</button>@else{{ $format($v) }}@endif</td>
                                                @endforeach
                                            @endif
                                            <td class="num" data-label="{{ $result->hasColumns ? __('report_builder.total') : $result->measureLabel() }}"><strong><button type="button" class="row-link" wire:click='drill({{ json_encode((string) $row['key']) }}, null, {{ $cur }})'>{{ $format($row['total']) }}</button></strong></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <th scope="row">{{ __('report_builder.total') }}</th>
                                        @if($result->hasColumns)
                                            @foreach($pivot['cols'] as $col)
                                                <td class="num" data-label="{{ $col['label'] }}"><strong><button type="button" class="row-link" wire:click='drill(null, {{ json_encode((string) $col['key']) }}, {{ $cur }})'>{{ $format($pivot['colTotals'][$col['key']] ?? null) }}</button></strong></td>
                                            @endforeach
                                        @endif
                                        <td class="num" data-label="{{ __('report_builder.total') }}"><strong><button type="button" class="row-link" wire:click='drill(null, null, {{ $cur }})'>{{ $format($pivot['grand']) }}</button></strong></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        @if($pivot['truncated'])
                            <p class="hc-hint" style="margin-block-start:8px">{{ __('report_builder.truncated', ['rows' => \App\Services\Reports\ReportQuery::MAX_ROWS, 'cols' => \App\Services\Reports\ReportQuery::MAX_COLUMNS]) }}</p>
                        @endif
                    @endif
                </x-hc.card>
            @endforeach
        @endif
    @endif

    {{-- Every condition and the saved views, in one side panel (the shared filter bar, without its own ask box: the search box asks). --}}
    <div class="hc-drawer-root" x-show="filtersOpen" x-cloak x-on:keydown.escape.window="filtersOpen = false">
        <div class="hc-overlay" x-on:click="filtersOpen = false" aria-hidden="true"></div>
        <section class="hc-drawer" role="dialog" aria-modal="true" aria-label="{{ __('data.filters_title') }}" x-trap.noscroll="filtersOpen">
            <header>
                <h2>{{ __('data.filters_title') }}</h2>
                <button type="button" class="hc-icon-btn" x-on:click="filtersOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
            </header>
            <div class="hc-drawer-body">
                <x-hc.filter-bar :bar="[...$filterBar, 'ask' => null]"/>
            </div>
            <footer>
                <x-hc.button x-on:click="filtersOpen = false">{{ __('data.show_results', ['count' => number_format($total)]) }}</x-hc.button>
                @if($chips !== [] || $search !== '')
                    <x-hc.button variant="ghost" wire:click="clearAll">{{ __('hc.clear') }}</x-hc.button>
                @endif
            </footer>
        </section>
    </div>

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
                        {{-- A block, not the inline form: Blade would join an inline one to a later @endphp. --}}
                        @php
                            $seenAction = $downloads['seen'] === 'list' ? 'exportTable' : 'exportReport';
                        @endphp
                        <div class="hc-downbar-item" data-download="seen" wire:key="down-seen-{{ $source }}-{{ $downloads['seen'] }}">
                            <span>{{ __('data.download_seen') }}@if($downloads['seen_rows'] !== null) <small>{{ __('data.rows', ['count' => number_format($downloads['seen_rows'])]) }}</small>@endif</span>
                            <div class="hc-export" role="group" aria-label="{{ __('data.download_seen') }}">
                                <x-hc.button variant="secondary" size="sm" wire:click="{{ $seenAction }}('xlsx')">{{ __('hc.export_xlsx') }}</x-hc.button>
                                <x-hc.button variant="secondary" size="sm" wire:click="{{ $seenAction }}('csv')">{{ __('hc.export_csv') }}</x-hc.button>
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
</div>
