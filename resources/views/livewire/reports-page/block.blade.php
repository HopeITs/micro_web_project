{{-- One block of page $p: item $j ($item). Tables, charts and number cards show the report's own computed HTML for the viewer. --}}
@php($type = $item['type'] ?? null)
@php($open = $editing === $j && $current === $p)
@php($moves = $editable ? view('livewire.reports-page.moves', ['p' => $p, 'j' => $j, 'last' => count($page['items']) - \App\Livewire\ReportsPage::blockSize($page['items'], $j), 'rev' => $rev])->render() : '')
@if($type === 'text')
    @php($values = $figures['numbers'][$p.'.'.$j] ?? [])
    @if($editable)
        <div class="rpb-write" id="rp-b-{{ $p }}-{{ $j }}" wire:key="w-{{ $p }}-{{ $j }}-{{ $rev }}-{{ $paramsKey }}-{{ md5(json_encode($item['numbers'] ?? [])) }}" x-data="rpWriter({{ $p }}, {{ $j }}, {{ $rev }})">
            <div class="rpb-tb" role="toolbar" aria-label="{{ __('reports_page.toolbar') }}" aria-controls="rp-w-{{ $p }}-{{ $j }}">
                <button type="button" x-on:mousedown.prevent x-on:click="bold()" aria-label="{{ __('reports_page.bold') }}" title="{{ __('reports_page.bold') }}"><b>{{ __('reports_page.bold_short') }}</b></button>
                <button type="button" x-on:mousedown.prevent x-on:click="heading()" aria-label="{{ __('reports_page.heading') }}" title="{{ __('reports_page.heading') }}">{{ __('reports_page.heading_short') }}</button>
                <button type="button" x-on:mousedown.prevent x-on:click="list()" aria-label="{{ __('reports_page.list') }}" title="{{ __('reports_page.list') }}">{{ __('reports_page.list_short') }}</button>
                <button type="button" x-on:mousedown.prevent x-on:click="number()" aria-label="{{ __('reports_page.add_number_hint') }}" title="{{ __('reports_page.add_number_hint') }}">{{ __('reports_page.add_number_short') }}</button>
                <span class="rpb-sp"></span>
                {!! $moves !!}
                <button type="button" x-on:click="remove()" aria-label="{{ __('reports_page.remove_block') }}" title="{{ __('reports_page.remove_block') }}">✕</button>
            </div>
            <div wire:ignore>
                <div id="rp-w-{{ $p }}-{{ $j }}" class="rpb-txt" contenteditable="true" role="textbox" aria-multiline="true" spellcheck="true"
                    aria-label="{{ __('reports_page.write_label', ['n' => $p + 1]) }}" data-ph="{{ __('reports_page.write_here') }}" x-ref="area"
                    x-on:blur="sync()" x-on:input="typed()" x-on:paste.prevent="paste($event)">{!! \App\Livewire\ReportsPage::blocksHtml($item, $values, true) !!}</div>
            </div>
            @include('livewire.reports-page.figstate')
            @if($open && $editOptions && ($draft['mode'] ?? null) === 'numbers')
                @include('livewire.reports-page.numbers')
            @elseif(! empty($item['numbers']))
                <div class="rpb-under"><button type="button" class="hc-l-link" wire:click="editNumbers({{ $j }}, {{ $p }})">{{ __('reports_page.edit_numbers') }}</button></div>
            @endif
        </div>
    @else
        <div id="rp-b-{{ $p }}-{{ $j }}">
            <div class="rpb-txt is-ro">{!! \App\Livewire\ReportsPage::blocksHtml($item, $values, false) !!}</div>
            @include('livewire.reports-page.figstate')
        </div>
    @endif
@elseif($type === 'section')
    @if($editable)
        <div class="rpb-line" wire:key="s-{{ $p }}-{{ $j }}">
            <label class="sr-only" for="rp-it-{{ $p }}-{{ $j }}">{{ __('reports_page.item_section') }}</label>
            <input id="rp-it-{{ $p }}-{{ $j }}" type="text" class="rpb-section" maxlength="200" wire:model.live.blur="pages.{{ $p }}.items.{{ $j }}.title">
            <span class="rpb-tools">{!! $moves !!}<button type="button" class="rpb-icon" wire:click="removeItem({{ $j }}, {{ $p }}, {{ $rev }})" aria-label="{{ __('reports_page.remove_block') }}" title="{{ __('reports_page.remove_block') }}">✕</button></span>
        </div>
    @else
        <h3 class="rpb-section">{{ $item['title'] ?? '' }}</h3>
    @endif
@elseif($type === 'note')
    @if($editable)
        <div class="rpb-line" wire:key="n-{{ $p }}-{{ $j }}">
            <label class="sr-only" for="rp-it-{{ $p }}-{{ $j }}">{{ __('reports_page.note_text') }}</label>
            <input id="rp-it-{{ $p }}-{{ $j }}" type="text" class="rpb-note" maxlength="2000" wire:model.live.blur="pages.{{ $p }}.items.{{ $j }}.text">
            <span class="rpb-tools">{!! $moves !!}<button type="button" class="rpb-icon" wire:click="removeItem({{ $j }}, {{ $p }}, {{ $rev }})" aria-label="{{ __('reports_page.remove_block') }}" title="{{ __('reports_page.remove_block') }}">✕</button></span>
        </div>
        @if($open && $editOptions && ($draft['mode'] ?? null) === 'numbers')
            @include('livewire.reports-page.numbers')
        @elseif(! empty($item['numbers']))
            <div class="rpb-under"><button type="button" class="hc-l-link" wire:click="editNumbers({{ $j }}, {{ $p }})">{{ __('reports_page.edit_numbers') }}</button></div>
        @endif
    @else
        <div id="rp-b-{{ $p }}-{{ $j }}">
            <p class="rpb-note">{!! \App\Livewire\ReportsPage::noteHtml((string) ($item['text'] ?? ''), $figures['numbers'][$p.'.'.$j] ?? []) !!}</p>
            @include('livewire.reports-page.figstate')
        </div>
    @endif
@else
    {{-- table, chart, number cards: its sentence, the figure, then the person's comment (the note right after it) --}}
    @php($data = $item['data'] ?? null)
    @php($note = \App\Livewire\ReportsPage::blockSize($page['items'], $j) === 2 ? (string) $page['items'][$j + 1]['text'] : '')
    <div class="rpt-result {{ $open ? 'is-open' : '' }}" id="rp-b-{{ $p }}-{{ $j }}" wire:key="b-{{ $p }}-{{ $j }}">
        @if($editable)
            <div class="rpt-tools">
                @if($data !== null)
                    @php($kind = \App\Services\Reports\Saved\ReportBasket::kindOf($item))
                    <span class="rpt-shapes" role="group" aria-label="{{ __('reports_page.shape') }}">
                        @foreach(\App\Services\Reports\Saved\ReportBasket::KINDS as $k)
                            <button type="button" wire:click="setKind({{ $p }}, {{ $j }}, '{{ $k }}', {{ $rev }})" aria-pressed="{{ $kind === $k ? 'true' : 'false' }}" data-kind="{{ $k }}">{{ $k === 'number' ? __('basket.number') : __('reports_page.kind.'.$k) }}</button>
                        @endforeach
                    </span>
                @endif
                <span class="rpb-sp"></span>
                @if(in_array($type, ['table', 'chart'], true))
                    @unless($open)
                        <button type="button" class="hc-l-link" wire:click="editItem({{ $j }}, {{ $p }})">{{ __('reports_page.edit_data') }}</button>
                    @endunless
                @elseif(isset($item['cards']) && ! $open)
                    <button type="button" class="hc-l-link" wire:click="editNumbers({{ $j }}, {{ $p }})">{{ __('reports_page.edit_cards') }}</button>
                @endif
                @unless($single)
                    <span class="rpb-tools">{!! $moves !!}<button type="button" class="rpb-icon" wire:click="removeItem({{ $j }}, {{ $p }}, {{ $rev }})" aria-label="{{ __('reports_page.remove_block') }}" title="{{ __('reports_page.remove_block') }}">✕</button></span>
                @endunless
            </div>
            @if($open && $editOptions && ($draft['mode'] ?? 'data') === 'data')
                @include('livewire.reports-page.sentence')
            @elseif($open && $editOptions && ($draft['mode'] ?? null) === 'numbers')
                @include('livewire.reports-page.numbers')
            @endif
        @endif
        @if($data !== null)<p class="rpt-words">{{ \App\Services\Reports\Builder\ReportItemWords::sentence($data) }}</p>@endif
        @php($wait = collect($figures['pending'][$p.'.'.$j] ?? [])->firstWhere('kind', 'item'))
        @php($fail = collect($figures['failed'][$p.'.'.$j] ?? [])->firstWhere('kind', 'item'))
        @php($repeats = ($item['title'] ?? null) === ($page['title'] ?? '') ? 'is-titled' : '')
        @if($fail)
            <div class="rpb-figure rpb-fig-fail" role="status">
                <p>{{ $fail['message'] }}</p>
                <button type="button" class="hc-l-btn" wire:click="retryFigure('{{ $fail['hash'] }}')">{{ __('reports_page.figure_retry') }}</button>
            </div>
        @elseif($wait)
            {{-- Loaded by the browser after the page (rpFigures, one figure at a time); the writing blocks are not drawn again. --}}
            <div class="rd rpb-figure is-pending {{ $repeats }}" data-fig="{{ $wait['hash'] }}" data-fig-kind="item" aria-live="polite" aria-busy="true" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" lang="{{ app()->getLocale() }}"><p class="rpb-calc">{{ __('reports_page.figure_calculating') }}</p></div>
        @else
            <div class="rd rpb-figure {{ $repeats }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" lang="{{ app()->getLocale() }}">{!! $figures['items'][$p.'.'.$j] ?? '' !!}</div>
        @endif
        @if($editable)
            <label class="rpt-comment"><span>{{ __('reports_page.your_comment') }}</span>
                <textarea class="hc-textarea" rows="1" maxlength="2000" placeholder="{{ __('reports_page.comment_hint') }}" x-data x-on:change="$wire.setComment({{ $p }}, {{ $j }}, $el.value, {{ $rev }})"
                    wire:key="c-{{ $p }}-{{ $j }}-{{ md5($note) }}" data-comment>{{ $note }}</textarea>
            </label>
        @elseif($note !== '')
            <p class="rpt-said">{{ $note }}</p>
        @endif
    </div>
@endif
