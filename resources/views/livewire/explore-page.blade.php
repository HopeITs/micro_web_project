<div>
    {{-- X4 W2: one card for "what data" (source switch), "ask in words" and the ready questions. --}}
    <x-hc.card :flush="true" class="hc-ws-top" style="margin-block-end:16px">
        <div class="hc-ws-sources" role="radiogroup" aria-label="{{ __('explore.dataset') }}">
            @foreach($datasets as $key => $label)
                <button type="button" role="radio" class="hc-ws-source" aria-checked="{{ $source === $key ? 'true' : 'false' }}" wire:click="$set('source', '{{ $key }}')" wire:key="src-{{ $key }}">
                    <x-hc.icon :name="['projects' => 'folder', 'people' => 'users', 'installments' => 'coins', 'family_members' => 'home-heart'][$key] ?? 'table'" :size="17"/>{{ $label }}
                </button>
            @endforeach
            @if($searchSources !== [])
                {{-- X4 W2b part 2: the desktop's search types as further sources, grouped as on the Search page. --}}
                <label @class(['hc-ws-more', 'is-current' => $inSearch])>
                    <x-hc.icon name="layers" :size="17"/>
                    <select wire:change="$set('source', $event.target.value)" aria-label="{{ __('data.more_sources') }}">
                        <option value="" @selected(! $inSearch) disabled>{{ __('data.more_sources') }}</option>
                        @foreach($searchSources as $group => $items)
                            <optgroup label="{{ __('search.groups.'.$group) }}">
                                @foreach($items as $key => $label)
                                    <option value="{{ $key }}" @selected($source === $key)>{{ $label }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
            @endif
        </div>
        {{-- X5.4: folded, so the page opens on the search and the list; the choice stays open while you work. --}}
        <details class="hc-calc hc-ws-help" wire:ignore.self>
            <summary><x-hc.icon name="spark" :size="16"/>{{ __('data.help_title') }}</summary>
            @if (class_exists(\App\Livewire\AskBox::class))
                <div class="hc-ws-ask" wire:key="ask-{{ $source }}">
                    <livewire:ask-box :dataset="$source" mode="report" />
                </div>
            @endif
            @if($axes !== [])
                {{-- X4 W2b: the statistics page's 15 axes, each one click away (same rules as StatisticsService). --}}
                <div class="hc-ws-questions hc-ws-axes">
                    <span class="hc-label">{{ __('data.axes_title') }}</span>
                    <div class="hc-chips" role="group" aria-label="{{ __('data.axes_title') }}">
                        @foreach($axes as $q)
                            <button type="button" class="hc-chip" wire:key="axis-{{ $q['key'] }}" wire:click="openQuestion('{{ $q['key'] }}')" aria-pressed="{{ $rows === $q['rows'] && $show !== 'list' ? 'true' : 'false' }}">{{ __('statistics.axes.'.$q['axis']) }}</button>
                        @endforeach
                    </div>
                </div>
            @endif
            @if($questions !== [])
                <div class="hc-ws-questions">
                    <span class="hc-label">{{ __('explore.questions') }}</span>
                    <div class="hc-chips" role="group" aria-label="{{ __('explore.questions') }}">
                        @foreach($questions as $q)
                            <button type="button" class="hc-chip" wire:key="q-{{ $source }}-{{ $q['key'] }}" wire:click="openQuestion('{{ $q['key'] }}')">{{ __('explore.q.'.$source.'.'.$q['key']) }}</button>
                        @endforeach
                    </div>
                </div>
            @endif
        </details>
    </x-hc.card>

    <x-hc.card :flush="true" style="margin-block-end:16px">
        {{-- X5.4: the search box and the city chips of the former projects list, for every source. --}}
        <div class="hc-toolbar hc-list-bar">
            <div class="hc-field grow">
                <label class="sr-only" for="q">{{ __('hc.search') }}</label>
                {{-- A column pasted from Excel arrives as lines and an input drops line breaks, so they become commas (OR). --}}
                <div class="hc-search-input" x-data>
                    <x-hc.icon name="search" :size="18"/>
                    <input id="q" class="hc-input" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ $source === 'projects' ? __('hc.search_placeholder') : __('data.search_any') }}" title="{{ __('hc.search_multi_hint') }}" autocomplete="off"
                           x-on:paste="const t = ($event.clipboardData || window.clipboardData).getData('text'); if (/[\r\n]/.test(t)) { $event.preventDefault(); $el.setRangeText(t.split(/[\r\n]+/).map(s => s.trim()).filter(Boolean).join(', '), $el.selectionStart, $el.selectionEnd, 'end'); $el.dispatchEvent(new Event('input', { bubbles: true })); }">
                </div>
            </div>
            @if($cityChips !== [])
                <div class="hc-chips hc-city-chips" role="group" aria-label="{{ __('hc.cities') }}">
                    @foreach($cityChips as $id => $label)
                        <button type="button" class="hc-chip" wire:key="city-{{ $source }}-{{ $id }}" wire:click="toggleCity({{ (int) $id }})" aria-pressed="{{ in_array((string) $id, $chosenCities, true) ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
        </div>
        <x-hc.filter-bar :bar="$filterBar"/>
        <div class="hc-toolbar" style="align-items:center">
            <div class="hc-chips" role="group" aria-label="{{ __('explore.views') }}">
                @foreach(['list', 'pivot', 'chart'] as $v)
                    <button type="button" class="hc-chip" wire:click="setShow('{{ $v }}')" aria-pressed="{{ $show === $v ? 'true' : 'false' }}">{{ __('explore.view_'.$v) }}</button>
                @endforeach
            </div>
            @if($filterBar['chips'] !== [] || $search !== '')
                <x-hc.button variant="ghost" size="sm" icon="x" wire:click="clearAll" style="margin-inline-start:auto">{{ __('hc.clear') }}</x-hc.button>
            @endif
        </div>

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

        {{-- X5.5: every download of the source on screen, where the search is (there is no separate Downloads tab). --}}
        @if($downloads['seen'] || $downloads['all'] || $downloads['forms'])
            <div class="hc-downbar" role="group" aria-label="{{ __('data.download_title') }}">
                <span class="hc-downbar-title"><x-hc.icon name="download" :size="16"/>{{ __('data.download_title') }}</span>
                @if($downloads['seen'])
                    {{-- A block, not the inline form: Blade would join an inline one to the @endphp further down. --}}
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
                <p class="hc-hint">{{ __('data.download_note') }}</p>
            </div>
        @endif
    </x-hc.card>

    {{-- X4: projects show their three counting units; the other sources their count and money totals per currency (never added across currencies). --}}
    @if($reach !== null)
        <x-hc.reach :reach="$reach" style="margin-block-end:16px"/>
        <div class="hc-counts hc-counts-path" role="group" aria-label="{{ __('hc.path_title') }}" style="margin-block-end:16px">
            @foreach($stageTiles as $tile)
                <x-hc.count-tile wire:key="stage-{{ $tile['key'] }}" :count="$tile['count']" :label="__('hc.path_group_'.$tile['key'])" :tone="\App\Support\ProjectStatus::groupTone($tile['key'])" :active="$tile['active']" wire:click="toggleStage('{{ $tile['key'] }}')"/>
            @endforeach
        </div>
    @else
        <div class="hc-counts hc-counts-kpi" role="group" aria-label="{{ __('explore.kpis') }}" style="margin-block-end:16px">
            <x-hc.count-tile :count="$kpis['count']" :label="__('explore.kpi_count')" tone="info" style="cursor:default"/>
            @foreach($kpis['money'] as $m)
                <x-hc.count-tile :count="number_format($m['total'], 2)" :label="$m['label'].' · '.$m['currency']" style="cursor:default"/>
            @endforeach
        </div>
    @endif

    @if($error)
        <x-hc.alert type="warning" style="margin-block-end:16px">{{ $error }}</x-hc.alert>
    @endif

    {{-- X4 W2: how the numbers below are made, in plain words (source, cities, every condition, grouping, formula, what is never dropped). --}}
    <details class="hc-calc" style="margin-block-end:16px" wire:ignore.self>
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

    @if($show === 'list')
        <x-hc.card :flush="true">
            <div class="hc-toolbar" style="align-items:center">
                <x-hc.column-picker :picker="$columnPicker" :export="false"/>
                <span class="muted" style="margin-inline-start:auto" aria-live="polite">{{ __('hc.results', ['count' => number_format($rowsPage->total())]) }}</span>
            </div>
            <div class="hc-table-wrap" wire:loading.class="opacity-60">
                @if($rowsPage->isEmpty())
                    <x-hc.empty :title="__('hc.no_results')">{{ __('hc.no_results_hint') }}</x-hc.empty>
                @else
                    <x-hc.data-table :rows="$rowsPage" :table="$table"/>
                @endif
            </div>
            @if($rowsPage->total() > $table['per_page_choices'][0] || $rowsPage->lastPage() > 1)
                <div class="hc-pagination">
                    <span>{{ __('hc.page', ['page' => $rowsPage->currentPage(), 'pages' => $rowsPage->lastPage()]) }}</span>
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
    @else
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
            <div class="hc-toolbar" style="padding-inline:0;border:0;align-items:center">
                @if($show === 'chart')
                    <div class="hc-chips" role="group" aria-label="{{ __('report_builder.chart_type') }}">
                        @foreach(['bar', 'line', 'pie'] as $type)
                            <button type="button" class="hc-chip" wire:click="setChart('{{ $type }}')" aria-pressed="{{ $chart === $type ? 'true' : 'false' }}">{{ __('report_builder.chart_'.$type) }}</button>
                        @endforeach
                    </div>
                @endif
            </div>
            @if($result->byCurrency())
                <x-hc.alert type="info" style="margin-block-end:16px">{{ __('report_builder.currency_note') }}</x-hc.alert>
            @endif
            @if($show === 'pivot')
                <p class="hc-hint" style="margin-block-end:12px">{{ __('explore.drill_hint') }}</p>
            @endif

            @foreach($pivots as $i => $pivot)
                @php($cur = $pivot['currency'] !== null ? json_encode($pivot['currency']) : 'null')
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
                                                    @php($v = $row['cells'][$col['key']] ?? null)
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
</div>
