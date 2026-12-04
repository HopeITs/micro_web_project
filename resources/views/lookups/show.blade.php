<x-layouts.hc :title="__('lookups.names.'.$list)">
    <x-hc.back :to="route('lookups.index', ['locale' => app()->getLocale()])" :label="__('lookups.back')"/>
    <div class="hc-page-head">
        <div><p class="hc-eyebrow">{{ __('lookups.title') }} · {{ __('lookups.groups.'.$definition['group']) }}</p><h1>{{ __('lookups.names.'.$list) }}</h1></div>
        <x-hc.badge :tone="$definition['city'] ? 'info' : null" style="font-size:.9rem;padding:4px 14px">{{ $definition['city'] ? __('lookups.city_list') : __('lookups.shared_list') }}</x-hc.badge>
    </div>
    <livewire:lookup-editor :list="$list" />
</x-layouts.hc>
