{{-- The box before anything is typed: the pages opened lately (kept in this browser) and a few questions to press. --}}
<template x-if="recent.length && !$wire.term">
    <div class="hc-cmdk-group" role="group" aria-label="{{ __('hc.cmdk_recent') }}">
        <p class="hc-cmdk-label">{{ __('hc.cmdk_recent') }}</p>
        <template x-for="(item, i) in recent" :key="item.url">
            <a class="hc-cmdk-item" role="option" :id="'cmdk-recent-' + i" :href="item.url" x-on:click="remember(item)" data-cmdk-item>
                <span class="hc-cmdk-icon"><x-hc.icon name="clock" :size="18"/></span>
                <span class="hc-cmdk-text"><strong x-text="item.title"></strong></span>
            </a>
        </template>
    </div>
</template>
@if($examples !== [])
    <div class="hc-cmdk-group" role="group" aria-label="{{ __('hc.cmdk_examples') }}">
        <p class="hc-cmdk-label">{{ __('hc.cmdk_examples') }}</p>
        @foreach($examples as $i => $example)
            <button type="button" class="hc-cmdk-item" role="option" id="cmdk-example-{{ $i }}" x-on:click="fill(@js($example))" data-cmdk-item data-example wire:key="example-{{ $i }}">
                <span class="hc-cmdk-icon"><x-hc.icon name="search" :size="18"/></span>
                <span class="hc-cmdk-text"><strong>{{ $example }}</strong></span>
            </button>
        @endforeach
    </div>
@endif
