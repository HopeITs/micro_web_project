{{-- "Change what it shows" of a table or chart, in place: one sentence (show [measure] by [rows] then by [second field] for [all / conditions]);
     everything else of ReportItemEditor's draft is under "more options" of the same block. Each change is applied as soon as
     ReportItemEditor and ReportDefinition accept it; "undo" puts the item back as it was when this opened. --}}
@php
    $opts = $editOptions['bySource'][$draft['source']] ?? [];
    $sourceLabel = $editOptions['sources'][$draft['source']] ?? '';
    $m0 = $draft['measures'][0] ?? ['type' => 'count', 'field' => ''];
    $measureValue = $m0['type'].($m0['field'] !== '' ? '|'.$m0['field'] : '');
    $conditionCount = collect($draft['where']['groups'] ?? [])->sum(fn ($g) => count($g['items']));
    $sid = 'rp-sn-'.$p.'-'.$j;
    $more = count($draft['measures']) > 1 || ($draft['subrows'] ?? []) !== [] || ($draft['sort'] ?? '') !== ''
        || ($draft['rows']['groups'] ?? []) !== [] || ($draft['columns']['groups'] ?? []) !== []
        || collect($draft['measures'])->contains(fn ($m) => $m['percent'] !== '' || $m['label'] !== '' || ($m['where']['groups'] ?? []) !== []);
@endphp
<div class="rpb-edit" wire:key="sentence-{{ $p }}-{{ $j }}" role="group" aria-label="{{ __('reports_page.edit_data') }}">
    @if($draftError)<x-hc.alert type="danger">{{ $draftError }}</x-hc.alert>@endif
    <div class="rpb-sentence">
        <span>{{ __('reports_page.sentence_show') }}</span>
        <label class="sr-only" for="{{ $sid }}-m">{{ __('reports_page.measure_label') }}</label>
        <select id="{{ $sid }}-m" class="hc-select" wire:change="sentenceMeasure($event.target.value)">
            <optgroup label="{{ $sourceLabel }}">
                @foreach($editOptions['tableTypes'] as $type)
                    @if(isset($editOptions['typeFields'][$type]))
                        @foreach($editOptions['typeFields'][$type] as $fkey => $flabel)
                            <option value="{{ $type.'|'.$fkey }}" @selected($measureValue === $type.'|'.$fkey)>{{ __('report_builder.measure_'.$type) }} · {{ $flabel }}</option>
                        @endforeach
                    @else
                        <option value="{{ $type }}" @selected($measureValue === $type)>{{ $type === 'count' ? __('reports_page.count_of', ['source' => $sourceLabel]) : __('report_builder.measure_'.$type) }}</option>
                    @endif
                @endforeach
            </optgroup>
            @if(count($editOptions['sources']) > 1)
                <optgroup label="{{ __('reports_page.other_sources') }}">
                    @foreach($editOptions['sources'] as $skey => $slabel)
                        @if($skey !== $draft['source'])<option value="source:{{ $skey }}">{{ __('reports_page.count_of', ['source' => $slabel]) }}</option>@endif
                    @endforeach
                </optgroup>
            @endif
        </select>
        @if(count($draft['measures']) > 1)<span class="hc-hint">{{ __('reports_page.sentence_more_measures', ['count' => count($draft['measures']) - 1]) }}</span>@endif
        <span>{{ __('reports_page.sentence_by') }}</span>
        <label class="sr-only" for="{{ $sid }}-r">{{ __('reports_page.rows_label') }}</label>
        <select id="{{ $sid }}-r" class="hc-select" wire:model.live="draft.rows.field">
            @foreach($opts['fields'] ?? [] as $key => $f)<option value="{{ $key }}">{{ $f['label'] }}</option>@endforeach
        </select>
        <span>{{ __('reports_page.sentence_then') }}</span>
        <label class="sr-only" for="{{ $sid }}-c">{{ __('reports_page.second_label') }}</label>
        <select id="{{ $sid }}-c" class="hc-select" wire:model.live="draft.columns.field">
            <option value="">{{ __('reports_page.sentence_nothing') }}</option>
            @foreach($opts['fields'] ?? [] as $key => $f)<option value="{{ $key }}">{{ $f['label'] }}</option>@endforeach
        </select>
        <span>{{ __('reports_page.sentence_for') }}</span>
        <label class="sr-only" for="{{ $sid }}-w">{{ __('reports_page.scope_label') }}</label>
        <select id="{{ $sid }}-w" class="hc-select" wire:change="sentenceScope($event.target.value)">
            <option value="all" @selected($conditionCount === 0 && ! $showConditions)>{{ __('reports_page.sentence_all', ['source' => $sourceLabel]) }}</option>
            <option value="some" @selected($conditionCount > 0 || $showConditions)>{{ $conditionCount > 0 ? __('reports_page.sentence_some_n', ['count' => $conditionCount]) : __('reports_page.sentence_some') }}</option>
        </select>
    </div>
    @foreach(['rows', 'columns'] as $dim)
        @if(($draft[$dim]['lost'] ?? '') !== '')
            <x-hc.alert type="warning">{{ __('reports_page.edit_lost_'.$draft[$dim]['lost']) }}</x-hc.alert>
        @endif
    @endforeach
    @if($draft['dropped'])<p class="hc-hint">{{ __('reports_page.edit_conditions_dropped') }}</p>@endif
    @if($conditionCount > 0 || $showConditions)
        <div class="rpb-conds">
            <p class="hc-hint">{{ __('reports_page.conditions_hint') }}</p>
            @if(($draft['whereOriginal'] ?? null) !== null && ($draft['filters'] ?? []) !== [])
                <p class="hc-hint">{{ __('reports_page.conditions_beside', ['count' => count($draft['filters'])]) }}</p>
            @endif
            @include('livewire.reports-page.conditions', ['path' => 'where', 'tree' => $draft['where'], 'opts' => $opts])
        </div>
    @endif
    <div class="rpb-field">
        <label class="hc-hint" for="{{ $sid }}-t">{{ __('reports_page.item_title_label') }}</label>
        <input id="{{ $sid }}-t" type="text" class="hc-input" maxlength="200" wire:model.live.blur="draft.title">
    </div>

    <details class="rp-details rpb-more" @if($more) open @endif>
        <summary>{{ __('reports_page.more_options') }}</summary>
        <div class="rp-editor">
            <x-hc.field :label="__('reports_page.edit_source')" for="rp-ed-source">
                <select id="rp-ed-source" class="hc-select" wire:model.live="draft.source">
                    @foreach($editOptions['sources'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select>
            </x-hc.field>
            @include('livewire.reports-page.dimension', ['path' => 'rows', 'label' => __('reports_page.edit_rows'), 'remove' => null])
            @foreach($draft['subrows'] ?? [] as $s => $sub)
                @include('livewire.reports-page.dimension', ['path' => 'subrows.'.$s, 'label' => __('reports_page.edit_subrows', ['n' => $s + 2]), 'remove' => $s])
            @endforeach
            @if($draft['kind'] === 'table')
                @if(count($draft['subrows'] ?? []) < \App\Support\Datasets\ReportSpec::MAX_SUBROWS)
                    <div><x-hc.button variant="ghost" size="sm" icon="plus" wire:click="addSubrow">{{ __('reports_page.edit_add_subrow') }}</x-hc.button></div>
                @endif
                <p class="hc-hint">{{ __('reports_page.edit_subrows_hint') }}</p>
            @elseif(($draft['subrows'] ?? []) !== [])
                <x-hc.alert type="warning">{{ __('reports_page.edit_chart_one_row') }}</x-hc.alert>
            @else
                <p class="hc-hint">{{ __('reports_page.edit_chart_rows_hint') }}</p>
            @endif
            @include('livewire.reports-page.dimension', ['path' => 'columns', 'label' => __('reports_page.edit_columns'), 'remove' => null])
            <p class="hc-label">{{ __('reports_page.edit_measures_title') }}</p>
            @foreach($draft['measures'] as $m => $measure)
                <div class="rp-measure" wire:key="measure-{{ $m }}">
                    <select class="hc-select" wire:model.live="draft.measures.{{ $m }}.type" aria-label="{{ __('report_builder.measure') }}">
                        @foreach($editOptions['tableTypes'] as $type)<option value="{{ $type }}">{{ __('report_builder.measure_'.$type) }}</option>@endforeach
                    </select>
                    @if(isset($editOptions['typeFields'][$measure['type']]))
                        <select class="hc-select" wire:model.live="draft.measures.{{ $m }}.field" aria-label="{{ __('report_builder.measure_field') }}">
                            @foreach($editOptions['typeFields'][$measure['type']] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                    @endif
                    @if(\App\Services\Reports\Builder\ReportItemEditor::percentable($measure['type']))
                        <select class="hc-select" wire:model.live="draft.measures.{{ $m }}.percent" aria-label="{{ __('reports_page.edit_percent') }}">
                            <option value="">{{ __('reports_page.edit_no_percent') }}</option>
                            @foreach(\App\Support\Datasets\ReportSpec::PERCENTS as $percent)<option value="{{ $percent }}">{{ __('report_builder.percent_'.$percent) }}</option>@endforeach
                        </select>
                        @if(in_array($measure['percent'], ['total', 'column'], true))
                            <select class="hc-select" wire:model.live="draft.measures.{{ $m }}.base" aria-label="{{ __('reports_page.edit_share_base') }}">
                                <option value="">{{ __('reports_page.edit_share_base_all') }}</option>
                                <option value="set">{{ __('reports_page.edit_share_base_set') }}</option>
                            </select>
                        @endif
                    @endif
                    <input type="text" class="hc-input" maxlength="80" wire:model.live.blur="draft.measures.{{ $m }}.label" placeholder="{{ __('reports_page.edit_measure_label') }}" aria-label="{{ __('reports_page.edit_measure_label') }}">
                    <details class="rp-details" @if(($measure['where']['groups'] ?? []) !== []) open @endif>
                        <summary>{{ __('reports_page.measure_conditions') }} ({{ collect($measure['where']['groups'] ?? [])->sum(fn ($g) => count($g['items'])) }})</summary>
                        @if(($measure['whereOriginal'] ?? null) !== null && ($measure['filters'] ?? []) !== [])
                            <p class="hc-hint">{{ __('reports_page.conditions_beside', ['count' => count($measure['filters'])]) }}</p>
                        @endif
                        @include('livewire.reports-page.conditions', ['path' => 'measures.'.$m.'.where', 'tree' => $measure['where'], 'opts' => $opts])
                    </details>
                    @if(count($draft['measures']) > 1)
                        <x-hc.button variant="ghost" size="sm" icon="x" wire:click="removeMeasure({{ $m }})">{{ __('reports_page.remove') }}</x-hc.button>
                    @endif
                </div>
            @endforeach
            <div><x-hc.button variant="ghost" size="sm" icon="plus" wire:click="addMeasure">{{ __('reports_page.edit_add_measure') }}</x-hc.button></div>
            @if(($draft['subrows'] ?? []) === [])
                <div class="rp-range">
                    <x-hc.field :label="__('reports_page.edit_sort')" for="rp-ed-sort">
                        <select id="rp-ed-sort" class="hc-select" wire:model.live="draft.sort">
                            <option value="">{{ __('reports_page.edit_sort_none') }}</option>
                            <option value="#label">{{ __('reports_page.edit_sort_label') }}</option>
                            @foreach(app(\App\Services\Reports\Builder\ReportItemEditor::class)->measureKeys($draft['measures']) as $mi => $mkey)
                                <option value="{{ $mkey }}">{{ $draft['measures'][$mi]['label'] !== '' ? $draft['measures'][$mi]['label'] : __('report_builder.measure_'.$draft['measures'][$mi]['type']) }}</option>
                            @endforeach
                        </select>
                    </x-hc.field>
                    @if(($draft['sort'] ?? '') !== '')
                        <x-hc.field :label="__('reports_page.edit_sort_dir')" for="rp-ed-sort-dir">
                            <select id="rp-ed-sort-dir" class="hc-select" wire:model.live="draft.sortDir">
                                <option value="desc">{{ __('reports_page.edit_sort_desc') }}</option>
                                <option value="asc">{{ __('reports_page.edit_sort_asc') }}</option>
                            </select>
                        </x-hc.field>
                    @endif
                </div>
            @endif
            @if($draft['kind'] === 'table')
                <label class="rp-check"><input type="checkbox" class="hc-check" wire:model.live="draft.total">{{ __('reports_page.edit_total') }}</label>
            @else
                <label class="rp-check"><input type="checkbox" class="hc-check" wire:model.live="draft.percent">{{ __('reports_page.edit_chart_percent') }}</label>
            @endif
        </div>
    </details>
    <div class="rpb-row">
        <button type="button" class="hc-l-btn" wire:click="applyEdit"><x-hc.icon name="check" :size="17"/>{{ __('reports_page.done') }}</button>
        <x-hc.button variant="ghost" size="sm" wire:click="cancelEdit">{{ __('reports_page.undo') }}</x-hc.button>
    </div>
</div>
