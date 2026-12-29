{{--
    W4 «البحث الذكي» (App\Support\SmartSearch): the one head of the screen, drawn by the workbench (/analyze: «جدول», «رسم») and by the
    records list (/explore: «سجلات»), so each control is on screen once whatever the mode. Top to bottom: the title with «المحفوظة» and
    «حفظ»; the source (chosen once); ONE box where the person types in words (read by the ask parser: what it understands becomes chips,
    plain words search) with the chips, «+ فلتر» and the cities; then the view switch, «أضف إلى تقرير» and the one download.
    Needs $head (the component's smartHead()) and $reportMenu. The window event `hc-open-filters` opens the filters panel;
    `hc-open-download` asks the records list for its download dialog.
--}}
@php
    $mode = $head['mode'];
    $chips = $head['chips'];
    $views = $head['views'];
    $active = $views['active'] ?? null;
    $filtered = $chips !== [] || $head['search'] !== '' || $head['chosen'] !== [];
    $modeIcons = ['table' => 'table', 'chart' => 'chart', 'records' => 'clipboard'];
@endphp
<div class="hc-ss" x-data="{ filtersOpen: false, savedOpen: false, saveOpen: false, words: '' }" x-on:hc-open-filters.window="filtersOpen = true" data-smart-head="{{ $mode }}" data-list-bar="lb-{{ $this->getId() }}">
    <div class="hc-ss-top">
        {{-- The page or its «التقارير» tab already names the screen; the heading is for screen readers only. --}}
        @if($mode !== 'records')<h2 class="sr-only">{{ __('data.tab.analysis') }}</h2>@endif
        <div class="hc-ss-top-actions">
            <x-hc.button variant="secondary" size="sm" icon="layers" x-on:click="savedOpen = true" aria-haspopup="dialog" data-open="saved">{{ __('smart.saved') }}</x-hc.button>
            <x-hc.button variant="secondary" size="sm" icon="check" x-on:click="saveOpen = true" aria-haspopup="dialog" data-open="save">{{ __('smart.save') }}@if($active) <span class="hc-ss-active-name">· {{ $active['name'] }}</span>@endif</x-hc.button>
        </div>
    </div>

    <x-hc.card :flush="true" class="hc-ss-card">
        <div class="hc-ss-source">
            @include('explore.partials.sources', ['source' => $head['source'], 'datasets' => $head['sources']['datasets'], 'searchSources' => $head['sources']['searchSources'], 'summary' => $head['summary'], 'coveredBy' => $head['coveredBy'] ?? null])
        </div>

        {{-- The one box: words become filters (chips); words it cannot read stay a search (a chip too). --}}
        <form class="hc-ss-ask" x-on:submit.prevent="if (words.trim() !== '') $wire.askWords(words).then(() => { words = '' })" role="search">
            <label class="sr-only" for="ss-q-{{ $this->getId() }}">{{ __('smart.ask_label') }}</label>
            <div class="hc-search-input">
                <x-hc.icon name="search" :size="18"/>
                <input id="ss-q-{{ $this->getId() }}" class="hc-input" type="search" x-model="words" maxlength="{{ \App\Services\Ask\AskService::MAX_LENGTH }}" placeholder="{{ $head['placeholder'] }}" title="{{ __('hc.search_multi_hint') }}" autocomplete="off" data-smart-ask
                       x-on:paste="const t = ($event.clipboardData || window.clipboardData).getData('text'); if (/[\r\n]/.test(t)) { $event.preventDefault(); $el.setRangeText(t.split(/[\r\n]+/).map(s => s.trim()).filter(Boolean).join(', '), $el.selectionStart, $el.selectionEnd, 'end'); $el.dispatchEvent(new Event('input', { bubbles: true })); }">
            </div>
            <x-hc.button type="submit" size="sm" icon="spark" data-ask="search">{{ __('smart.ask_button') }}</x-hc.button>
        </form>

        <div class="hc-applied hc-ss-chips" role="group" aria-label="{{ __('hc.filters') }}">
            @if($head['search'] !== '')
                <span class="hc-filter-chip" wire:key="ss-search">
                    <span class="hc-filter-chip-main"><span class="hc-filter-chip-field">{{ __('smart.search_chip') }}:</span> <span>{{ $head['search'] }}</span></span>
                    <button type="button" class="hc-filter-chip-x" wire:click="clearSearch" aria-label="{{ __('smart.search_remove') }}" title="{{ __('smart.search_remove') }}" data-clear-search><x-hc.icon name="x" :size="14"/></button>
                </span>
            @endif
            @foreach($chips as $chip)
                <span class="hc-filter-chip" wire:key="ss-applied-{{ $chip['key'] }}">
                    <button type="button" class="hc-filter-chip-main" x-on:click="filtersOpen = true; $wire.openFilter({{ \Illuminate\Support\Js::from($chip['key']) }})">
                        <span class="hc-filter-chip-field">{{ $chip['label'] }}:</span> <span>{{ $chip['summary'] }}</span>
                    </button>
                    <button type="button" class="hc-filter-chip-x" wire:click="removeFilter({{ \Illuminate\Support\Js::from($chip['key']) }})" aria-label="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}" title="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}"><x-hc.icon name="x" :size="14"/></button>
                </span>
            @endforeach
            <button type="button" class="hc-chip hc-ss-add" x-on:click="filtersOpen = true" aria-haspopup="dialog" data-open="filters"><x-hc.icon name="plus" :size="14"/>{{ __('smart.add_filter') }}</button>
            @if(count($head['cities']) > 1)
                <div class="hc-filter-add" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.stop="open = false">
                    <button type="button" class="hc-chip" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="true" data-open="cities">
                        <x-hc.icon name="map" :size="14"/>{{ $head['chosen'] === [] ? __('data.all_cities') : (count($head['chosen']) === 1 ? ($head['cities'][$head['chosen'][0]] ?? __('data.cities_count', ['count' => 1])) : __('data.cities_count', ['count' => count($head['chosen'])])) }} <span aria-hidden="true">▾</span>
                    </button>
                    <div class="hc-dropdown hc-city-menu" x-show="open" x-cloak role="group" aria-label="{{ __('hc.cities') }}">
                        @foreach($head['cities'] as $cityId => $label)
                            <label class="hc-city-check" wire:key="ss-city-{{ $head['source'] }}-{{ $cityId }}">
                                <input type="checkbox" @checked(in_array((string) $cityId, $head['chosen'], true)) wire:click="toggleCity({{ (int) $cityId }})"> <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>
            @endif
            @if($head['showTotal'] ?? true)<span class="hc-list-bar-count muted" aria-live="polite" data-total>{{ __('hc.results', ['count' => number_format($head['total'])]) }}</span>@endif
            @if($filtered)
                <x-hc.button variant="ghost" size="sm" icon="x" wire:click="clearFilters">{{ __('hc.clear') }}</x-hc.button>
            @endif
        </div>
        @if($head['askNote'] !== '')
            <p class="hc-hint hc-data-note" role="status" data-ask-note>{{ $head['askNote'] }}</p>
        @endif
    </x-hc.card>

    <div class="hc-ss-bar">
        @include('smart-search.switch', ['current' => 'summary'])
        <div class="hc-chips hc-ss-modes" role="group" aria-label="{{ __('smart.view') }}">
            @foreach(\App\Support\SmartSearch::MODES as $m)
                <button type="button" class="hc-chip" @if($m !== $mode) wire:click="setMode('{{ $m }}')" @endif aria-pressed="{{ $m === $mode ? 'true' : 'false' }}" data-mode="{{ $m }}"><x-hc.icon :name="$modeIcons[$m]" :size="15"/>{{ __('smart.mode_'.$m) }}</button>
            @endforeach
        </div>
        <div class="hc-data-actions">
            @include('explore.partials.add-to-report')
            @if($head['export'] === 'pivot')
                <div class="hc-filter-add" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.stop="open = false">
                    <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="menu" data-export="pivot"><x-hc.icon name="download" :size="18"/>{{ __('smart.download') }}</button>
                    <div class="hc-dropdown hc-filter-menu" x-show="open" x-cloak role="menu">
                        <button type="button" role="menuitem" wire:click="exportPivot('xlsx')" @click="open = false">{{ __('hc.export_xlsx') }}</button>
                        <button type="button" role="menuitem" wire:click="exportPivot('csv')" @click="open = false">{{ __('hc.export_csv') }}</button>
                    </div>
                </div>
            @elseif($head['export'] === 'dialog')
                <x-hc.button variant="secondary" size="sm" icon="download" x-on:click="window.dispatchEvent(new CustomEvent('hc-open-download'))" aria-haspopup="dialog" data-open="download">{{ __('smart.download') }}</x-hc.button>
            @endif
        </div>
    </div>

    {{-- «+ فلتر» and every chip open the one filters panel (the shared filter bar; its saved views and ask box are this head's). --}}
    <div class="hc-drawer-root" x-show="filtersOpen" x-cloak x-on:keydown.escape.window="filtersOpen = false">
        <div class="hc-overlay" x-on:click="filtersOpen = false" aria-hidden="true"></div>
        <section class="hc-drawer" role="dialog" aria-modal="true" aria-label="{{ __('data.filters_title') }}" x-trap.noscroll="filtersOpen">
            <header>
                <h2>{{ __('data.filters_title') }}</h2>
                <button type="button" class="hc-icon-btn" x-on:click="filtersOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
            </header>
            <div class="hc-drawer-body">
                <x-hc.filter-bar :bar="[...$head['filterBar'], 'ask' => null, 'views' => null]"/>
            </div>
            <footer>
                <x-hc.button x-on:click="filtersOpen = false">{{ __('data.show_results', ['count' => number_format($head['total'])]) }}</x-hc.button>
                @if($filtered)
                    <x-hc.button variant="ghost" wire:click="clearFilters">{{ __('hc.clear') }}</x-hc.button>
                @endif
            </footer>
        </section>
    </div>

    {{-- «المحفوظة»: the ready views by section and the saved ones; each opens the screen filled in. --}}
    <div class="hc-drawer-root" x-show="savedOpen" x-cloak x-on:keydown.escape.window="savedOpen = false">
        <div class="hc-overlay" x-on:click="savedOpen = false" aria-hidden="true"></div>
        <section class="hc-drawer" role="dialog" aria-modal="true" aria-label="{{ __('smart.saved_title') }}" x-trap.noscroll="savedOpen" x-data="{ find: '' }">
            <header>
                <h2>{{ __('smart.saved_title') }}</h2>
                <button type="button" class="hc-icon-btn" x-on:click="savedOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
            </header>
            <div class="hc-drawer-body hc-ss-saved" data-saved>
                <label class="hc-field"><span class="sr-only">{{ __('smart.saved_find') }}</span>
                    <input class="hc-input" type="search" x-model="find" placeholder="{{ __('smart.saved_find') }}" autocomplete="off"></label>
                @forelse($head['saved'] as $group)
                    <details class="hc-ss-group" @if($group['key'] === 'mine' || $group['key'] === $head['source'] || $loop->first) open @endif wire:key="ss-group-{{ $group['key'] }}" data-saved-group="{{ $group['key'] }}">
                        <summary>{{ $group['label'] }} <span class="muted">{{ count($group['items']) }}</span></summary>
                        <ul>
                            @foreach($group['items'] as $item)
                                <li x-show="find === '' || {{ \Illuminate\Support\Js::from(mb_strtolower($item['label'].' '.$item['hint'])) }}.includes(find.toLowerCase())">
                                    <a href="{{ $item['href'] }}" data-saved-item><x-hc.icon :name="$modeIcons[$item['mode']]" :size="15"/><span>{{ $item['label'] }}@if($item['hint'])<small class="muted">{{ $item['hint'] }}</small>@endif</span></a>
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @empty
                    <p class="hc-hint">{{ __('smart.saved_none') }}</p>
                @endforelse
            </div>
        </section>
    </div>

    {{-- «حفظ»: save this screen under a name, add it to «مكتبي»; the open view (own) is updated, renamed, shared or deleted here. --}}
    <div class="hc-modal-root" x-show="saveOpen" x-cloak x-on:keydown.escape.window="saveOpen = false">
        <div class="hc-overlay" x-on:click="saveOpen = false" aria-hidden="true"></div>
        <section class="hc-modal hc-ss-save" role="dialog" aria-modal="true" aria-label="{{ __('smart.save_title') }}" x-trap.noscroll="saveOpen" data-save-dialog>
            <header>
                <h2>{{ __('smart.save_title') }}</h2>
                <button type="button" class="hc-icon-btn" x-on:click="saveOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
            </header>
            <div class="hc-ss-save-body">
                @if($active && $active['own'])
                    <div class="hc-ss-current" wire:key="ss-current-{{ $active['id'] }}" x-data="{ renaming: false, name: @js($active['name']) }">
                        <p><strong>{{ $active['name'] }}</strong>@if($active['changed']) <span class="hc-view-tag">{{ __('hc.view_changed') }}</span>@endif</p>
                        <div class="hc-ss-current-actions">
                            <livewire:desk-view-pin :view-id="$active['id']" :key="'ss-desk-'.$active['id']"/>
                            @if($active['changed'])
                                <x-hc.button variant="secondary" size="sm" wire:click="overwriteView({{ $active['id'] }})">{{ __('hc.view_overwrite') }}</x-hc.button>
                            @endif
                            <x-hc.button variant="ghost" size="sm" x-on:click="renaming = ! renaming">{{ __('hc.view_rename') }}</x-hc.button>
                            <x-hc.button variant="ghost" size="sm" wire:click="toggleDefaultView({{ $active['id'] }})">{{ $active['default'] ? __('hc.view_unset_default') : __('hc.view_make_default') }}</x-hc.button>
                            @if($active['shared'] || $views['can_share'])
                                <x-hc.button variant="ghost" size="sm" wire:click="toggleShareView({{ $active['id'] }})">{{ $active['shared'] ? __('hc.view_unshare') : __('hc.view_share') }}</x-hc.button>
                            @endif
                            <x-hc.button variant="ghost" size="sm" wire:click="deleteView({{ $active['id'] }})" wire:confirm="{{ __('hc.view_confirm_delete') }}">{{ __('hc.view_delete') }}</x-hc.button>
                        </div>
                        <form class="hc-view-form" x-show="renaming" x-cloak @submit.prevent="$wire.renameView({{ $active['id'] }}, name).then(() => { if (! $wire.viewError) renaming = false })">
                            <label class="hc-field grow"><span class="hc-label">{{ __('hc.view_name') }}</span><input class="hc-input" x-model="name" maxlength="120" autocomplete="off"></label>
                            <x-hc.button type="submit" variant="secondary" size="sm">{{ __('hc.view_rename') }}</x-hc.button>
                        </form>
                    </div>
                @endif
                @if($views['can_save'] ?? false)
                    <form class="hc-view-form" x-data="{ name: '' }" @submit.prevent="$wire.saveView(name).then(() => { if (! $wire.viewError) name = '' })" data-save-new>
                        <label class="hc-field grow"><span class="hc-label">{{ $active && $active['own'] ? __('smart.save_as_new') : __('hc.view_name') }}</span>
                            <input class="hc-input" x-model="name" maxlength="120" autocomplete="off" placeholder="{{ __('smart.save_placeholder') }}"></label>
                        <x-hc.button type="submit" size="sm" icon="check">{{ __('smart.save') }}</x-hc.button>
                    </form>
                    <p class="hc-hint">{{ __('smart.save_hint') }}</p>
                @else
                    <p class="hc-hint">{{ __('hc.view_nothing_to_save') }}</p>
                @endif
                @if($views['error'] ?? null)
                    <p class="hc-view-msg is-error" role="alert">{{ $views['error'] }}</p>
                @elseif($views['notice'] ?? null)
                    <p class="hc-view-msg" role="status">{{ $views['notice'] }}</p>
                @endif
            </div>
        </section>
    </div>
</div>
