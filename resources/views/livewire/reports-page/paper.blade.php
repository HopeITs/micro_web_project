{{-- One open report: its tools above, then one paper with its title, its pages one under another, and what may be added at the end. --}}
@php($basket = $templateKey === \App\Services\Reports\Saved\ReportBasket::KEY)
@php($empty = collect($pages)->every(fn ($p) => ($p['type'] ?? null) === 'cover' || (($p['type'] ?? null) === 'page' && ($p['items'] ?? []) === [])))
<div class="rpt-bar">
    <button type="button" class="hc-l-btn" wire:click="closeReport" data-reports-back><x-hc.icon name="arrow" :size="16" class="hc-back-icon"/>{{ __('data.reports_title') }}</button>
    @if($editable)
        <span class="rpt-state" aria-live="polite">
            <span wire:loading.delay>{{ __('reports_page.saving') }}</span>
            <span wire:loading.delay.remove>{{ $dirty ? __('reports_page.not_saved_state') : __('reports_page.autosaved') }}@if($shared) · {{ __('reports_page.state_shared') }}@endif</span>
        </span>
    @else
        <span class="rpt-state">{{ __('reports_page.state_read_only', ['name' => $owner]) }}</span>
    @endif
    <div class="rpt-acts">
        @if($canExport)
            @foreach(['docx', 'pptx', 'xlsx'] as $format)
                <button type="button" class="hc-l-btn" wire:click="download('{{ $format }}')" title="{{ __('reports_page.download_hint_'.$format) }}. {{ __('reports_page.download_scope') }}" data-format="{{ $format }}"><x-hc.icon name="download" :size="17"/>{{ __('reports_page.'.$format) }}</button>
            @endforeach
            <x-hc.button icon="printer" wire:click="download('print')" title="{{ __('reports_page.download_hint_print') }}" data-format="print">{{ __('reports_page.download_print') }}</x-hc.button>
        @endif
        @if($editable)
            <div class="hc-l-more" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.stop="open = false; $refs.b.focus()">
                <button type="button" class="hc-l-btn is-icon" x-ref="b" x-on:click="open = ! open" x-bind:aria-expanded="open ? 'true' : 'false'" aria-controls="rp-more" aria-label="{{ __('reports_page.more_actions') }}" title="{{ __('reports_page.more_actions') }}"><span aria-hidden="true">⋮</span></button>
                <div id="rp-more" class="hc-l-menu is-more rpt-more" x-show="open" x-cloak>
                    <button type="button" wire:click="toggleShare" x-on:click="open = false" title="{{ __('reports_page.share_hint') }}">{{ $shared ? __('reports_page.unshare') : __('reports_page.share') }}</button>
                    <form class="rpt-copy" wire:submit="saveAs">
                        <label class="hc-l-menu-title" for="rp-copy-name">{{ __('reports_page.make_copy') }}</label>
                        <input id="rp-copy-name" type="text" class="hc-input" maxlength="160" wire:model="saveAsName" placeholder="{{ __('reports_page.copy_name') }}">
                        <button type="submit" class="hc-l-apply">{{ __('reports_page.copy_go') }}</button>
                    </form>
                    @if($basket)
                        <button type="button" wire:click="startNew" wire:confirm="{{ __('basket.start_new_hint') }}" x-on:click="open = false" data-basket-new>{{ __('basket.start_new') }}</button>
                    @endif
                    <button type="button" class="rpb-danger" wire:click="deleteReport" wire:confirm="{{ __('reports_page.delete_confirm') }}">{{ __('reports_page.delete') }}</button>
                </div>
            </div>
        @else
            <button type="button" class="hc-l-btn" wire:click="saveAs"><x-hc.icon name="copy" :size="17"/>{{ __('reports_page.copy_mine') }}</button>
        @endif
    </div>
</div>
@unless($canExport)<p class="hc-l-note rpt-gap">{{ __('reports_page.no_export') }}</p>@endunless

@if($error && $askPage === null)
    <x-hc.alert type="danger" class="rpb-alert" wire:key="rp-err">{{ $conflict ? __('reports_page.conflict') : $error }}</x-hc.alert>
    @if($editable && ($conflict || $dirty))
        <div class="rpb-row rpb-alert">
            @if($conflict)
                <button type="button" class="hc-l-btn" wire:click="saveOver">{{ __('reports_page.conflict_keep_mine') }}</button>
                <button type="button" class="hc-l-btn" wire:click="reloadSaved">{{ __('reports_page.conflict_reload') }}</button>
            @else
                <button type="button" class="hc-l-btn" wire:click="save">{{ __('reports_page.retry') }}</button>
            @endif
        </div>
    @endif
@endif

@php($summary = $cities === [] ? __('reports_page.all_my_cities') : (count($cities) <= 2 ? implode('، ', array_map(fn ($c) => $cityOptions[(int) $c] ?? $c, $cities)) : __('reports_page.n_cities', ['count' => count($cities)])))
<div class="rpt-scope" role="group" aria-label="{{ __('reports_page.covers') }}">
    <span>{{ __('reports_page.covers') }}</span>
    <div class="rpb-menu-wrap" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
        <button type="button" class="hc-l-btn" x-on:click="open = ! open" x-bind:aria-expanded="open ? 'true' : 'false'" aria-controls="rp-cities" @disabled(! $editable)
            aria-label="{{ __('reports_page.cities').': '.$summary }}">{{ $summary }} <span aria-hidden="true">▾</span></button>
        <div id="rp-cities" class="rpb-menu rpb-cities" x-show="open" x-cloak>
            <fieldset>
                <legend class="hc-hint">{{ __('reports_page.cities_hint') }}</legend>
                @foreach($cityOptions as $id => $cityName)
                    <label class="rp-check" wire:key="city-{{ $id }}"><input type="checkbox" class="hc-check" value="{{ $id }}" wire:model.live="cities">{{ $cityName }}</label>
                @endforeach
            </fieldset>
        </div>
    </div>
    <span class="rpt-years" title="{{ __('reports_page.covers_hint') }}">
        <label for="rp-from">{{ __('reports_page.year_from_short') }}</label>
        <input id="rp-from" type="number" inputmode="numeric" min="1900" max="2100" class="hc-input" wire:model.live.blur="yearFrom" placeholder="{{ __('reports_page.any_year') }}" @disabled(! $editable)>
        <label for="rp-to">{{ __('reports_page.year_to_short') }}</label>
        <input id="rp-to" type="number" inputmode="numeric" min="1900" max="2100" class="hc-input" wire:model.live.blur="yearTo" placeholder="{{ __('reports_page.any_year') }}" @disabled(! $editable)>
    </span>
    @if(count($pages) > 2)
        <details class="rpt-pages" wire:ignore.self>
            <summary>{{ __('reports_page.order_of', ['count' => count($pages)]) }}</summary>
            <ol @if($editable) x-data="basketSort({{ $rev }})" @endif wire:key="pages-{{ $rev }}">
                @foreach($pages as $p => $page)
                    <li class="hc-basket-item" data-key="{{ $p }}" wire:key="nav-{{ $rev }}-{{ $p }}">
                        @if($editable)<span class="hc-basket-handle" title="{{ __('basket.drag') }}" aria-hidden="true">⋮⋮</span>@endif
                        <a href="#rp-page-{{ $p }}">{{ $p + 1 }}. {{ $this->pageLabel($page) }}</a>
                    </li>
                @endforeach
            </ol>
        </details>
    @endif
</div>

{{-- The report styles; filled by the browser with the first figure computed after the page when none was kept yet. --}}
<style id="rp-fig-css">{!! $figures['css'] !!}</style>
<article class="rpt-paper" wire:loading.class="hc-loading" wire:target="cities,yearFrom,yearTo" x-data="rpFigures">
    <h1 class="rpt-name">
        @if($editable)
            <span class="sr-only">{{ $name }}</span>
            <input id="rp-name" type="text" maxlength="160" wire:model.live.blur="name" aria-label="{{ __('reports_page.name') }}" data-basket-title>
        @else
            {{ $name }}
        @endif
    </h1>
    @if($previewError)
        <x-hc.alert type="warning">{{ __('reports_page.preview_failed') }} {{ $previewError }}</x-hc.alert>
    @endif
    @foreach($pages as $p => $page)
        @include('livewire.reports-page.sheet')
    @endforeach

    @if($editable)
        <section class="rpt-add" aria-labelledby="rpt-add">
            <h2 class="rpt-h2" id="rpt-add">{{ $empty ? __('reports_page.first_result') : __('reports_page.next_result') }}</h2>
            <div class="rpt-ways">
                <button type="button" class="hc-l-btn" wire:click="chooseFromData" title="{{ __('reports_page.add_from_data_hint') }}">{{ __('reports_page.add_from_data') }}</button>
                @if($askPage === null)
                    <form class="rpb-ask-form" wire:submit="ask">
                        <label class="sr-only" for="rp-ask-end">{{ __('reports_page.ask_label') }}</label>
                        <input id="rp-ask-end" type="text" class="hc-input" maxlength="300" wire:model="question" placeholder="{{ __('reports_page.ask_placeholder') }}" autocomplete="off">
                        <button type="submit" class="hc-l-btn">{{ __('reports_page.ask_add') }}</button>
                    </form>
                    @if($error === __('reports_page.question_not_understood'))<p class="rpb-err" role="alert">{{ $error }}</p>@endif
                @endif
            </div>
            @if($scratch && $scratch['sources'] !== [])
                <details class="rpt-more-ways" @if($empty) open @endif>
                    <summary>{{ __('reports_page.scratch') }}</summary>
                    @include('livewire.reports-page.scratch')
                </details>
            @endif
            <p class="rpt-also">
                <span class="hc-l-note">{{ __('reports_page.also_add') }}</span>
                <button type="button" class="hc-l-link" wire:click="addPage('page')">{{ __('reports_page.new_page_button') }}</button>
                <button type="button" class="hc-l-link" wire:click="addPage('cover')">{{ __('reports_page.add_cover') }}</button>
                <button type="button" class="hc-l-link" wire:click="addPage('contents')">{{ __('reports_page.add_contents') }}</button>
            </p>
            <p class="hc-l-note">{{ __('reports_page.text_rule') }}</p>
        </section>
    @endif
</article>
