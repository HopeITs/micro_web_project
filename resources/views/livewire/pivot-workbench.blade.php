{{--
    M1 «تحليل» (App\Livewire\PivotWorkbench): the field panel (Rows, Columns, Values, Filters) beside the pivot table. Every chip moves by
    drag (pivotBox in resources/js/app.js, SortableJS) and by its own buttons, so the keyboard and a phone do everything without dragging.
    The shared list bar (search, cities, filters drawer) and the saved-views row are the lists' own components.
--}}
@php
    $usedFields = [...array_column($rowFields, 'field'), ...($columnField !== null ? [$columnField['field']] : [])];
    $heads = $table->measureHeads();
    $levelCount = count($rowFields);
    $format = function (?float $v, array $m) {
        if ($v === null) {
            return '—';
        }

        return number_format($v, $m['money'] || fmod($v, 1.0) !== 0.0 ? 2 : 0);
    };
    $pct = fn (?float $v) => $v === null ? '' : number_format($v, 1).'%';
    $valueLabel = fn (array $v) => __('report_builder.measure_'.$v['type']).($v['field'] !== null ? ': '.($fieldLabels[$v['field']] ?? $v['field']) : '');
    // Number and money fields are offered as ranges ("Age (ranges)").
    $fieldMenu = function (string $box) use ($dims, $usedFields) {
        return array_map(fn ($f) => $f['bands'] ? __('pivot.as_ranges', ['field' => $f['label']]) : $f['label'],
            array_filter($dims, fn ($f, $key) => ! in_array($key, $usedFields, true), ARRAY_FILTER_USE_BOTH));
    };@endphp
<div class="hc-data hc-pivot" data-pivot="{{ $this->getId() }}">
    <div class="hc-data-head">
        <div class="hc-pivot-title">
            <h2 class="hc-pivot-h">{{ __('pivot.title') }}</h2>
            @if(count($sources) > 1)
                <label class="hc-field hc-pivot-source"><span class="hc-label">{{ __('pivot.source') }}</span>
                    <select class="hc-select" x-data x-on:change="$wire.setSource($el.value)" data-source>
                        @foreach($sources as $key => $label)<option value="{{ $key }}" @selected($key === $source)>{{ $label }}</option>@endforeach
                    </select>
                </label>
            @else
                <span class="hc-hint">{{ $dataset->label() }}</span>
            @endif
        </div>
        <div class="hc-data-actions">
            @include('explore.partials.add-to-report')
            @if($canExport)
                <x-hc.button variant="secondary" size="sm" icon="download" wire:click="exportPivot('xlsx')" data-export="pivot">{{ __('pivot.export') }}</x-hc.button>
            @endif
        </div>
    </div>

    <x-hc.card :flush="true" class="hc-data-card">
        <x-hc.list-bar :bar="$listBar" :export="false"/>
        <x-hc.filter-bar :bar="$filterBar" :views-only="true" class="hc-summary-views"/>
        @if($error)
            <x-hc.alert type="warning" class="hc-data-error">{{ $error }}</x-hc.alert>
        @endif
    </x-hc.card>

    <div class="hc-pivot-layout">
        {{-- The field panel: on a phone it comes first, above the table. --}}
        <aside class="hc-pivot-panel" aria-label="{{ __('pivot.fields') }}">
            <p class="hc-hint">{{ __('pivot.drag_hint') }}</p>

            {{-- Rows --}}
            <section class="hc-pivot-box" aria-labelledby="pv-rows-{{ $this->getId() }}">
                <header>
                    <h3 id="pv-rows-{{ $this->getId() }}">{{ __('pivot.rows') }}</h3>
                    <span class="hc-hint">{{ __('pivot.rows_hint', ['max' => \App\Livewire\PivotWorkbench::MAX_ROW_FIELDS]) }}</span>
                    @if(count($rowFields) < \App\Livewire\PivotWorkbench::MAX_ROW_FIELDS)
                        @include('livewire.partials.pivot-add', ['box' => 'rows', 'items' => $fieldMenu('rows')])
                    @endif
                </header>
                <ul class="hc-pivot-list" x-data="pivotBox('rows', 'pivot-dims')" data-box="rows">
                    @forelse($rowFields as $i => $r)
                        @php $name = $dims[$r['field']]['label'] ?? $r['field']; @endphp
                        <li class="hc-pivot-item" wire:key="pv-row-{{ $r['field'] }}" data-key="{{ $r['field'] }}">
                            <span class="hc-pivot-handle" aria-hidden="true">⋮⋮</span>
                            <span class="hc-pivot-name">{{ $name }}</span>
                            @if($dims[$r['field']]['date'] ?? false)
                                <select class="hc-select hc-pivot-mini" aria-label="{{ __('report_builder.grain') }}: {{ $name }}" x-data x-on:change="$wire.setGrain('rows', {{ $i }}, $el.value)">
                                    @foreach(\App\Support\Datasets\Dataset::GRAINS as $g)<option value="{{ $g }}" @selected($r['grain'] === $g)>{{ __('report_builder.grain_'.$g) }}</option>@endforeach
                                </select>
                            @endif
                            <span class="hc-pivot-tools">
                                @if($i > 0)<button type="button" wire:click="moveRow({{ $i }}, -1)" aria-label="{{ __('pivot.move_up', ['field' => $name]) }}" title="{{ __('pivot.move_up', ['field' => $name]) }}">▲</button>@endif
                                @if($i < $levelCount - 1)<button type="button" wire:click="moveRow({{ $i }}, 1)" aria-label="{{ __('pivot.move_down', ['field' => $name]) }}" title="{{ __('pivot.move_down', ['field' => $name]) }}">▼</button>@endif
                                <button type="button" wire:click="moveField('rows', {{ $i }}, 'columns', 0)" aria-label="{{ __('pivot.to_columns', ['field' => $name]) }}" title="{{ __('pivot.to_columns', ['field' => $name]) }}">⇄</button>
                                @if($levelCount > 1)<button type="button" wire:click="removeField('rows', {{ $i }})" aria-label="{{ __('pivot.remove', ['field' => $name]) }}" title="{{ __('pivot.remove', ['field' => $name]) }}"><x-hc.icon name="x" :size="14"/></button>@endif
                            </span>
                            @include('livewire.partials.pivot-dim-options', ['box' => 'rows', 'index' => $i, 'dim' => $r, 'meta' => $dims[$r['field']], 'options' => $fieldOptions[$r['field']] ?? []])
                        </li>
                    @empty
                        <li class="hc-pivot-empty">{{ __('pivot.empty_box') }}</li>
                    @endforelse
                </ul>
            </section>

            {{-- Columns --}}
            <section class="hc-pivot-box" aria-labelledby="pv-cols-{{ $this->getId() }}">
                <header>
                    <h3 id="pv-cols-{{ $this->getId() }}">{{ __('pivot.columns') }}</h3>
                    <span class="hc-hint">{{ __('pivot.columns_hint') }}</span>
                    @include('livewire.partials.pivot-add', ['box' => 'columns', 'items' => $fieldMenu('columns')])
                </header>
                <ul class="hc-pivot-list" x-data="pivotBox('columns', 'pivot-dims')" data-box="columns">
                    @if($columnField !== null)
                        @php $name = $dims[$columnField['field']]['label'] ?? $columnField['field']; @endphp
                        <li class="hc-pivot-item" wire:key="pv-col-{{ $columnField['field'] }}" data-key="{{ $columnField['field'] }}">
                            <span class="hc-pivot-handle" aria-hidden="true">⋮⋮</span>
                            <span class="hc-pivot-name">{{ $name }}</span>
                            @if($dims[$columnField['field']]['date'] ?? false)
                                <select class="hc-select hc-pivot-mini" aria-label="{{ __('report_builder.grain') }}: {{ $name }}" x-data x-on:change="$wire.setGrain('columns', 0, $el.value)">
                                    @foreach(\App\Support\Datasets\Dataset::GRAINS as $g)<option value="{{ $g }}" @selected($columnField['grain'] === $g)>{{ __('report_builder.grain_'.$g) }}</option>@endforeach
                                </select>
                            @endif
                            <span class="hc-pivot-tools">
                                @if($levelCount < \App\Livewire\PivotWorkbench::MAX_ROW_FIELDS)
                                    <button type="button" wire:click="moveField('columns', 0, 'rows', {{ $levelCount }})" aria-label="{{ __('pivot.to_rows', ['field' => $name]) }}" title="{{ __('pivot.to_rows', ['field' => $name]) }}">⇄</button>
                                @endif
                                <button type="button" wire:click="removeField('columns', 0)" aria-label="{{ __('pivot.remove', ['field' => $name]) }}" title="{{ __('pivot.remove', ['field' => $name]) }}"><x-hc.icon name="x" :size="14"/></button>
                            </span>
                            @include('livewire.partials.pivot-dim-options', ['box' => 'columns', 'index' => 0, 'dim' => $columnField, 'meta' => $dims[$columnField['field']], 'options' => $fieldOptions[$columnField['field']] ?? []])
                        </li>
                    @else
                        <li class="hc-pivot-empty">{{ __('pivot.empty_box') }}</li>
                    @endif
                </ul>
            </section>

            {{-- Values --}}
            <section class="hc-pivot-box" aria-labelledby="pv-vals-{{ $this->getId() }}">
                <header>
                    <h3 id="pv-vals-{{ $this->getId() }}">{{ __('pivot.values') }}</h3>
                    <span class="hc-hint">{{ __('pivot.values_hint', ['max' => \App\Livewire\PivotWorkbench::MAX_VALUES]) }}</span>
                    @if(count($values) < \App\Livewire\PivotWorkbench::MAX_VALUES)
                        @php
                            // The counts first, then the number and money fields (sum, average, median ...), then every other field (recorded / not recorded).
                            $valueItems = [];
                            foreach ($countTypes as $t) { $valueItems['type:'.$t] = __('report_builder.measure_'.$t); }
                            foreach ($valueFields as $key => $label) { $valueItems['field:'.$key] = __('pivot.value_number', ['field' => $label]); }
                            foreach ($otherFields as $key => $label) { $valueItems['field:'.$key] = __('pivot.value_recorded', ['field' => $label]); }
                        @endphp
                        @include('livewire.partials.pivot-add', ['box' => 'values', 'items' => $valueItems])
                    @endif
                </header>
                <ul class="hc-pivot-list" x-data="pivotBox('values', 'pivot-values')" data-box="values">
                    @foreach($values as $i => $v)
                        @php $name = $valueLabel($v); $choices = $typesOf($v['field']); @endphp
                        <li class="hc-pivot-item is-value" wire:key="pv-val-{{ $i }}-{{ $v['type'] }}-{{ $v['field'] }}" data-key="m{{ $i + 1 }}">
                            <span class="hc-pivot-handle" aria-hidden="true">⋮⋮</span>
                            <span class="hc-pivot-name">{{ $v['field'] !== null ? ($fieldLabels[$v['field']] ?? $v['field']) : __('report_builder.measure_'.$v['type']) }}</span>
                            @if(count($choices) > 1)
                                <select class="hc-select hc-pivot-mini" aria-label="{{ __('pivot.value_type') }}: {{ $name }}" x-data x-on:change="$wire.setValueType({{ $i }}, $el.value)">
                                    @foreach($choices as $t)<option value="{{ $t }}" @selected($v['type'] === $t)>{{ __('report_builder.measure_'.$t) }}</option>@endforeach
                                </select>
                            @endif
                            @if($percentable[$v['type']] ?? false)
                                <select class="hc-select hc-pivot-mini" aria-label="{{ __('pivot.percent') }}: {{ $name }}" x-data x-on:change="$wire.setValuePercent({{ $i }}, $el.value)">
                                    <option value="">{{ __('pivot.percent_none') }}</option>
                                    @foreach(\App\Support\Datasets\ReportSpec::PERCENTS as $p)<option value="{{ $p }}" @selected($v['percent'] === $p)>{{ __('report_builder.percent_'.$p) }}</option>@endforeach
                                </select>
                            @endif
                            <span class="hc-pivot-tools">
                                @if($i > 0)<button type="button" wire:click="moveValue({{ $i }}, -1)" aria-label="{{ __('pivot.move_up', ['field' => $name]) }}" title="{{ __('pivot.move_up', ['field' => $name]) }}">▲</button>@endif
                                @if($i < count($values) - 1)<button type="button" wire:click="moveValue({{ $i }}, 1)" aria-label="{{ __('pivot.move_down', ['field' => $name]) }}" title="{{ __('pivot.move_down', ['field' => $name]) }}">▼</button>@endif
                                @if(count($values) > 1)<button type="button" wire:click="removeField('values', {{ $i }})" aria-label="{{ __('pivot.remove', ['field' => $name]) }}" title="{{ __('pivot.remove', ['field' => $name]) }}"><x-hc.icon name="x" :size="14"/></button>@endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>

            {{-- Filters: the shared filter bar's chips and menu; the editor opens in the list bar's drawer. --}}
            <section class="hc-pivot-box" aria-labelledby="pv-filters-{{ $this->getId() }}">
                <header>
                    <h3 id="pv-filters-{{ $this->getId() }}">{{ __('pivot.filters') }}</h3>
                    <span class="hc-hint">{{ __('pivot.filters_hint') }}</span>
                    @include('livewire.partials.pivot-add', ['box' => 'filters', 'items' => collect($filterBar['menu'])->mapWithKeys(fn ($m) => [$m['key'] => $m['label']])->all()])
                </header>
                <ul class="hc-pivot-list" x-data="pivotBox('filters', 'pivot-dims')" data-box="filters">
                    @forelse($filterBar['chips'] as $chip)
                        <li class="hc-pivot-item is-filter" wire:key="pv-filter-{{ $chip['key'] }}">
                            <button type="button" class="hc-pivot-name hc-pivot-link" x-on:click="window.dispatchEvent(new CustomEvent('hc-open-filters')); $wire.openFilter({{ \Illuminate\Support\Js::from($chip['key']) }})">
                                <strong>{{ $chip['label'] }}:</strong> {{ $chip['summary'] }}
                            </button>
                            <span class="hc-pivot-tools">
                                <button type="button" wire:click="removeFilter({{ \Illuminate\Support\Js::from($chip['key']) }})" aria-label="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}" title="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}"><x-hc.icon name="x" :size="14"/></button>
                            </span>
                        </li>
                    @empty
                        <li class="hc-pivot-empty">{{ __('pivot.no_filters') }}</li>
                    @endforelse
                </ul>
                @include('livewire.partials.pivot-conditions')
            </section>

            <x-hc.button variant="ghost" size="sm" icon="x" wire:click="resetAnalysis" wire:confirm="{{ __('pivot.reset_confirm') }}">{{ __('pivot.reset') }}</x-hc.button>
        </aside>

        <section class="hc-pivot-main" aria-label="{{ __('pivot.result') }}" wire:loading.class="opacity-60">
            <div class="hc-toolbar hc-pivot-toolbar" role="group" aria-label="{{ __('pivot.view') }}">
                <x-hc.field :label="__('pivot.sort')" for="pv-sort-{{ $this->getId() }}">
                    <select id="pv-sort-{{ $this->getId() }}" class="hc-select" x-data x-on:change="const [by, dir] = $el.value.split(':'); $wire.setSort(by, dir || 'desc')">
                        <option value="">{{ __('pivot.sort_default') }}</option>
                        @foreach($heads as $m)
                            @foreach(\App\Services\Reports\ReportTable::DIRECTIONS as $d)
                                <option value="{{ $m['key'] }}:{{ $d }}" @selected($sortBy === $m['key'] && $sortDir === $d)>{{ $m['label'] }} · {{ __('pivot.dir_'.$d) }}</option>
                            @endforeach
                        @endforeach
                    </select>
                </x-hc.field>
                <x-hc.field :label="__('pivot.top')" for="pv-top-{{ $this->getId() }}">
                    <select id="pv-top-{{ $this->getId() }}" class="hc-select" x-data x-on:change="$wire.setTop(parseInt($el.value, 10))">
                        @foreach(\App\Services\Reports\ReportResult::TOPS as $n)<option value="{{ $n }}" @selected($top === $n)>{{ $n === 0 ? __('pivot.top_all') : __('pivot.top_n', ['count' => $n]) }}</option>@endforeach
                    </select>
                </x-hc.field>
                <div class="hc-chips" role="group" aria-label="{{ __('pivot.chart') }}">
                    <button type="button" class="hc-chip" @if($showChart) wire:click="toggleChart" @endif aria-pressed="{{ $showChart ? 'false' : 'true' }}" data-chart-type="none">{{ __('pivot.chart_none') }}</button>
                    @foreach(\App\Livewire\PivotWorkbench::CHART_TYPES as $kind)
                        <button type="button" class="hc-chip" wire:click="setChartType('{{ $kind }}')" aria-pressed="{{ $showChart && $chartType === $kind ? 'true' : 'false' }}" data-chart-type="{{ $kind }}"><x-hc.icon name="chart" :size="15"/>{{ __('pivot.chart_'.$kind) }}</button>
                    @endforeach
                </div>
            </div>

            @if($table->isEmpty())
                <x-hc.empty :title="__('report_builder.no_data')" icon="chart">{{ __('report_builder.no_data_hint') }}</x-hc.empty>
            @else
                @if($table->byCurrency())
                    <x-hc.alert type="info" style="margin-block-end:12px">{{ __('report_builder.currency_note') }}</x-hc.alert>
                @endif
                @if($table->hiddenRows > 0)
                    <p class="hc-hint" role="status">{{ __('pivot.hidden', ['shown' => $top, 'hidden' => $table->hiddenRows]) }}</p>
                @endif
                <p class="hc-hint">{{ $drillable ? __('pivot.drill_hint') : __('pivot.drill_off') }}</p>

                @foreach($slices as $i => $pivot)
                    @php $cur = $pivot['currency']; $groups = $table->hasColumns ? [...$pivot['cols'], ['key' => null, 'label' => __('report_builder.total')]] : [['key' => null, 'label' => '']]; @endphp
                    <x-hc.card :title="$cur !== null ? __('report_builder.in_currency', ['currency' => $cur]) : null" wire:key="pv-slice-{{ $i }}-{{ $cur }}" class="hc-pivot-slice">
                        @if($showChart && isset($charts[$i]))
                            @php $chartHead = collect($heads)->firstWhere('key', $chartMeasure); @endphp
                            <x-hc.chart :type="$chartType === 'hbar' ? 'bar' : $chartType" data-horizontal="{{ $chartType === 'hbar' ? '1' : '0' }}" :labels="$charts[$i]['labels']" :datasets="$charts[$i]['datasets']" :title="($chartHead['label'] ?? '').($cur !== null ? ' - '.$cur : '')"/>
                        @endif
                        <div class="hc-table-wrap">
                            <table class="hc-table hc-pivot-table" data-smart="off">
                                <caption class="sr-only">{{ __('pivot.title') }} · {{ $dataset->label() }}{{ $cur !== null ? ' · '.$cur : '' }}</caption>
                                <thead>
                                    @if($table->hasColumns)
                                        <tr>
                                            @foreach($levels as $level)<th scope="col" rowspan="2">{{ $level }}</th>@endforeach
                                            @foreach($groups as $g)<th scope="colgroup" colspan="{{ count($heads) }}" class="hc-pivot-group">{{ $g['label'] }}</th>@endforeach
                                        </tr>
                                        <tr>
                                            @foreach($groups as $g)@foreach($heads as $m)<th scope="col" class="num">{{ $m['label'] }}</th>@endforeach @endforeach
                                        </tr>
                                    @else
                                        <tr>
                                            @foreach($levels as $level)<th scope="col">{{ $level }}</th>@endforeach
                                            @foreach($heads as $m)<th scope="col" class="num">{{ $m['label'] }}</th>@endforeach
                                        </tr>
                                    @endif
                                </thead>
                                <tbody>
                                    @php $previous = []; @endphp
                                    @foreach($pivot['rows'] as $row)
                                        <tr wire:key="pv-r-{{ $i }}-{{ md5($row['key']) }}" @class(['hc-pivot-sub' => $row['subtotal']])>
                                            @if($row['subtotal'])
                                                @for($l = 0; $l < $row['level'] - 1; $l++)<td aria-hidden="true"></td>@endfor
                                                <th scope="row" colspan="{{ $levelCount - $row['level'] + 1 }}">{{ __('pivot.subtotal', ['value' => $row['label']]) }}</th>
                                                @php $previous = []; @endphp
                                            @else
                                                @foreach($row['labels'] as $l => $text)
                                                    @php $same = ($previous[$l] ?? null) === $text && array_slice($previous, 0, $l) === array_slice($row['labels'], 0, $l); @endphp
                                                    <th scope="row" @class(['hc-pivot-repeat' => $same])>@if($same)<span class="sr-only">{{ $text }}</span>@else{{ $text }}@endif</th>
                                                @endforeach
                                                @php $previous = $row['labels']; @endphp
                                            @endif
                                            @foreach($groups as $g)
                                                @php $pairs = $g['key'] === null ? $row['total'] : ($row['cells'][$g['key']] ?? []); @endphp
                                                @foreach($heads as $m)
                                                    @php $pair = $pairs[$m['key']] ?? ['value' => null, 'pct' => null]; @endphp
                                                    <td class="num">
                                                        @if($pair['value'] !== null && ! $drillable)
                                                            {{ $format($pair['value'], $m) }}
                                                            @if($m['percent'] !== null)<small class="hc-pivot-pct">{{ $pct($pair['pct']) }}</small>@endif
                                                        @elseif($pair['value'] !== null)
                                                            <button type="button" class="row-link" wire:click="drill({{ \Illuminate\Support\Js::from((string) $row['key']) }}, {{ $g['key'] === null ? 'null' : \Illuminate\Support\Js::from((string) $g['key']) }}, {{ $cur === null ? 'null' : \Illuminate\Support\Js::from($cur) }})">{{ $format($pair['value'], $m) }}</button>
                                                            @if($m['percent'] !== null)<small class="hc-pivot-pct">{{ $pct($pair['pct']) }}</small>@endif
                                                        @else
                                                            —
                                                        @endif
                                                    </td>
                                                @endforeach
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <th scope="row" colspan="{{ $levelCount }}">{{ __('report_builder.total') }}</th>
                                        @foreach($groups as $g)
                                            @php $pairs = $g['key'] === null ? $pivot['grand'] : ($pivot['colTotals'][$g['key']] ?? []); @endphp
                                            @foreach($heads as $m)
                                                @php $pair = $pairs[$m['key']] ?? ['value' => null, 'pct' => null]; @endphp
                                                <td class="num"><strong>
                                                    @if($pair['value'] !== null && ! $drillable)
                                                        {{ $format($pair['value'], $m) }}
                                                        @if($m['percent'] !== null)<small class="hc-pivot-pct">{{ $pct($pair['pct']) }}</small>@endif
                                                    @elseif($pair['value'] !== null)
                                                        <button type="button" class="row-link" wire:click="drill(null, {{ $g['key'] === null ? 'null' : \Illuminate\Support\Js::from((string) $g['key']) }}, {{ $cur === null ? 'null' : \Illuminate\Support\Js::from($cur) }})">{{ $format($pair['value'], $m) }}</button>
                                                        @if($m['percent'] !== null)<small class="hc-pivot-pct">{{ $pct($pair['pct']) }}</small>@endif
                                                    @else
                                                        —
                                                    @endif
                                                </strong></td>
                                            @endforeach
                                        @endforeach
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        @if($pivot['truncated'])
                            <p class="hc-hint" role="status" style="margin-block-start:8px">{{ __('pivot.truncated', ['rows' => \App\Services\Reports\ReportQuery::MAX_ROWS, 'cols' => $maxCols]) }}</p>
                        @endif
                    </x-hc.card>
                @endforeach
            @endif
        </section>
    </div>
</div>
