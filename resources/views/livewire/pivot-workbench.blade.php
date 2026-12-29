{{--
    X17.2.5 (App\Livewire\PivotWorkbench): one sentence, «احسب ... حسب ... وقارن بين ...», over one table whose rows hold their bars and numbers
    (partials/stat-table). Everything else (more rows and values, ranges, percent, order, chart kinds, AND / OR conditions) is folded behind
    «خيارات أخرى»: every chip there moves by drag (pivotBox in resources/js/app.js, SortableJS) and by its own buttons, so the keyboard and a
    phone do everything without dragging.
    W4: the head (source, the one box and its chips, cities, view switch, saved, save, download) is «البحث الذكي»'s own, shared with the
    records (smart-search/head).
--}}
@php
    $usedFields = [...array_column($rowFields, 'field'), ...($columnField !== null ? [$columnField['field']] : [])];
    // The count is named after what is counted («عدد المشاريع»), as in the sentence.
    $typeLabel = fn (string $type) => $type === 'count' ? $countLabel : __('report_builder.measure_'.$type);
    $heads = array_map(fn (array $m) => $m['type'] === 'count' ? ['label' => $countLabel] + $m : $m, $table->measureHeads());
    $levelCount = count($rowFields);
    $valueLabel = fn (array $v) => $typeLabel($v['type']).($v['field'] !== null ? ': '.($fieldLabels[$v['field']] ?? $v['field']) : '');
    // Number and money fields are offered as ranges ("Age (ranges)").
    $fieldMenu = function (string $box) use ($dims, $usedFields) {
        return array_map(fn ($f) => $f['bands'] ? __('pivot.as_ranges', ['field' => $f['label']]) : $f['label'],
            array_filter($dims, fn ($f, $key) => ! in_array($key, $usedFields, true), ARRAY_FILTER_USE_BOTH));
    };
    $drawnAs = $showChart && $chartType !== 'hbar' ? $chartType : 'bar';
    $id = $this->getId();
@endphp
<div class="hc-data hc-pivot" data-pivot="{{ $this->getId() }}" x-data="{ more: false }"
     {{-- The browser's bar always holds what is shown, so Back from a list comes back to it and the address can be sent. --}}
     x-effect="const u = new URL($wire.address || location.href, location.href); history.replaceState(history.state, '', u.pathname + u.search)">
    @include('smart-search.head')
    @if($error)
        <x-hc.alert type="warning" class="hc-data-error">{{ $error }}</x-hc.alert>
    @endif

    <div class="hc-sb-ask" role="group" aria-label="{{ __('pivot.sentence') }}" data-sentence>
        {{-- x-effect: a menu follows the state also when something else changed it (a saved analysis, a question, «خيارات أخرى»). --}}
        <span><label for="pv-m-{{ $id }}">{{ __('pivot.say_measure') }}</label>
            <select id="pv-m-{{ $id }}" class="hc-select" x-on:change="$wire.setMeasure($el.value)" data-say="measure"
                    x-effect="const v = $wire.values[0]; const c = v ? v.type + (v.field ? ':' + v.field : '') : ''; $nextTick(() => { $el.value = c })">
                @foreach($sentence['measures'] as $key => $label)<option value="{{ $key }}" @selected($sentence['measure'] === (string) $key)>{{ $label }}</option>@endforeach
            </select></span>
        <span><label for="pv-g-{{ $id }}">{{ __('pivot.say_group') }}</label>
            <select id="pv-g-{{ $id }}" class="hc-select" x-on:change="$wire.setGroup($el.value)" data-say="group"
                    x-effect="const v = $wire.rowFields[0]; const c = v ? v.field + (v.grain ? ':' + v.grain : '') : ''; $nextTick(() => { $el.value = c })">
                @foreach($sentence['groups'] as $key => $label)<option value="{{ $key }}" @selected($sentence['group'] === (string) $key)>{{ $label }}</option>@endforeach
            </select></span>
        <span><label for="pv-c-{{ $id }}">{{ __('pivot.say_compare') }}</label>
            <select id="pv-c-{{ $id }}" class="hc-select" x-on:change="$wire.setCompare($el.value)" data-say="compare"
                    x-effect="const v = $wire.columnField; const c = v ? v.field + (v.grain ? ':' + v.grain : '') : ''; $nextTick(() => { $el.value = c })">
                <option value="">{{ __('pivot.compare_none') }}</option>
                @foreach($sentence['compares'] as $key => $label)<option value="{{ $key }}" @selected($sentence['compare'] === (string) $key)>{{ $label }}</option>@endforeach
            </select></span>
        <button type="button" class="hc-btn hc-btn-ghost hc-sb-more-btn" x-on:click="more = ! more" x-bind:aria-expanded="more ? 'true' : 'false'" aria-expanded="false" aria-controls="pv-more-{{ $id }}" data-more>
            {{ __('pivot.more') }}@if($sentence['more'] > 0) <span class="hc-sb-count" title="{{ __('pivot.more_set', ['count' => $sentence['more']]) }}">{{ $sentence['more'] }}</span>@endif <span aria-hidden="true" x-text="more ? '▴' : '▾'">▾</span>
        </button>
    </div>

    <div class="hc-sb-more" id="pv-more-{{ $id }}" x-show="more" x-cloak>
        <div class="hc-toolbar hc-pivot-toolbar" role="group" aria-label="{{ __('pivot.view') }}">
            <x-hc.field :label="__('pivot.sort')" for="pv-sort-{{ $this->getId() }}">
                <select id="pv-sort-{{ $this->getId() }}" class="hc-select" x-data x-on:change="const [by, dir] = $el.value.split(':'); $wire.setSort(by, dir || 'desc')">
                    <option value="">{{ __('pivot.sort_default') }}</option>
                    <option value="listed" @selected($sortBy === 'listed')>{{ __('pivot.sort_listed') }}</option>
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
                @foreach(\App\Livewire\PivotWorkbench::CHART_TYPES as $kind)
                    @continue($kind === 'hbar')
                    <button type="button" class="hc-chip" wire:click="setChartType('{{ $kind }}')" aria-pressed="{{ $drawnAs === $kind ? 'true' : 'false' }}" data-chart-type="{{ $kind }}"><x-hc.icon name="chart" :size="15"/>{{ __('pivot.chart_'.$kind) }}</button>
                @endforeach
            </div>
        </div>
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
                            foreach ($countTypes as $t) { $valueItems['type:'.$t] = $typeLabel($t); }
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
                            <span class="hc-pivot-name">{{ $v['field'] !== null ? ($fieldLabels[$v['field']] ?? $v['field']) : $typeLabel($v['type']) }}</span>
                            @if(count($choices) > 1)
                                <select class="hc-select hc-pivot-mini" aria-label="{{ __('pivot.value_type') }}: {{ $name }}" x-data x-on:change="$wire.setValueType({{ $i }}, $el.value)">
                                    @foreach($choices as $t)<option value="{{ $t }}" @selected($v['type'] === $t)>{{ $typeLabel($t) }}</option>@endforeach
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

            {{-- Filters: the AND / OR conditions (the simple filters are the head's chips, so they are not drawn twice). --}}
            <section class="hc-pivot-box" aria-labelledby="pv-filters-{{ $this->getId() }}">
                <header>
                    <h3 id="pv-filters-{{ $this->getId() }}">{{ __('pivot.filters') }}</h3>
                    <span class="hc-hint">{{ __('smart.filters_box_hint') }}</span>
                </header>
                @include('livewire.partials.pivot-conditions')
            </section>

            <x-hc.button variant="ghost" size="sm" icon="x" wire:click="resetAnalysis" wire:confirm="{{ __('pivot.reset_confirm') }}">{{ __('pivot.reset') }}</x-hc.button>
        </aside>
    </div>

    <section class="hc-pivot-main" aria-label="{{ __('pivot.result') }}" wire:loading.class="opacity-60">
        @if($table->isEmpty())
            <x-hc.empty :title="__('report_builder.no_data')" icon="chart">{{ __('report_builder.no_data_hint') }}</x-hc.empty>
        @else
            @if($table->byCurrency())
                <x-hc.alert type="info" style="margin-block-end:12px">{{ __('report_builder.currency_note') }}</x-hc.alert>
            @endif
            @if($table->hiddenRows > 0)
                <p class="hc-hint" role="status">{{ __('pivot.hidden', ['shown' => $top, 'hidden' => $table->hiddenRows]) }}</p>
            @endif
            @foreach($slices as $index => $pivot)
                @include('livewire.partials.stat-table')
            @endforeach
            <p class="hc-sb-hint">{{ $hint }}</p>
        @endif
    </section>
</div>
