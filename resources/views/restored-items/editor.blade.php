@php($pageTitle = __($itemId ? 'restored.details' : (!empty($batchItems) ? 'restored_editor.dispose' : 'restored.add')))
<x-layouts.hc :title="$pageTitle">
    <div class="hc-page-head">
        <h1>{{ $pageTitle }}</h1>
        <x-hc.back :to="route('restored.index', ['locale' => app()->getLocale()])" :label="__('restored.title')"/>
    </div>
    <livewire:restored-items-editor :item-id="$itemId" :batch-items="$batchItems ?? []"/>
</x-layouts.hc>
