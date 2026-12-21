<x-layouts.hc :title="__('restored.title')">
    <x-hc.back :to="route('home', ['locale' => app()->getLocale()])" :label="__('hc.back_to.home')"/>
    <div class="hc-page-head">
        <div><h1>{{ __('restored.title') }}</h1><p>{{ __('restored.intro') }}</p></div>
        @if(app(\App\Services\RestoredItems\RestoredItemsService::class)->cities(auth()->user(), true)->isNotEmpty())
            <x-hc.button :href="route('restored.create', ['locale' => app()->getLocale()])" icon="plus">{{ __('restored.add') }}</x-hc.button>
        @endif
    </div>
    <p><a class="hc-btn hc-btn-secondary" href="{{ route('restored.preview', ['locale' => app()->getLocale()]) }}">{{ __('restored.preview_title') }}</a></p>
    <livewire:restored-items-list />
</x-layouts.hc>
