{{-- X5.6 "All data": choose groups and columns, filter them together, preview a group in pages, download one file. --}}
<div>
    @php
        $mainSources = array_map(fn ($s) => $s['label'], $sections[''] ?? []);
        $searchSources = array_map(fn ($items) => array_map(fn ($s) => $s['label'], $items), array_diff_key($sections, ['' => 1]));
        $status = $progress['status'] ?? null;
    @endphp
    <x-hc.card :flush="true" class="hc-ws-top" style="margin-block-end:16px">
        @include('explore.partials.sources', ['datasets' => $mainSources, 'searchSources' => $searchSources, 'source' => 'all', 'inSearch' => false, 'links' => true])
        <p class="hc-hint hc-all-intro">{{ __('data.all.intro') }}</p>
    </x-hc.card>

    <x-hc.card :flush="true" style="margin-block-end:16px">
        <div class="hc-toolbar" style="align-items:center">
            <h2 class="hc-all-h">{{ __('data.all.groups_title') }}</h2>
            <span class="muted" aria-live="polite">{{ __('data.all.chosen', ['count' => count($selected), 'total' => count($labels)]) }}</span>
            <div class="hc-all-actions">
                <x-hc.button variant="secondary" size="sm" wire:click="selectAllGroups">{{ __('data.all.select_all') }}</x-hc.button>
                <x-hc.button variant="ghost" size="sm" wire:click="selectNoGroups" :disabled="$selected === []">{{ __('data.all.select_none') }}</x-hc.button>
            </div>
        </div>
        <div class="hc-all-groups">
            @foreach($sections as $section => $items)
                <fieldset class="hc-all-section" wire:key="section-{{ $section === '' ? 'main' : $section }}">
                    <legend>{{ $section === '' ? __('data.all.main') : __('data.source_groups.'.$section) }}</legend>
                    @foreach($items as $key => $item)
                        <label class="hc-all-check" wire:key="group-{{ $key }}" data-group="{{ $key }}">
                            <input type="checkbox" @checked(in_array($key, $selected, true)) wire:click="toggleGroup('{{ $key }}')">
                            <span>{{ $item['label'] }}</span>
                            @unless($item['export'])<span class="hc-view-tag">{{ __('data.all.view_only') }}</span>@endunless
                            @if(isset($counts[$key]) && in_array($key, $selected, true))<small class="num">{{ number_format($counts[$key]) }}</small>@endif
                        </label>
                    @endforeach
                </fieldset>
            @endforeach
        </div>
    </x-hc.card>

    <x-hc.card :flush="true" style="margin-block-end:16px">
        <div class="hc-toolbar" style="align-items:center">
            <h2 class="hc-all-h">{{ __('data.all.filters_title') }}</h2>
            @if($filters !== [])
                <div class="hc-all-actions"><x-hc.button variant="ghost" size="sm" icon="x" wire:click="clearFilters">{{ __('data.all.clear') }}</x-hc.button></div>
            @endif
        </div>
        <div class="hc-toolbar">
            @if(count($options['city']) > 1)
                <div class="hc-chips hc-city-chips" role="group" aria-label="{{ __('data.all.filter.city') }}">
                    <span class="hc-label">{{ __('data.all.filter.city') }}</span>
                    @foreach($options['city'] as $id => $label)
                        <button type="button" class="hc-chip" wire:key="all-city-{{ $id }}" wire:click="toggleFilter('city', '{{ $id }}')" aria-pressed="{{ in_array((string) $id, $filters['city'] ?? [], true) ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
            <div class="hc-chips hc-all-stages" role="group" aria-label="{{ __('data.all.filter.stage') }}">
                <span class="hc-label">{{ __('data.all.filter.stage') }}</span>
                @foreach($options['stage'] as $value => $label)
                    <button type="button" class="hc-chip" wire:key="all-stage-{{ $value }}" wire:click="toggleFilter('stage', '{{ $value }}')" aria-pressed="{{ in_array((string) $value, $filters['stage'] ?? [], true) ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
        </div>
        <div class="hc-toolbar hc-all-filters">
            @foreach(['state', 'donor', 'project_type'] as $filter)
                @php
                    $chosen = $filters[$filter] ?? [];
                @endphp
                <details class="hc-all-pick" wire:key="pick-{{ $filter }}" wire:ignore.self>
                    <summary @class(['hc-chip', 'is-set' => $chosen !== []])>{{ __('data.all.filter.'.$filter) }}@if($chosen !== []) <span class="num">({{ count($chosen) }})</span>@endif <span aria-hidden="true">▾</span></summary>
                    <div class="hc-all-options" role="group" aria-label="{{ __('data.all.filter.'.$filter) }}">
                        @forelse($options[$filter] as $value => $label)
                            <label wire:key="opt-{{ $filter }}-{{ $value }}">
                                <input type="checkbox" @checked(in_array((string) $value, $chosen, true)) wire:click="toggleFilter('{{ $filter }}', '{{ $value }}')">
                                <span>{{ $label }}</span>
                            </label>
                        @empty
                            <p class="hc-hint">{{ __('hc.not_set') }}</p>
                        @endforelse
                    </div>
                </details>
            @endforeach
            @foreach(['request', 'fund'] as $kind)
                <fieldset class="hc-all-years" wire:key="years-{{ $kind }}">
                    <legend>{{ __('data.all.'.$kind.'_years') }}</legend>
                    @foreach(['from', 'to'] as $side)
                        <label><span>{{ __('data.all.'.$side) }}</span>
                            <input class="hc-input num ltr" type="number" inputmode="numeric" min="{{ \App\Support\SharedFilters::MIN_YEAR }}" max="{{ \App\Support\SharedFilters::MAX_YEAR }}" step="1"
                                   wire:model.live.debounce.600ms="filters.{{ $kind }}_{{ $side }}" aria-label="{{ __('data.all.filter.'.$kind.'_'.$side) }}">
                        </label>
                    @endforeach
                </fieldset>
            @endforeach
        </div>
        <div class="hc-all-notes">
            <p class="hc-hint">{{ __('data.all.filters_note') }}</p>
            @if($cityOnly !== [])<p class="hc-hint" data-city-only>{{ __('data.all.city_only', ['names' => implode('، ', $cityOnly)]) }}</p>@endif
        </div>
    </x-hc.card>

    <x-hc.card :flush="true" style="margin-block-end:16px">
        <div class="hc-downbar" role="group" aria-label="{{ __('data.all.download_title') }}" data-all-download style="border-block-start:0">
            <span class="hc-downbar-title"><x-hc.icon name="download" :size="16"/>{{ __('data.all.download_title') }}</span>
            @if($exportable === [])
                <span class="muted">{{ $selected === [] ? __('data.all.empty_choice') : __('data.all.nothing_to_download') }}</span>
            @elseif($token === null)
                <div class="hc-export" role="group" aria-label="{{ __('data.all.download_title') }}">
                    <x-hc.button variant="primary" size="sm" wire:click="prepare('xlsx')" wire:loading.attr="disabled" wire:target="prepare">{{ __('data.all.excel') }}</x-hc.button>
                    <x-hc.button variant="secondary" size="sm" wire:click="prepare('csv')" wire:loading.attr="disabled" wire:target="prepare">{{ __('data.all.csv') }}</x-hc.button>
                </div>
                @if(in_array($status, ['taken', 'gone'], true))<span class="muted" role="status">{{ __('data.all.'.$status) }}</span>@endif
            @endif
            @if($token !== null && $status !== 'ready')
                {{-- Each poll does one step of the work; keep-alive: a tab in the background goes on preparing. --}}
                <div class="hc-all-progress" wire:poll.keep-alive.1s="step" role="status" aria-live="polite" data-status="{{ $status }}">
                    <div class="hc-progress" aria-hidden="true"><span style="width:{{ (int) round(100 * (($progress['finished'] ?? 0) + (($progress['total'] ?? 0) > 0 ? ($progress['done'] ?? 0) / $progress['total'] : 0)) / max(1, $progress['groups'] ?? 1)) }}%"></span></div>
                    <span>
                        @if($status === 'assembling')
                            {{ __('data.all.assembling') }}
                        @else
                            {{ __('data.all.preparing', ['done' => $progress['finished'] ?? 0, 'total' => $progress['groups'] ?? 0, 'rows' => number_format($progress['rows'] ?? 0)]) }}
                            @if(($progress['group'] ?? null) !== null) · {{ $labels[$progress['group']] ?? '' }}@endif
                        @endif
                    </span>
                    <x-hc.button variant="ghost" size="sm" wire:click="cancel">{{ __('data.all.cancel') }}</x-hc.button>
                </div>
            @elseif($token !== null)
                <div class="hc-all-ready" role="status" data-status="ready">
                    <span>{{ __('data.all.ready', ['rows' => number_format($progress['rows'] ?? 0)]) }}</span>
                    <x-hc.button variant="primary" size="sm" icon="download" wire:click="download">{{ __('data.all.download') }}</x-hc.button>
                    <x-hc.button variant="ghost" size="sm" wire:click="cancel">{{ __('data.all.cancel') }}</x-hc.button>
                </div>
                <p class="hc-hint">{{ __('data.all.ready_hint') }}</p>
            @endif
            @if($withoutExport !== [])<p class="hc-hint">{{ __('data.all.no_export', ['names' => implode('، ', $withoutExport)]) }}</p>@endif
            <p class="hc-hint">{{ __('data.all.download_hint') }}</p>
        </div>
    </x-hc.card>

    @if($previewDataset === null)
        <x-hc.empty :title="__('data.all.empty_choice')" icon="table"/>
    @else
        <x-hc.card :flush="true">
            <div class="hc-toolbar" style="align-items:center">
                <h2 class="hc-all-h">{{ __('data.all.preview') }}</h2>
                <div class="hc-chips" role="group" aria-label="{{ __('data.all.preview') }}">
                    @foreach($selected as $key)
                        <button type="button" class="hc-chip" wire:key="preview-{{ $key }}" wire:click="showGroup('{{ $key }}')" aria-pressed="{{ $preview === $key ? 'true' : 'false' }}">{{ $labels[$key] }} ({{ number_format($counts[$key] ?? 0) }})</button>
                    @endforeach
                </div>
            </div>
            <div class="hc-toolbar" style="align-items:center">
                <details class="hc-all-pick" wire:key="columns-{{ $preview }}" wire:ignore.self>
                    <summary class="hc-chip"><x-hc.icon name="menu" :size="14"/>{{ __('data.all.columns', ['count' => count($previewColumns), 'total' => count($previewDataset->columns())]) }}</summary>
                    <div class="hc-all-options" role="group" aria-label="{{ __('data.all.columns_title', ['group' => $labels[$preview]]) }}">
                        <div class="hc-all-actions">
                            <x-hc.button variant="ghost" size="sm" wire:click="allColumns('{{ $preview }}')">{{ __('data.all.columns_all') }}</x-hc.button>
                            <x-hc.button variant="ghost" size="sm" wire:click="mainColumns('{{ $preview }}')">{{ __('data.all.columns_main') }}</x-hc.button>
                        </div>
                        @foreach($previewDataset->columns() as $column => $field)
                            <label wire:key="column-{{ $preview }}-{{ $column }}">
                                <input type="checkbox" @checked(in_array($column, $previewColumns, true)) wire:click="toggleColumn('{{ $preview }}', '{{ $column }}')">
                                <span>{{ $field->label() }}</span>
                                @if($field->sensitive)<span class="hc-view-tag">{{ __('hc.columns_sensitive') }}</span>@endif
                            </label>
                        @endforeach
                    </div>
                </details>
                <span class="muted">{{ __('data.all.preview_cities', ['names' => $cityNames !== '' ? $cityNames : '—']) }}</span>
                <span class="muted" style="margin-inline-start:auto" aria-live="polite">{{ __('hc.results', ['count' => number_format($rowsPage->total())]) }}</span>
            </div>
            <div class="hc-table-wrap" wire:loading.class="opacity-60" wire:target="showGroup,previousPage,nextPage,perPage,toggleColumn,toggleFilter">
                @if($rowsPage->isEmpty())
                    <x-hc.empty :title="__('hc.no_results')">{{ __('hc.no_results_hint') }}</x-hc.empty>
                @else
                    <x-hc.data-table :rows="$rowsPage" :table="$table"/>
                @endif
            </div>
            @if($rowsPage->total() > \App\Livewire\AllData::PER_PAGE_CHOICES[0])
                <div class="hc-pagination">
                    <span>{{ __('hc.page', ['page' => $rowsPage->currentPage(), 'pages' => $rowsPage->lastPage()]) }}</span>
                    <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span>
                        <select class="hc-select" wire:model.live="perPage">
                            @foreach(\App\Livewire\AllData::PER_PAGE_CHOICES as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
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
    @endif
</div>
