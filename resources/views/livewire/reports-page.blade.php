<div class="rp" x-data x-on:report-print.window="if (! window.open($event.detail.url, '_blank')) { window.location.href = $event.detail.url }">
    {{-- Local layout only (no build step): the colours and controls are the design system's (hc-* classes, CSS variables). --}}
    <style>
        .rp-start{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end}
        .rp-templates{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:10px;flex:2 1 420px}
        .rp-template{display:block;text-align:start;padding:12px;border:1px solid var(--line-strong);border-radius:var(--radius-sm);background:var(--surface);color:var(--ink);font:inherit;cursor:pointer}
        .rp-template:hover{border-color:var(--brand)}
        .rp-template[aria-pressed="true"]{border-color:var(--brand);background:var(--brand-soft)}
        .rp-template small{display:block;color:var(--muted);margin-top:3px}
        .rp-open{flex:1 1 220px;min-width:0}
        .rp-grid{display:grid;grid-template-columns:minmax(0,1fr) 330px;gap:16px;align-items:start;margin-top:16px}
        .rp-grid > *{min-width:0}
        .rp-side{display:flex;flex-direction:column;gap:16px}
        .rp-main{display:flex;flex-direction:column;gap:16px}
        .rp-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
        .rp-ask{display:flex;gap:8px;flex-wrap:wrap}
        .rp-ask .hc-input{flex:1 1 220px;min-width:0}
        .rp-list{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:6px}
        .rp-list li{display:flex;align-items:center;gap:6px;border:1px solid var(--line);border-radius:var(--radius-sm);padding:4px 6px;background:var(--surface)}
        .rp-list li[aria-current="true"]{border-color:var(--brand);background:var(--brand-soft)}
        .rp-list .rp-pick{flex:1;min-width:0;text-align:start;background:none;border:0;padding:4px;font:inherit;color:var(--ink);cursor:pointer;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .rp-list .rp-item-label{flex:1;min-width:0;padding:4px;overflow-wrap:anywhere}
        .rp-mini{display:inline-flex;align-items:center;justify-content:center;min-width:32px;min-height:32px;border:1px solid var(--line);border-radius:var(--radius-sm);background:var(--surface);color:var(--ink-2);cursor:pointer;font:inherit}
        .rp-mini:disabled{opacity:.35;cursor:default}
        .rp-item{border:1px solid var(--line);border-radius:var(--radius-sm);padding:8px;display:flex;flex-direction:column;gap:6px}
        .rp-item-head{display:flex;align-items:center;gap:6px}
        .rp-item-head strong{flex:1;min-width:0;overflow-wrap:anywhere;font-size:.9rem}
        .rp-cities{display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:4px 10px;max-height:220px;overflow:auto}
        .rp-cities label{display:flex;gap:6px;align-items:center;font-size:.9rem}
        .rp-years{display:grid;grid-template-columns:1fr 1fr;gap:8px}
        .rp-preview{background:var(--surface-2);border-radius:var(--radius-sm);padding:4px;overflow:hidden}
        .rp-preview .rd-sheet{width:auto;min-height:0;margin:8px 0;padding:16px}
        .rp-preview .rd-cover{min-height:260px}
        .rp-answer .rd-sheet{box-shadow:none;border:1px solid var(--line)}
        .rp-editor{display:flex;flex-direction:column;gap:10px;border-top:1px solid var(--line);padding-top:10px}
        .rp-editor .hc-select,.rp-editor .hc-input{width:100%;min-width:0}
        .rp-dim,.rp-measure{display:flex;flex-direction:column;gap:6px;border:1px dashed var(--line);border-radius:var(--radius-sm);padding:8px}
        .rp-band{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr) minmax(0,1.4fr) auto;gap:6px;align-items:center}
        .rp-check{display:flex;gap:6px;align-items:center;font-size:.9rem}
        .rp-state{font-size:.85rem;color:var(--muted)}
        .rp-details{border:1px solid var(--line);border-radius:var(--radius-sm);padding:6px 8px}
        .rp-details > summary{cursor:pointer;font-size:.9rem;color:var(--ink-2)}
        .rp-details[open] > summary{margin-block-end:6px}
        .rp-conds{display:flex;flex-direction:column;gap:6px}
        .rp-cgroup,.rp-group{display:flex;flex-direction:column;gap:6px;border-inline-start:3px solid var(--line-strong);padding-inline-start:8px;min-width:0}
        .rp-cond{display:flex;flex-direction:column;gap:6px;min-width:0}
        .rp-cond-head{display:flex;gap:6px;align-items:center;min-width:0}
        .rp-cond-head > :first-child{flex:1;min-width:0}
        .rp-values{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,140px),1fr));gap:2px 10px;max-height:180px;overflow:auto;padding:2px}
        .rp-values .rp-check{align-items:flex-start;overflow-wrap:anywhere}
        .rp-range{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:6px}
        .rp-joinword{margin:0;font-size:.8rem;font-weight:600;color:var(--muted);text-transform:none}
        .rp-inline{display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:.9rem;margin:0}
        .rp-inline .hc-select{width:auto;flex:1 1 140px;min-width:0}
        .rp-editor code{overflow-wrap:anywhere}
        @media (max-width:980px){.rp-grid{grid-template-columns:minmax(0,1fr)}}
    </style>

    @if($message)
        <x-hc.alert type="success" style="margin-block-end:12px" wire:key="rp-msg">{{ $message }}</x-hc.alert>
    @endif
    @if($error)
        <x-hc.alert type="danger" style="margin-block-end:12px" wire:key="rp-err">{{ $error }}</x-hc.alert>
    @endif

    @php($confirm = $dirty ? __('reports_page.unsaved_confirm') : null)
    <x-hc.card :title="__('reports_page.title')" :subtitle="__('reports_page.intro')">
        <div class="rp-start">
            <div class="rp-templates" role="group" aria-label="{{ __('reports_page.templates') }}">
                @foreach($templates as $t)
                    <button type="button" class="rp-template" wire:key="tpl-{{ $t['key'] }}" wire:click="startTemplate('{{ $t['key'] }}')"
                        @if($confirm) wire:confirm="{{ $confirm }}" @endif aria-pressed="{{ $reportId === null && $templateKey === $t['key'] ? 'true' : 'false' }}">
                        <strong>{{ $t['name'] }}</strong><small>{{ __('reports_page.template_hint.'.$t['key']) }}</small>
                    </button>
                @endforeach
            </div>
            <div class="rp-open">
                <x-hc.field :label="__('reports_page.open')" for="rp-open">
                    <select id="rp-open" class="hc-select" wire:change="openReport($event.target.value)" @if($confirm) wire:confirm="{{ $confirm }}" @endif>
                        <option value="">{{ __('reports_page.open_none') }}</option>
                        @if($list['own']->isNotEmpty())
                            <optgroup label="{{ __('reports_page.mine') }}">
                                @foreach($list['own'] as $r)<option value="{{ $r->id }}" @selected($r->id === $reportId)>{{ $r->name }}{{ $r->is_shared ? ' · '.__('reports_page.state_shared') : '' }}</option>@endforeach
                            </optgroup>
                        @endif
                        @if($list['shared']->isNotEmpty())
                            <optgroup label="{{ __('reports_page.shared_with_me') }}">
                                @foreach($list['shared'] as $r)<option value="{{ $r->id }}" @selected($r->id === $reportId)>{{ $r->name }} · {{ __('reports_page.by', ['name' => $r->account?->username]) }}</option>@endforeach
                            </optgroup>
                        @endif
                    </select>
                </x-hc.field>
            </div>
        </div>
    </x-hc.card>

    <div class="rp-grid">
        <div class="rp-main">
            @if($editable)
                <x-hc.card :title="__('reports_page.question')">
                    <form class="rp-ask" wire:submit="ask">
                        <label class="sr-only" for="rp-question">{{ __('reports_page.question_label') }}</label>
                        <input id="rp-question" type="text" class="hc-input" maxlength="300" wire:model="question" placeholder="{{ __('reports_page.question_placeholder') }}" autocomplete="off">
                        <x-hc.button type="submit" icon="spark">{{ __('reports_page.question_go') }}</x-hc.button>
                    </form>
                    <div class="rp-row" style="margin-block-start:10px" role="group" aria-label="{{ __('reports_page.question_kind') }}">
                        <span class="hc-hint">{{ __('reports_page.question_kind') }}</span>
                        @foreach(\App\Services\Reports\Builder\ReportQuestion::KINDS as $kind)
                            <button type="button" class="hc-chip" wire:key="kind-{{ $kind }}" wire:click="$set('questionKind', '{{ $kind }}')" aria-pressed="{{ $questionKind === $kind ? 'true' : 'false' }}">{{ __('reports_page.kind.'.$kind) }}</button>
                        @endforeach
                    </div>
                    @if($answer !== null)
                        <div class="rp-answer" style="margin-block-start:12px" wire:key="rp-answer">
                            @foreach($answer['notes'] as $note)<p class="hc-hint">{{ $note }}</p>@endforeach
                            <div class="rp-preview">{!! $answerHtml !!}</div>
                            <div class="rp-row" style="margin-block-start:10px">
                                @if(($currentPage['type'] ?? null) === 'page')
                                    <x-hc.button variant="secondary" wire:click="addAnswer(false)">{{ __('reports_page.add_here') }}</x-hc.button>
                                @endif
                                <x-hc.button icon="plus" wire:click="addAnswer(true)">{{ __('reports_page.add_new_page') }}</x-hc.button>
                            </div>
                        </div>
                    @endif
                </x-hc.card>
            @endif

            <x-hc.card :title="__('reports_page.preview')" :subtitle="__('reports_page.preview_hint')">
                @if($previewError)
                    <x-hc.alert type="warning">{{ __('reports_page.preview_failed') }} {{ $previewError }}</x-hc.alert>
                @else
                    <div class="rp-preview" wire:loading.class="hc-loading" aria-live="polite">{!! $previewHtml !!}</div>
                @endif
            </x-hc.card>
        </div>

        <aside class="rp-side" aria-label="{{ __('reports_page.report') }}">
            <x-hc.card :title="__('reports_page.report')">
                @if($editable)
                    <x-hc.field :label="__('reports_page.name')" for="rp-name">
                        <input id="rp-name" type="text" class="hc-input" maxlength="160" wire:model.blur="name">
                    </x-hc.field>
                @else
                    <p><strong>{{ $name }}</strong></p>
                @endif
                <p class="rp-state" style="margin:6px 0 10px">
                    @if(! $editable){{ __('reports_page.state_read_only', ['name' => $owner]) }}
                    @elseif($reportId === null){{ __('reports_page.state_new') }}
                    @elseif($dirty){{ __('reports_page.state_changed') }}
                    @else{{ __('reports_page.state_saved') }}@endif
                    @if($editable && $shared) · {{ __('reports_page.state_shared') }}@endif
                </p>
                <div class="rp-row">
                    @if($editable)
                        <x-hc.button icon="check" wire:click="save">{{ __('reports_page.save') }}</x-hc.button>
                    @endif
                    @if($editable && $reportId !== null)
                        <x-hc.button variant="secondary" icon="share" wire:click="toggleShare">{{ $shared ? __('reports_page.unshare') : __('reports_page.share') }}</x-hc.button>
                        <x-hc.button variant="ghost" icon="x" wire:click="deleteReport" wire:confirm="{{ __('reports_page.delete_confirm') }}">{{ __('reports_page.delete') }}</x-hc.button>
                    @endif
                </div>
                <form class="rp-row" style="margin-block-start:12px" wire:submit="saveAs">
                    <label class="sr-only" for="rp-save-as">{{ __('reports_page.save_as_name') }}</label>
                    <input id="rp-save-as" type="text" class="hc-input" style="flex:1 1 140px;min-width:0" maxlength="160" wire:model="saveAsName" placeholder="{{ __('reports_page.save_as_name') }}">
                    <x-hc.button type="submit" variant="secondary" icon="copy">{{ $editable ? __('reports_page.save_as') : __('reports_page.copy') }}</x-hc.button>
                </form>
                <p class="hc-hint" style="margin-block-start:8px">{{ __('reports_page.text_rule') }}</p>
            </x-hc.card>

            <x-hc.card :title="__('reports_page.params')">
                <fieldset style="border:0;margin:0;padding:0" @disabled(! $editable)>
                    <legend class="hc-label">{{ __('reports_page.cities') }}</legend>
                    <div class="rp-cities">
                        @foreach($cityOptions as $id => $cityName)
                            <label wire:key="city-{{ $id }}"><input type="checkbox" class="hc-check" value="{{ $id }}" wire:model.live="cities">{{ $cityName }}</label>
                        @endforeach
                    </div>
                    <p class="hc-hint">{{ __('reports_page.cities_hint') }}</p>
                    <div class="rp-years" style="margin-block-start:10px">
                        <x-hc.field :label="__('reports_page.year_from')" for="rp-from">
                            <input id="rp-from" type="number" inputmode="numeric" min="1900" max="2100" class="hc-input" wire:model.blur="yearFrom">
                        </x-hc.field>
                        <x-hc.field :label="__('reports_page.year_to')" for="rp-to">
                            <input id="rp-to" type="number" inputmode="numeric" min="1900" max="2100" class="hc-input" wire:model.blur="yearTo">
                        </x-hc.field>
                    </div>
                </fieldset>
            </x-hc.card>

            <x-hc.card :title="__('reports_page.pages')" :subtitle="__('reports_page.page_count', ['count' => count($pages)])">
                <ol class="rp-list">
                    @foreach($pages as $i => $page)
                        <li wire:key="page-{{ $i }}-{{ md5($page['type'].($page['title'] ?? '')) }}" aria-current="{{ $i === $current ? 'true' : 'false' }}">
                            <button type="button" class="rp-pick" wire:click="selectPage({{ $i }})">{{ $i + 1 }}. {{ $this->pageLabel($page) }}</button>
                            @if($editable)
                                <button type="button" class="rp-mini" wire:click="movePage({{ $i }}, -1)" @disabled($i === 0) title="{{ __('reports_page.move_up') }}" aria-label="{{ __('reports_page.move_up') }}">↑</button>
                                <button type="button" class="rp-mini" wire:click="movePage({{ $i }}, 1)" @disabled($i === count($pages) - 1) title="{{ __('reports_page.move_down') }}" aria-label="{{ __('reports_page.move_down') }}">↓</button>
                                <button type="button" class="rp-mini" wire:click="removePage({{ $i }})" @disabled(count($pages) <= 1) title="{{ __('reports_page.remove') }}" aria-label="{{ __('reports_page.remove') }}">✕</button>
                            @endif
                        </li>
                    @endforeach
                </ol>
                @if($editable)
                    <div class="rp-row" style="margin-block-start:10px">
                        <x-hc.button variant="secondary" size="sm" icon="plus" wire:click="addPage('page')">{{ __('reports_page.add_page') }}</x-hc.button>
                        <x-hc.button variant="ghost" size="sm" icon="plus" wire:click="addPage('cover')">{{ __('reports_page.add_cover') }}</x-hc.button>
                        <x-hc.button variant="ghost" size="sm" icon="plus" wire:click="addPage('contents')">{{ __('reports_page.add_contents') }}</x-hc.button>
                    </div>
                @endif
            </x-hc.card>

            @if($editable && $currentPage !== null)
                <x-hc.card :title="__('reports_page.this_page')" wire:key="this-page-{{ $current }}">
                    <x-hc.field :label="__('reports_page.page_title')" for="rp-page-title">
                        <input id="rp-page-title" type="text" class="hc-input" maxlength="200" wire:model.blur="pages.{{ $current }}.title">
                    </x-hc.field>
                    @if($currentPage['type'] === 'cover')
                        <x-hc.field :label="__('reports_page.subtitle')" for="rp-page-sub" :hint="__('reports_page.subtitle_hint')">
                            <input id="rp-page-sub" type="text" class="hc-input" maxlength="200" wire:model.blur="pages.{{ $current }}.subtitle">
                        </x-hc.field>
                    @elseif($currentPage['type'] === 'contents')
                        <p class="hc-hint">{{ __('reports_page.contents_hint') }}</p>
                    @else
                        <p class="hc-label" style="margin-block-start:10px">{{ __('reports_page.items') }}</p>
                        @if($currentPage['items'] === [])
                            <p class="hc-hint">{{ __('reports_page.no_items') }}</p>
                        @endif
                        <div class="rp-list">
                            @foreach($currentPage['items'] as $j => $item)
                                <div class="rp-item" wire:key="item-{{ $current }}-{{ $j }}-{{ md5(json_encode($item)) }}">
                                    <div class="rp-item-head">
                                        <strong>{{ $this->itemLabel($item) }}</strong>
                                        <button type="button" class="rp-mini" wire:click="moveItem({{ $j }}, -1)" @disabled($j === 0) aria-label="{{ __('reports_page.move_up') }}" title="{{ __('reports_page.move_up') }}">↑</button>
                                        <button type="button" class="rp-mini" wire:click="moveItem({{ $j }}, 1)" @disabled($j === count($currentPage['items']) - 1) aria-label="{{ __('reports_page.move_down') }}" title="{{ __('reports_page.move_down') }}">↓</button>
                                        <button type="button" class="rp-mini" wire:click="removeItem({{ $j }})" aria-label="{{ __('reports_page.remove') }}" title="{{ __('reports_page.remove') }}">✕</button>
                                    </div>
                                    @if(in_array($item['type'], ['section', 'table', 'chart'], true))
                                        <label class="sr-only" for="rp-it-{{ $j }}">{{ __('reports_page.item_title') }}</label>
                                        <input id="rp-it-{{ $j }}" type="text" class="hc-input" maxlength="200" wire:model.blur="pages.{{ $current }}.items.{{ $j }}.title" placeholder="{{ __('reports_page.item_title') }}">
                                        @if($item['type'] !== 'section' && ! ($editing === $j && $editOptions && ($draft['mode'] ?? 'data') === 'data'))
                                            <div><x-hc.button variant="secondary" size="sm" icon="edit" wire:click="editItem({{ $j }})">{{ __('reports_page.edit_data') }}</x-hc.button></div>
                                        @elseif($item['type'] !== 'section')
                                            {{-- X6.3 R3c + X5.7 / X5.8: the data of this table or chart; applied only after ReportItemEditor and ReportDefinition accept it. --}}
                                            @php($opts = $editOptions['bySource'][$draft['source']] ?? [])
                                            <div class="rp-editor" wire:key="editor-{{ $current }}-{{ $j }}" role="group" aria-label="{{ __('reports_page.edit_data') }}">
                                                @if($draftError)<x-hc.alert type="danger">{{ $draftError }}</x-hc.alert>@endif
                                                <div class="rp-row" role="group" aria-label="{{ __('reports_page.question_kind') }}">
                                                    @foreach(\App\Services\Reports\Builder\ReportItemEditor::KINDS as $kind)
                                                        <button type="button" class="hc-chip" wire:click="$set('draft.kind', '{{ $kind }}')" aria-pressed="{{ $draft['kind'] === $kind ? 'true' : 'false' }}">{{ __('reports_page.kind.'.$kind) }}</button>
                                                    @endforeach
                                                </div>
                                                <x-hc.field :label="__('reports_page.edit_source')" for="rp-ed-source">
                                                    <select id="rp-ed-source" class="hc-select" wire:model.live="draft.source">
                                                        @foreach($editOptions['sources'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                                                    </select>
                                                </x-hc.field>
                                                @if($draft['dropped'])<p class="hc-hint">{{ __('reports_page.edit_conditions_dropped') }}</p>@endif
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
                                                <details class="rp-details" @if(($draft['where']['groups'] ?? []) !== []) open @endif>
                                                    <summary>{{ __('reports_page.conditions') }} ({{ collect($draft['where']['groups'] ?? [])->sum(fn ($g) => count($g['items'])) }})</summary>
                                                    <p class="hc-hint">{{ __('reports_page.conditions_hint') }}</p>
                                                    @if(($draft['whereOriginal'] ?? null) !== null && ($draft['filters'] ?? []) !== [])
                                                        <p class="hc-hint">{{ __('reports_page.conditions_beside', ['count' => count($draft['filters'])]) }}</p>
                                                    @endif
                                                    @include('livewire.reports-page.conditions', ['path' => 'where', 'tree' => $draft['where'], 'opts' => $opts])
                                                </details>
                                                <p class="hc-label">{{ __('reports_page.edit_measures_title') }}</p>
                                                @foreach($draft['measures'] as $m => $measure)
                                                    <div class="rp-measure" wire:key="measure-{{ $m }}">
                                                        <select class="hc-select" wire:model.live="draft.measures.{{ $m }}.type" aria-label="{{ __('report_builder.measure') }}">
                                                            @foreach($editOptions['types'] as $type)<option value="{{ $type }}">{{ __('report_builder.measure_'.$type) }}</option>@endforeach
                                                        </select>
                                                        @if(in_array($measure['type'], \App\Support\Datasets\ReportSpec::FIELD_MEASURES, true))
                                                            <select class="hc-select" wire:model="draft.measures.{{ $m }}.field" aria-label="{{ __('report_builder.measure_field') }}">
                                                                @foreach($editOptions['measureFields'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                                                            </select>
                                                        @endif
                                                        @if(\App\Services\Reports\Builder\ReportItemEditor::percentable($measure['type']))
                                                            <select class="hc-select" wire:model="draft.measures.{{ $m }}.percent" aria-label="{{ __('reports_page.edit_percent') }}">
                                                                <option value="">{{ __('reports_page.edit_no_percent') }}</option>
                                                                @foreach(\App\Support\Datasets\ReportSpec::PERCENTS as $percent)<option value="{{ $percent }}">{{ __('report_builder.percent_'.$percent) }}</option>@endforeach
                                                            </select>
                                                            @if(in_array($measure['percent'], ['total', 'column'], true))
                                                                <select class="hc-select" wire:model="draft.measures.{{ $m }}.base" aria-label="{{ __('reports_page.edit_share_base') }}">
                                                                    <option value="">{{ __('reports_page.edit_share_base_all') }}</option>
                                                                    <option value="set">{{ __('reports_page.edit_share_base_set') }}</option>
                                                                </select>
                                                            @endif
                                                        @endif
                                                        <input type="text" class="hc-input" maxlength="80" wire:model="draft.measures.{{ $m }}.label" placeholder="{{ __('reports_page.edit_measure_label') }}" aria-label="{{ __('reports_page.edit_measure_label') }}">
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
                                                    {{-- X6.3: the order of the rows --}}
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
                                                                <select id="rp-ed-sort-dir" class="hc-select" wire:model="draft.sortDir">
                                                                    <option value="desc">{{ __('reports_page.edit_sort_desc') }}</option>
                                                                    <option value="asc">{{ __('reports_page.edit_sort_asc') }}</option>
                                                                </select>
                                                            </x-hc.field>
                                                        @endif
                                                    </div>
                                                @endif
                                                @if($draft['kind'] === 'table')
                                                    <label class="rp-check"><input type="checkbox" class="hc-check" wire:model="draft.total">{{ __('reports_page.edit_total') }}</label>
                                                @else
                                                    <label class="rp-check"><input type="checkbox" class="hc-check" wire:model="draft.percent">{{ __('reports_page.edit_chart_percent') }}</label>
                                                @endif
                                                <div class="rp-row">
                                                    <x-hc.button icon="check" wire:click="applyEdit">{{ __('reports_page.edit_apply') }}</x-hc.button>
                                                    <x-hc.button variant="secondary" wire:click="cancelEdit">{{ __('reports_page.edit_cancel') }}</x-hc.button>
                                                </div>
                                            </div>
                                        @endif
                                    @elseif($item['type'] === 'note')
                                        <label class="sr-only" for="rp-it-{{ $j }}">{{ __('reports_page.note_text') }}</label>
                                        <textarea id="rp-it-{{ $j }}" class="hc-textarea" rows="2" maxlength="2000" wire:model.blur="pages.{{ $current }}.items.{{ $j }}.text"></textarea>
                                    @elseif($item['type'] === 'text')
                                        @foreach(['paragraphs', 'bullets'] as $part)
                                            <label class="hc-hint" for="rp-it-{{ $j }}-{{ $part }}">{{ __('reports_page.'.$part) }}</label>
                                            <textarea id="rp-it-{{ $j }}-{{ $part }}" class="hc-textarea" rows="{{ $part === 'paragraphs' ? 3 : 2 }}"
                                                wire:change="setLines({{ $j }}, '{{ $part }}', $event.target.value)">{{ implode("\n", $item[$part] ?? []) }}</textarea>
                                        @endforeach
                                        @if(! empty($item['numbers']))<p class="hc-hint">{{ __('reports_page.numbers_hint') }}</p>@endif
                                    @endif
                                    @if(in_array($item['type'], ['text', 'note'], true) || ($item['type'] === 'cards' && isset($item['cards'])))
                                        @if($editing === $j && $editOptions && ($draft['mode'] ?? null) === 'numbers')
                                            @include('livewire.reports-page.numbers')
                                        @else
                                            <div><x-hc.button variant="secondary" size="sm" icon="edit" wire:click="editNumbers({{ $j }})">{{ $item['type'] === 'cards' ? __('reports_page.edit_cards') : __('reports_page.edit_numbers') }}</x-hc.button></div>
                                        @endif
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        <div class="rp-row" style="margin-block-start:10px">
                            <x-hc.button variant="secondary" size="sm" icon="plus" wire:click="addItem('section')">{{ __('reports_page.add_section') }}</x-hc.button>
                            <x-hc.button variant="secondary" size="sm" icon="plus" wire:click="addItem('text')">{{ __('reports_page.add_text') }}</x-hc.button>
                            <x-hc.button variant="secondary" size="sm" icon="plus" wire:click="addItem('note')">{{ __('reports_page.add_note') }}</x-hc.button>
                        </div>
                    @endif
                </x-hc.card>
            @endif

            <x-hc.card :title="__('reports_page.download')">
                @if($canExport)
                    <div class="rp-row" role="group" aria-label="{{ __('reports_page.download') }}">
                        <x-hc.button variant="secondary" size="sm" icon="printer" wire:click="download('print')">{{ __('reports_page.pdf') }}</x-hc.button>
                        @foreach(['pptx', 'docx', 'xlsx'] as $format)
                            <x-hc.button variant="secondary" size="sm" icon="download" wire:click="download('{{ $format }}')">{{ __('reports_page.'.$format) }}</x-hc.button>
                        @endforeach
                    </div>
                    <p class="hc-hint" style="margin-block-start:8px">{{ __('reports_page.download_hint') }}</p>
                @else
                    <p class="hc-hint">{{ __('reports_page.no_export') }}</p>
                @endif
            </x-hc.card>
        </aside>
    </div>
</div>
