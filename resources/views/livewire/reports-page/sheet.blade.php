{{-- One page of the open report: $p, $page. Its title is edited in place; its blocks follow. A page holding one result has one set of tools. --}}
@php($type = $page['type'] ?? 'page')
@php($items = $page['items'] ?? [])
@php($single = $items !== [] && \App\Livewire\ReportsPage::blockSize($items, 0) === count($items) && in_array($items[0]['type'] ?? null, ['table', 'chart', 'cards'], true) && count($pages) > 1)
<section class="rpt-sheet {{ $type === 'page' ? '' : 'is-front' }}" id="rp-page-{{ $p }}" wire:key="sheet-{{ $p }}-{{ $type }}-{{ $rev }}" aria-label="{{ __('reports_page.page_n', ['n' => $p + 1]) }}" tabindex="-1">
    <div class="rpt-sheet-head">
        <div class="rpt-titles">
            @if($type !== 'page')<span class="rpt-kind">{{ $type === 'cover' ? __('reports_page.page_cover') : __('reports_page.contents') }}</span>@endif
            @if($editable)
                <h2 class="rpt-h3"><span class="sr-only">{{ $page['title'] ?? __('reports_page.contents') }}</span>
                    <input id="rp-t-{{ $p }}" type="text" maxlength="200" wire:model.live.blur="pages.{{ $p }}.title" aria-label="{{ __('reports_page.page_title_label', ['n' => $p + 1]) }}"
                        placeholder="{{ $type === 'contents' ? __('reports_page.contents') : __('reports_page.page_title') }}"></h2>
            @else
                <h2 class="rpt-h3">{{ $page['title'] ?? __('reports_page.contents') }}</h2>
            @endif
        </div>
        @if($editable && count($pages) > 1)
            <span class="rpb-tools">
                <button type="button" class="rpb-icon" wire:click="movePage({{ $p }}, -1, {{ $rev }})" @disabled($p === 0) aria-label="{{ __('reports_page.page_up', ['n' => $p + 1]) }}" title="{{ __('reports_page.move_up') }}">↑</button>
                <button type="button" class="rpb-icon" wire:click="movePage({{ $p }}, 1, {{ $rev }})" @disabled($p === count($pages) - 1) aria-label="{{ __('reports_page.page_down', ['n' => $p + 1]) }}" title="{{ __('reports_page.move_down') }}">↓</button>
                <button type="button" class="rpb-icon" wire:click="removePage({{ $p }}, {{ $rev }})" wire:confirm="{{ __('reports_page.remove_page_confirm') }}" @disabled(count($pages) <= 1) aria-label="{{ __('reports_page.remove_page', ['n' => $p + 1]) }}" title="{{ __('reports_page.remove') }}">✕</button>
            </span>
        @endif
    </div>

    @if($type === 'cover')
        @if($editable)
            <input id="rp-s-{{ $p }}" type="text" class="rpt-sub" maxlength="200" wire:model.live.blur="pages.{{ $p }}.subtitle" aria-label="{{ __('reports_page.subtitle') }}" placeholder="{{ __('reports_page.subtitle') }}" title="{{ __('reports_page.subtitle_hint') }}">
        @elseif(! empty($page['subtitle']))
            <p class="rpt-sub">{{ $page['subtitle'] }}</p>
        @endif
    @elseif($type === 'contents')
        <ol class="rpt-contents">
            @foreach($pages as $q => $other)
                @if(($other['type'] ?? null) === 'page')<li><a href="#rp-page-{{ $q }}">{{ $other['title'] ?? '' }}</a></li>@endif
            @endforeach
        </ol>
    @else
        @if($editable && $askPage === $p && $askIndex === 0 && $items !== [])
            @include('livewire.reports-page.askbox', ['at' => 0])
        @endif
        @foreach($items as $j => $item)
            @continue($j > 0 && \App\Livewire\ReportsPage::blockSize($items, $j - 1) === 2)
            @include('livewire.reports-page.block')
            @if($editable && $j + \App\Livewire\ReportsPage::blockSize($items, $j) < count($items))
                @include('livewire.reports-page.addrow', ['at' => $j + \App\Livewire\ReportsPage::blockSize($items, $j), 'first' => false])
            @endif
        @endforeach
        @if($editable)
            @include('livewire.reports-page.addrow', ['at' => count($items), 'first' => $items === []])
        @endif
    @endif
</section>
