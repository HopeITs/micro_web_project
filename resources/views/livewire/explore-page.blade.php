{{--
    X6.1 (approved 30 Nov 2026): the "Data" page is one table. Head: the source as the title, the counts, "Report" and "Download".
    Then the application path as tabs, one box that searches and takes questions, the cities, the side panel of filters and the columns;
    every applied filter is a chip, and each column filters under its header.
    X6.4 (owner, 3 Dec 2026): this page only searches, filters and downloads. The pivot, the chart, the statistics axes and the ready
    questions are the quick summary under Reports (livewire/report-summary); "Turn this result into a report" opens it with this state.
    W4: this is the «سجلات» mode of «البحث الذكي». The head (source, the one box and its chips, cities, the view switch, saved views,
    save, add to a report, download) is smart-search/head, shared with the workbench, so nothing is drawn twice.
--}}
@php
    $chips = $filterBar['chips'];
    $canDownload = $downloads['seen'] || $downloads['all'] || $downloads['forms'];
    $total = $show === 'list' ? $rowsPage->total() : (int) $kpis['count'];
    $mix = route('explore.index', array_filter(['locale' => app()->getLocale(), 'ds' => 'all', 'g' => $source, 'sf' => $chosenCities !== [] ? ['city' => array_values($chosenCities)] : null]));
@endphp
<div class="hc-data" x-on:hc-open-download.window="downloadOpen = true" x-data="{
        downloadOpen: false, picked: { n: 0, sums: [] },
        fmt(v) { return Number(v).toLocaleString('en-US', { maximumFractionDigits: 2 }); },
        recalc() {
            const sums = {}; let n = 0;
            this.$root.querySelectorAll('input.hc-pick:checked').forEach(box => {
                n++;
                JSON.parse(box.closest('tr').dataset.sel || '[]').forEach(([label, value, cur]) => { const k = label + '|' + cur; sums[k] = sums[k] || { l: label, c: cur, t: 0 }; sums[k].t += value; });
            });
            this.picked = { n, sums: Object.values(sums) };
        },
        clearPicked() { this.$root.querySelectorAll('input.hc-pick:checked, input.hc-pick-all:checked').forEach(i => i.checked = false); this.recalc(); }
    }" x-init="window.Livewire && Livewire.hook('commit', ({ succeed }) => succeed(() => queueMicrotask(() => recalc())))">
    @include('smart-search.head')

    {{-- Totals follow the source and every filter; the projects page shows project figures only, a loan list shows loan money. Ticked rows
         (this page) are added up in the bar under it, never across currencies. --}}
    @php
        $fmtN = fn ($n) => number_format($n, fmod((float) $n, 1.0) === 0.0 ? 0 : 2);
        $figures = [];
        if ($reach !== null) {
            $figures[] = ['key' => 'projects', 'value' => $reach['projects'], 'label' => __('hc.reach_projects'), 'hint' => __('hc.reach_projects_def')];
            $figures[] = ['key' => 'beneficiaries', 'value' => $reach['beneficiaries'], 'label' => __('hc.reach_beneficiaries'), 'hint' => __('hc.reach_beneficiaries_def')];
            $figures[] = ['key' => 'reached', 'value' => $reach['reached'], 'label' => __('hc.reach_reached'), 'hint' => __('hc.reach_reached_def')];
            foreach ($fundedTotals as $t) { $figures[] = ['key' => null, 'value' => $t['total'], 'label' => $t['label'], 'hint' => $t['hint']]; }
        } else {
            $figures[] = ['key' => null, 'value' => $kpis['count'], 'label' => __('explore.kpi_count'), 'hint' => null];
            foreach ($kpis['money'] as $m) { $figures[] = ['key' => null, 'value' => $m['total'], 'label' => $m['label'].' · '.$m['currency'], 'hint' => null]; }
        }
    @endphp
    <div class="hc-figures" role="group" aria-label="{{ __('explore.kpis') }}" data-figures>
        @foreach($figures as $f)
            <div class="hc-fig" @if($f['hint']) title="{{ $f['hint'] }}" @endif>
                <strong class="num" @if($f['key']) data-reach="{{ $f['key'] }}" @endif>{{ $fmtN($f['value']) }}</strong>
                <span>{{ $f['label'] }}</span>
            </div>
        @endforeach
    </div>
    <div class="hc-figures hc-picked" x-show="picked.n > 0" x-cloak role="status" data-picked>
        <div class="hc-fig"><strong class="num" x-text="picked.n"></strong><span>{{ __('data.picked') }}</span></div>
        <template x-for="s in picked.sums" :key="s.l + s.c"><div class="hc-fig"><strong class="num" x-text="fmt(s.t)"></strong><span x-text="s.l + (s.c ? ' · ' + s.c : '')"></span></div></template>
        <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" x-on:click="clearPicked()">{{ __('data.picked_clear') }}</button>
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

        @if($show === 'list')
            <div class="hc-data-bar hc-ss-columns">
                <x-hc.column-picker :picker="$columnPicker" :export="false"/>
            </div>
        @endif

        @if($error)
            <x-hc.alert type="warning" class="hc-data-error">{{ $error }}</x-hc.alert>
        @endif

        @if($show === 'list')
            {{-- The table stays when nothing matches, so the filters under its headers stay in reach. --}}
            <div class="hc-table-wrap" wire:loading.class="opacity-60">
                <x-hc.data-table :rows="$rowsPage" :table="$table" :filters="$columnFilters" :selectable="true" :sum="array_values(array_map(fn ($f) => $f->key, array_filter($this->dataset()->measurable(), fn ($f) => $f->type === 'money')))" :currency="$currencyAlias"/>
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
