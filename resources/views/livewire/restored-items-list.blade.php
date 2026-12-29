@php
    $locale = app()->getLocale();
    $preview = route('restored.preview', ['locale' => $locale]);
@endphp
<div class="ri-list" data-file-order="{{ $fileOrder }}">
    @if(session('restored_saved'))<x-hc.alert type="success" style="margin-block-end:12px">{{ session('restored_saved') }}</x-hc.alert>@endif
    {{-- X17.3.2: the shared list screen; the tabs say where the quantity of an item is. --}}
    <x-list.screen :rows="$rows" :table="$table" :bar="$listBar" :picker="$columnPicker" :screen="$screen" :error="$error" :notes="$project !== null ? [__('restored.project_scope')] : []"
        :pick-actions="$canManage ? [['key' => 'dispose', 'icon' => 'arrow', 'label' => __('restored.dispose_selected'), 'short' => __('restored.dispose_short'), 'click' => 'disposePicked']] : []">
        <x-slot:actions>@if($canAdd)<x-hc.button size="sm" icon="plus" :href="route('restored.create', ['locale' => $locale])"><span>{{ __('restored.add') }}</span></x-hc.button>@endif</x-slot:actions>
        <x-slot:own><a class="hc-l-btn" href="{{ $preview }}"><x-hc.icon name="eye" :size="18"/>{{ __('restored.preview_title') }}</a></x-slot:own>
        <x-slot:menu><a role="menuitem" class="hc-l-phone" href="{{ $preview }}"><x-hc.icon name="eye" :size="18"/>{{ __('restored.preview_title') }}</a></x-slot:menu>
        <x-slot:foot><p class="hc-l-note">{{ __('restored.status_hint') }}</p></x-slot:foot>
    </x-list.screen>
</div>
