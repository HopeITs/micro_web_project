{{--
    X17.3.5 the one search box: names, project numbers, questions in words, pages and what can be started (App\Services\Search\SearchBox). Opened by the
    box of the header, by Ctrl+K / ⌘K, or by "/" outside a field. Arrow keys move, Enter opens the marked entry or else the best answer
    (data-best), Escape closes and the focus returns. Nothing is read before it is opened. On a phone it fills the screen.
    Recent pages and commands (never people or projects) are kept in this browser only.
--}}
@php($typed = trim($term) !== '')
<div class="hc-cmdk-root" x-data="commandPalette" x-on:keydown.window="globalKey($event)">
    <button type="button" class="hc-icon-btn hc-cmdk-trigger" x-on:click="show()" aria-haspopup="dialog" aria-keyshortcuts="Control+K"
            aria-label="{{ __('hc.cmdk_trigger') }}" title="{{ __('hc.cmdk_trigger') }} (Ctrl+K)">
        <x-hc.icon name="search"/>
    </button>
    <div class="hc-cmdk-backdrop" x-show="open" x-cloak x-on:click="hide()" x-transition.opacity></div>
    <div class="hc-cmdk hc-box" role="dialog" aria-modal="true" aria-label="{{ __('hc.cmdk_title') }}" x-show="open" x-cloak x-trap.noscroll="open" x-on:keydown.escape.prevent.stop="hide()">
        <div class="hc-cmdk-field">
            <x-hc.icon name="search" :size="20"/>
            <input x-ref="input" type="search" class="hc-cmdk-input" wire:model.live.debounce.250ms="term" autocomplete="off" spellcheck="false" maxlength="100"
                   placeholder="{{ __('hc.cmdk_placeholder') }}" aria-label="{{ __('hc.cmdk_placeholder') }}" role="combobox" aria-expanded="true" aria-autocomplete="list" aria-controls="hc-cmdk-list"
                   x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)" x-on:keydown.enter.prevent="choose()">
            <span class="hc-cmdk-busy" wire:loading wire:target="term, wake" aria-hidden="true"></span>
            <button type="button" class="hc-icon-btn" x-on:click="hide()" aria-label="{{ __('hc.close') }}" title="{{ __('hc.close') }} (Esc)" data-cmdk-close><x-hc.icon name="x" :size="20"/></button>
        </div>
        <div id="hc-cmdk-list" class="hc-cmdk-list" role="listbox" aria-label="{{ __('hc.cmdk_title') }}" x-ref="list">
            {{-- Which words these answers are for; a new one tells the box that its answer has come. --}}
            <span hidden data-cmdk-for="{{ $term }}" wire:key="for-{{ $awake ? 'on' : 'off' }}-{{ md5($term) }}" x-init="arrived()"></span>
            @if(! $awake)<p class="hc-box-note" role="status">{{ __('hc.cmdk_loading') }}</p>@endif
            {{-- On a project's page its own actions come first. --}}
            @php($onProject = ($groups[0]['key'] ?? null) === 'context')
            {{-- The project files opened lately stand above the pages opened lately. --}}
            @php($files = ! $onProject && ($groups[0]['key'] ?? null) === 'files')
            @if(! $onProject && ! $files)@include('livewire.partials.palette-start')@endif
            @foreach($groups as $group)
                <div class="hc-cmdk-group" role="group" aria-label="{{ $group['label'] }}" wire:key="group-{{ $group['key'] }}" data-cmdk-group="{{ $group['key'] }}" @if($group['key'] === 'context') data-cmdk-context @endif>
                    <p class="hc-cmdk-label">{{ $group['label'] }}</p>
                    @foreach($group['items'] as $item)
                        @php($isBest = $item['id'] === $best)
                        @php($tag = isset($item['action']) ? 'button' : 'a')
                        <{{ $tag }} class="hc-cmdk-item" role="option" id="cmdk-{{ $item['id'] }}" data-cmdk-item @if($isBest) data-best @endif
                            wire:key="{{ $item['id'] }}-{{ md5($item['url'] ?? $item['title']) }}"
                            @if(($item['action'] ?? null) === 'openAsk') type="button" wire:click="openAsk"
                            @elseif(isset($item['action'])) type="button" wire:click="openAll('{{ $item['source'] }}')"
                            @else href="{{ $item['url'] }}" @isset($item['key']) x-on:click="remember({ title: @js($item['title']), url: @js($item['url']) })" @endisset @endif>
                            <span class="hc-cmdk-icon"><x-hc.icon :name="$item['icon']" :size="18"/></span>
                            <span class="hc-cmdk-text"><strong>{{ $item['title'] }}</strong>
                                @if(! empty($item['meta']))<small>{{ $item['meta'] }}</small>@endif
                                @if(! empty($item['unknown']))<small class="hc-box-unknown" data-unknown><x-hc.icon name="warning" :size="16"/><span>{{ __('hc.cmdk_unknown', ['words' => implode(app()->isLocale('en') ? ', ' : '، ', $item['unknown'])]) }}</span></small>@endif
                            </span>
                            @if(! empty($item['state']))<span class="hc-box-end">{{ $item['state'] }}</span>@endif
                            @if(! empty($item['count']))<span class="hc-box-end num" data-count>{{ $item['count'] }}</span>@endif
                            @if($isBest)<kbd class="hc-box-enter ltr" aria-hidden="true">Enter</kbd>@endif
                        </{{ $tag }}>
                    @endforeach
                </div>
                @if($files && $loop->first)@include('livewire.partials.palette-start')@endif
            @endforeach
            @if($onProject)@include('livewire.partials.palette-start')@endif
            @if($awake && $typed && $groups === [] && mb_strlen(trim($term)) >= 2)
                <x-hc.empty :title="__('hc.cmdk_nothing', ['term' => trim($term)])" icon="search">{{ __('hc.cmdk_none') }}</x-hc.empty>
                @foreach($lists as $source)
                    <button type="button" class="hc-cmdk-item" role="option" id="cmdk-in-{{ $source }}" wire:click="openAll('{{ $source }}')" data-cmdk-item data-in-list="{{ $source }}" wire:key="in-{{ $source }}">
                        <span class="hc-cmdk-icon"><x-hc.icon name="search" :size="18"/></span>
                        <span class="hc-cmdk-text"><strong>{{ __('hc.cmdk_in_'.$source) }}</strong></span>
                    </button>
                @endforeach
            @endif
        </div>
        <div class="hc-cmdk-foot"><span><kbd>↑</kbd><kbd>↓</kbd> {{ __('hc.cmdk_move') }}</span><span><kbd>Enter</kbd> {{ __('hc.cmdk_open') }}</span><span><kbd>Esc</kbd> {{ __('hc.cmdk_close') }}</span></div>
    </div>
</div>
