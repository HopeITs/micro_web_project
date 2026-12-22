{{-- One page of the open report as it comes out: $p, $page. Its title is edited in place; its blocks follow, each with its own tools. --}}
@php($type = $page['type'] ?? 'page')
<section class="rpb-sheet {{ $type === 'cover' ? 'is-cover' : '' }}" id="rp-page-{{ $p }}" wire:key="sheet-{{ $p }}-{{ $type }}-{{ $rev }}" aria-labelledby="rp-page-{{ $p }}-no" tabindex="-1">
    <div class="rpb-no">
        <span id="rp-page-{{ $p }}-no">{{ __('reports_page.page_n', ['n' => $p + 1]) }}@if($type !== 'page') · {{ $type === 'cover' ? __('reports_page.page_cover') : __('reports_page.contents') }}@endif</span>
        @if($editable)
            <span class="rpb-tools">
                <button type="button" class="rpb-icon" wire:click="movePage({{ $p }}, -1, {{ $rev }})" @disabled($p === 0) aria-label="{{ __('reports_page.page_up', ['n' => $p + 1]) }}" title="{{ __('reports_page.move_up') }}">↑</button>
                <button type="button" class="rpb-icon" wire:click="movePage({{ $p }}, 1, {{ $rev }})" @disabled($p === count($pages) - 1) aria-label="{{ __('reports_page.page_down', ['n' => $p + 1]) }}" title="{{ __('reports_page.move_down') }}">↓</button>
                <button type="button" class="rpb-icon" wire:click="removePage({{ $p }}, {{ $rev }})" wire:confirm="{{ __('reports_page.remove_page_confirm') }}" @disabled(count($pages) <= 1) aria-label="{{ __('reports_page.remove_page', ['n' => $p + 1]) }}" title="{{ __('reports_page.remove') }}">✕</button>
            </span>
        @endif
    </div>

    @if($type === 'cover')
        @if($editable)
            <label class="sr-only" for="rp-t-{{ $p }}">{{ __('reports_page.page_title_label', ['n' => $p + 1]) }}</label>
            <input id="rp-t-{{ $p }}" type="text" class="rpb-ttl" maxlength="200" wire:model.live.blur="pages.{{ $p }}.title">
            <label class="sr-only" for="rp-s-{{ $p }}">{{ __('reports_page.subtitle') }}</label>
            <input id="rp-s-{{ $p }}" type="text" class="rpb-sub" maxlength="200" wire:model.live.blur="pages.{{ $p }}.subtitle" placeholder="{{ __('reports_page.subtitle') }}">
            <p class="rpb-cover-hint">{{ __('reports_page.subtitle_hint') }}</p>
        @else
            <h2 class="rpb-ttl">{{ $page['title'] ?? '' }}</h2>
            @if(! empty($page['subtitle']))<p class="rpb-sub">{{ $page['subtitle'] }}</p>@endif
        @endif
    @elseif($type === 'contents')
        @if($editable)
            <label class="sr-only" for="rp-t-{{ $p }}">{{ __('reports_page.page_title_label', ['n' => $p + 1]) }}</label>
            <input id="rp-t-{{ $p }}" type="text" class="rpb-ttl" maxlength="200" wire:model.live.blur="pages.{{ $p }}.title" placeholder="{{ __('reports_page.contents') }}">
        @else
            <h2 class="rpb-ttl">{{ $page['title'] ?? __('reports_page.contents') }}</h2>
        @endif
        <ol class="rpb-contents">
            @foreach($pages as $q => $other)
                @if(($other['type'] ?? null) === 'page')<li><a href="#rp-page-{{ $q }}">{{ $other['title'] ?? '' }}</a></li>@endif
            @endforeach
        </ol>
        <p class="hc-hint">{{ __('reports_page.contents_hint') }}</p>
    @else
        @if($editable)
            <label class="sr-only" for="rp-t-{{ $p }}">{{ __('reports_page.page_title_label', ['n' => $p + 1]) }}</label>
            <input id="rp-t-{{ $p }}" type="text" class="rpb-ttl" maxlength="200" wire:model.live.blur="pages.{{ $p }}.title" placeholder="{{ __('reports_page.page_title') }}">
        @else
            <h2 class="rpb-ttl">{{ $page['title'] ?? '' }}</h2>
        @endif
        @php($items = $page['items'] ?? [])
        @if($editable && $items === [])
            @include('livewire.reports-page.addrow', ['at' => 0, 'full' => true, 'first' => true])
        @elseif($editable && $askPage === $p && $askIndex === 0)
            @include('livewire.reports-page.askbox', ['at' => 0])
        @endif
        @foreach($items as $j => $item)
            @include('livewire.reports-page.block')
            @if($editable)
                @include('livewire.reports-page.addrow', ['at' => $j + 1, 'full' => $j === count($items) - 1, 'first' => false])
            @endif
        @endforeach
    @endif
</section>
