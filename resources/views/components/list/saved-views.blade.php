{{--
    X17.3.3 the saved views of a list on HasSmartFilters that is drawn with <x-list.plain>: its dialog (slot `windows`), opened by a button with
    x-on:click="savedOpen = true". Open, save, rename, share, make the default, delete: <x-hc.filter-bar views-only>. $bar: listBar()['filter_bar'].
--}}
@props(['bar'])
@php($views = $bar['views'])
<div class="hc-modal-root" x-show="savedOpen" x-cloak x-on:keydown.escape.window="savedOpen = false">
    <div class="hc-overlay" x-on:click="savedOpen = false" aria-hidden="true"></div>
    <section class="hc-modal hc-ss-save" role="dialog" aria-modal="true" aria-label="{{ __('hc.views_mine') }}" x-trap.noscroll="savedOpen" data-save-dialog>
        <header>
            <h2>{{ __('hc.views_mine') }}</h2>
            <button type="button" class="hc-icon-btn" x-on:click="savedOpen = false" aria-label="{{ __('data.close') }}" title="{{ __('data.close') }}"><x-hc.icon name="x"/></button>
        </header>
        <div class="hc-ss-save-body">
            @if($views['list'] !== [] || $views['can_save'])<x-hc.filter-bar :bar="$bar" :views-only="true"/>@endif
            @unless($views['can_save'])<p class="hc-hint">{{ __('hc.view_nothing_to_save') }}</p>@endunless
        </div>
    </section>
</div>
