<x-layouts.hc :title="__($itemId ? 'restored.details' : 'restored.add')">
    <div class="hc-page-head">
        <h1>{{ __($itemId ? 'restored.details' : 'restored.add') }}</h1>
        <x-hc.back :to="route('restored.index', ['locale' => app()->getLocale()])" :label="__('restored.title')"/>
    </div>
    <livewire:restored-items-editor :item-id="$itemId" :batch-items="$batchItems ?? []"/>
</x-layouts.hc>
