<x-layouts.hc :title="__('lookups.names.'.$list)">
    <div class="hc-pf fm st-page">
        <x-hc.back :to="route('lookups.index', ['locale' => app()->getLocale()])" :label="__('lookups.back')"/>
        <x-form.head :title="__('lookups.names.'.$list)">
            <x-slot:facts>
                <li>{{ __('lookups.groups.'.$definition['group']) }}</li>
                <li>{{ $definition['city'] ? __('lookups.city_list') : __('lookups.shared_list') }}</li>
            </x-slot:facts>
        </x-form.head>
        <livewire:lookup-editor :list="$list" />
    </div>
</x-layouts.hc>
