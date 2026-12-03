{{--
    X6.4 (owner, 3 Dec 2026: "move the reports to a place separate from search and filtering"): the quick summary, first tab of
    Reports. The same component as the data page (App\Livewire\ReportSummary extends ExplorePage): the same source, filters, cities and
    search, carried here by "Turn this result into a report". Here: the carried filters as chips (edited on the data page), the ready
    summaries (the 15 statistics axes and the ready questions), rows / columns / measure, pivot or chart, the saved summaries, the
    summary's download and "Add to a document". A number of the pivot lists its rows on the data page.
--}}
@php
    $chips = $filterBar['chips'];
@endphp
<div class="hc-data hc-summary">
    <div class="hc-data-head">
        @include('explore.partials.sources', ['summary' => true])

        <p class="hc-data-totals" role="group" aria-label="{{ __('explore.kpis') }}">
            <span><strong>{{ number_format((int) $kpis['count']) }}</strong> {{ __('explore.kpi_count') }}</span>
        </p>

        <div class="hc-data-actions">
            <x-hc.button variant="secondary" size="sm" icon="file" wire:click="addToDocument" data-add-document title="{{ __('data.add_to_document_hint') }}"><span class="hc-act-text">{{ __('data.add_to_document') }}</span></x-hc.button>
            @if($canExport)
                <div class="hc-filter-add" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.stop="open = false">
                    <button type="button" class="hc-btn hc-btn-primary hc-btn-sm" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="menu" data-download="summary" title="{{ __('data.download_summary') }}">
                        <x-hc.icon name="download" :size="16"/><span class="hc-act-text">{{ __('data.download_summary') }}</span> <span aria-hidden="true">▾</span>
                    </button>
                    <div class="hc-dropdown hc-filter-menu hc-summary-download" x-show="open" x-cloak role="menu">
                        <button type="button" role="menuitem" wire:click="exportReport('xlsx')" @click="open = false">{{ __('hc.export_xlsx') }}</button>
                        <button type="button" role="menuitem" wire:click="exportReport('csv')" @click="open = false">{{ __('hc.export_csv') }}</button>
                    </div>
                </div>
            @endif
        </div>
    </div>

    <x-hc.card :flush="true" class="hc-data-card">
        {{-- What this summary counts: the filters the data page carried here, read-only; "Edit filters" goes back with the same state. --}}
        <div class="hc-applied" role="group" aria-label="{{ __('data.summary_filters') }}" data-summary-filters>
            <span class="hc-label">{{ __('data.summary_filters') }}</span>
            @forelse($chips as $chip)
                <span class="hc-filter-chip" wire:key="carried-{{ $chip['key'] }}">
                    <span class="hc-filter-chip-main"><span class="hc-filter-chip-field">{{ $chip['label'] }}:</span> <span>{{ $chip['summary'] }}</span></span>
                </span>
            @empty
                @if($search === '')<span class="hc-hint">{{ __('data.summary_no_filters') }}</span>@endif
            @endforelse
            @if($search !== '')
                {{-- The words themselves are not repeated (they may be a name or a national number). --}}
                <span class="hc-filter-chip"><span class="hc-filter-chip-main">{{ __('data.calc_search') }}</span></span>
            @endif
            <x-hc.button variant="ghost" size="sm" icon="filter" wire:click="toData" data-handoff="data">{{ __('data.edit_filters') }}</x-hc.button>
        </div>

        <div class="hc-data-bar hc-summary-bar">
            @if($axes !== [] || $questions !== [])
                {{-- X4 W2b: the statistics page's 15 axes and the ready questions, each one choice away. --}}
                <x-hc.field :label="__('data.ready_summaries')" for="ex-ready">
                    <select id="ex-ready" class="hc-select" wire:key="ready-{{ $source }}-{{ $rows }}-{{ $columns }}-{{ $show }}" x-data x-on:change="if ($el.value) $wire.openQuestion($el.value)" data-ready>
                        <option value="">{{ __('data.ready_choose') }}</option>
                        @if($axes !== [])
                            <optgroup label="{{ __('data.axes_title') }}">
                                @foreach($axes as $q)<option value="{{ $q['key'] }}">{{ __('statistics.axes.'.$q['axis']) }}</option>@endforeach
                            </optgroup>
                        @endif
                        @if($questions !== [])
                            <optgroup label="{{ __('explore.questions') }}">
                                @foreach($questions as $q)<option value="{{ $q['key'] }}">{{ __('explore.q.'.$source.'.'.$q['key']) }}</option>@endforeach
                            </optgroup>
                        @endif
                    </select>
                </x-hc.field>
            @endif
            <div class="hc-chips" role="group" aria-label="{{ __('data.summary_as') }}">
                <button type="button" class="hc-chip" wire:click="setShow('pivot')" aria-pressed="{{ $show === 'pivot' ? 'true' : 'false' }}" data-show="pivot"><x-hc.icon name="table" :size="15"/>{{ __('data.summary_table') }}</button>
                <button type="button" class="hc-chip" wire:click="setShow('chart')" aria-pressed="{{ $show === 'chart' ? 'true' : 'false' }}" data-show="chart"><x-hc.icon name="chart" :size="15"/>{{ __('data.summary_chart') }}</button>
            </div>
        </div>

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

        {{-- Saved summaries (kind `report`: filters, grouping and measure; never the search words). --}}
        <x-hc.filter-bar :bar="$filterBar" :views-only="true" class="hc-summary-views"/>

        @if($error)
            <x-hc.alert type="warning" class="hc-data-error">{{ $error }}</x-hc.alert>
        @endif
    </x-hc.card>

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
</div>
