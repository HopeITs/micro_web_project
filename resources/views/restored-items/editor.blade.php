@php($pageTitle = __($itemId ? 'restored.details' : (!empty($batchItems) ? 'restored_editor.dispose' : 'restored.add')))
<x-layouts.hc :title="$pageTitle">
    <div class="hc-pf fm">
        <x-hc.back :to="route('restored.index', ['locale' => app()->getLocale()])" :label="__('restored.title')"/>
        <livewire:restored-items-editor :item-id="$itemId" :batch-items="$batchItems ?? []"/>
        <p class="fm-note">{{ __('restored_editor.tracking_only') }}</p>
    </div>
</x-layouts.hc>
