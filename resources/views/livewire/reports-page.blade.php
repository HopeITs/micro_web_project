{{-- X8.5b: the report documents screen (docs/planning/x8-simple-data/report-builder-mockup.html, screens 2 and 3). Styles: resources/css/modules/reports.css. --}}
<div class="rpb" x-data
    x-on:report-print.window="if (! window.open($event.detail.url, '_blank')) { window.location.href = $event.detail.url }"
    x-on:report-scroll.window="$nextTick(() => setTimeout(() => { const el = document.getElementById($event.detail.id); if (el) { el.scrollIntoView({ block: 'start' }); el.classList.add('is-flash'); setTimeout(() => el.classList.remove('is-flash'), 3500) } }, 60))"
    x-on:report-focus.window="$nextTick(() => setTimeout(() => document.getElementById($event.detail.id)?.focus(), 60))">

    @if($message)
        <x-hc.alert type="success" class="rpb-alert" wire:key="rp-msg">{{ $message }}</x-hc.alert>
    @endif

    @if(! $open)
        {{-- Screen 2: start a report, or open / download one --}}
        @if($error)
            <x-hc.alert type="danger" class="rpb-alert" wire:key="rp-err">{{ $error }}</x-hc.alert>
        @endif
        <h1 class="rpb-h1">{{ __('reports_page.documents_title') }}</h1>
        <h2 class="rpb-h2">{{ __('reports_page.start_new') }}</h2>
        <div class="rpb-starts">
            @foreach($starts as $key)
                <button type="button" class="rpb-start" wire:key="start-{{ $key }}" wire:click="startTemplate('{{ $key }}')" wire:loading.attr="disabled">
                    <strong>{{ __('reports_page.start.'.$key) }}</strong><small>{{ __('reports_page.start_hint.'.$key) }}</small>
                </button>
            @endforeach
        </div>

        @foreach(['own' => 'mine', 'shared' => 'shared_with_me'] as $part => $heading)
            @if($part === 'own' || $rows['shared'] !== [])
                <h2 class="rpb-h2">{{ __('reports_page.'.$heading) }}</h2>
                <div class="hc-card rpb-reps">
                    @forelse($rows[$part] as $row)
                        @php($r = $row['report'])
                        <div class="rpb-rep" wire:key="rep-{{ $r->id }}">
                            <div class="rpb-rep-t">
                                <strong>{{ $r->name }}</strong>
                                <span class="hc-hint">
                                    @if($part === 'shared'){{ __('reports_page.by', ['name' => $r->account?->username]) }} · @endif
                                    @if($part === 'own' && $r->is_shared){{ __('reports_page.state_shared') }} · @endif
                                    {{ __('reports_page.edited_ago', ['when' => $r->updated_at?->locale(app()->getLocale())->diffForHumans()]) }}
                                </span>
                            </div>
                            <div class="rpb-rep-acts" role="group" aria-label="{{ $r->name }}">
                                <x-hc.button size="sm" :href="route('reports.documents', ['locale' => app()->getLocale(), 'r' => $r->id])"
                                    aria-label="{{ __('reports_page.open_report').' — '.$r->name }}">{{ __('reports_page.open_report') }}</x-hc.button>
                                @if($row['export'])
                                    @foreach(['docx', 'pptx', 'xlsx', 'print'] as $format)
                                        <a class="hc-btn hc-btn-secondary hc-btn-sm" href="{{ route('reports.saved.document', ['locale' => app()->getLocale(), 'report' => $r->id, 'format' => $format]) }}"
                                            @if($format === 'print') target="_blank" rel="noopener" @endif
                                            aria-label="{{ __('reports_page.'.($format === 'print' ? 'print' : $format)).' — '.$r->name }}">{{ __('reports_page.'.($format === 'print' ? 'print' : $format)) }}</a>
                                    @endforeach
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="hc-hint rpb-none">{{ __('reports_page.no_reports') }}</p>
                    @endforelse
                </div>
            @endif
        @endforeach
    @else
        {{-- Screen 3: one screen to build, write and download --}}
        <div class="rpb-top">
            <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" wire:click="closeReport">
                <span aria-hidden="true">{{ app()->getLocale() === 'ar' ? '→' : '←' }}</span> {{ __('reports_page.back') }}
            </button>
            @if($editable)
                <label class="sr-only" for="rp-name">{{ __('reports_page.name') }}</label>
                <input id="rp-name" type="text" class="rpb-name" maxlength="160" wire:model.live.blur="name">
                <span class="rpb-state" aria-live="polite">
                    <span wire:loading>{{ __('reports_page.saving') }}</span>
                    <span wire:loading.remove>{{ $dirty ? __('reports_page.not_saved_state') : __('reports_page.autosaved') }}</span>
                </span>
            @else
                <h1 class="rpb-name rpb-name-ro">{{ $name }}</h1>
                <span class="rpb-state">{{ __('reports_page.state_read_only', ['name' => $owner]) }}</span>
            @endif
            <div class="rpb-top-acts">
                @if($canExport)
                    <div class="rpb-menu-wrap" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                        <button type="button" class="hc-btn hc-btn-primary" x-on:click="open = ! open" x-bind:aria-expanded="open" aria-controls="rp-download">
                            <x-hc.icon name="download" :size="18"/>{{ __('reports_page.download_menu') }} <span aria-hidden="true">▾</span>
                        </button>
                        <div id="rp-download" class="rpb-menu" x-show="open" x-cloak>
                            @foreach(['docx', 'pptx', 'xlsx', 'print'] as $format)
                                <button type="button" wire:click="download('{{ $format }}')" x-on:click="open = false">
                                    {{ __('reports_page.'.($format === 'print' ? 'download_print' : $format)) }}<small>{{ __('reports_page.download_hint_'.$format) }}</small>
                                </button>
                            @endforeach
                            <p>{{ __('reports_page.download_scope') }}</p>
                        </div>
                    </div>
                @else
                    <span class="hc-hint">{{ __('reports_page.no_export') }}</span>
                @endif
                @if($editable)
                    <div class="rpb-menu-wrap" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                        <button type="button" class="hc-btn hc-btn-secondary" x-on:click="open = ! open" x-bind:aria-expanded="open" aria-controls="rp-more">
                            {{ __('reports_page.more_actions') }} <span aria-hidden="true">▾</span>
                        </button>
                        <div id="rp-more" class="rpb-menu" x-show="open" x-cloak>
                            <button type="button" wire:click="toggleShare" x-on:click="open = false">
                                {{ $shared ? __('reports_page.unshare') : __('reports_page.share') }}<small>{{ $shared ? __('reports_page.state_shared') : __('reports_page.share_hint') }}</small>
                            </button>
                            <form class="rpb-menu-form" wire:submit="saveAs">
                                <label class="hc-hint" for="rp-copy-name">{{ __('reports_page.make_copy') }}</label>
                                <div class="rpb-row">
                                    <input id="rp-copy-name" type="text" class="hc-input" maxlength="160" wire:model="saveAsName" placeholder="{{ __('reports_page.copy_name') }}">
                                    <x-hc.button type="submit" variant="secondary" size="sm" icon="copy">{{ __('reports_page.copy_go') }}</x-hc.button>
                                </div>
                            </form>
                            <button type="button" class="rpb-danger" wire:click="deleteReport" wire:confirm="{{ __('reports_page.delete_confirm') }}">{{ __('reports_page.delete') }}</button>
                        </div>
                    </div>
                @else
                    <x-hc.button variant="secondary" icon="copy" wire:click="saveAs">{{ __('reports_page.copy_mine') }}</x-hc.button>
                @endif
            </div>
        </div>

        @if($error && $askPage === null)
            <x-hc.alert type="danger" class="rpb-alert" wire:key="rp-err">{{ $conflict ? __('reports_page.conflict') : $error }}</x-hc.alert>
            @if($editable)
                <div class="rpb-row rpb-alert">
                    @if($conflict)
                        <x-hc.button size="sm" wire:click="saveOver">{{ __('reports_page.conflict_keep_mine') }}</x-hc.button>
                        <x-hc.button variant="secondary" size="sm" wire:click="reloadSaved">{{ __('reports_page.conflict_reload') }}</x-hc.button>
                    @elseif($dirty)
                        <x-hc.button variant="secondary" size="sm" wire:click="save">{{ __('reports_page.retry') }}</x-hc.button>
                    @endif
                </div>
            @endif
        @endif

        @php($summary = $cities === [] ? __('reports_page.all_my_cities') : (count($cities) <= 2 ? implode('، ', array_map(fn ($c) => $cityOptions[(int) $c] ?? $c, $cities)) : __('reports_page.n_cities', ['count' => count($cities)])))
        <div class="hc-card rpb-scope" role="group" aria-label="{{ __('reports_page.covers') }}">
            <strong>{{ __('reports_page.covers') }}</strong>
            <div class="rpb-menu-wrap" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" x-on:click="open = ! open" x-bind:aria-expanded="open" aria-controls="rp-cities" @disabled(! $editable)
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
            <label for="rp-from">{{ __('reports_page.year_from_short') }}</label>
            <input id="rp-from" type="number" inputmode="numeric" min="1900" max="2100" class="hc-input rpb-year" wire:model.live.blur="yearFrom" placeholder="{{ __('reports_page.any_year') }}" @disabled(! $editable)>
            <label for="rp-to">{{ __('reports_page.year_to_short') }}</label>
            <input id="rp-to" type="number" inputmode="numeric" min="1900" max="2100" class="hc-input rpb-year" wire:model.live.blur="yearTo" placeholder="{{ __('reports_page.any_year') }}" @disabled(! $editable)>
            <span class="hc-hint">{{ __('reports_page.covers_hint') }}</span>
        </div>

        {{-- The report styles; filled by the browser with the first figure computed after the page when none was kept yet. --}}
        <style id="rp-fig-css">{!! $figures['css'] !!}</style>
        <div class="rpb-build">
            <nav class="rpb-nav" aria-label="{{ __('reports_page.pages_nav') }}">
                <ol>
                    @foreach($pages as $p => $page)
                        <li wire:key="nav-{{ $p }}"><a href="#rp-page-{{ $p }}">{{ $p + 1 }}. {{ $this->pageLabel($page) }}</a></li>
                    @endforeach
                </ol>
            </nav>
            <div class="rpb-doc" wire:loading.class="hc-loading" wire:target="cities,yearFrom,yearTo" x-data="rpFigures">
                @if($previewError)
                    <x-hc.alert type="warning">{{ __('reports_page.preview_failed') }} {{ $previewError }}</x-hc.alert>
                @endif
                @foreach($pages as $p => $page)
                    @include('livewire.reports-page.sheet')
                @endforeach
                @if($editable)
                    <div class="rpb-newpage">
                        <x-hc.button variant="secondary" icon="plus" wire:click="addPage('page')">{{ __('reports_page.new_page_button') }}</x-hc.button>
                        <span class="hc-hint">{{ __('reports_page.also_add') }}</span>
                        <x-hc.button variant="ghost" size="sm" wire:click="addPage('cover')">{{ __('reports_page.add_cover') }}</x-hc.button>
                        <x-hc.button variant="ghost" size="sm" wire:click="addPage('contents')">{{ __('reports_page.add_contents') }}</x-hc.button>
                    </div>
                    <p class="hc-hint">{{ __('reports_page.text_rule') }}</p>
                @endif
            </div>
        </div>
    @endif
</div>
