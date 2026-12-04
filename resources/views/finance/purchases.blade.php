<x-layouts.hc :title="__('purchases_list.title')">
    <div class="hc-page-head"><div><h1>{{ __('purchases_list.title') }}</h1><p>{{ __('purchases_list.intro') }}</p></div>
        {{-- X7 T12a: add purchases from the list: choose the project by number or beneficiary name (only cities where purchasing can be recorded). --}}
        @if(app(\App\Services\AccountAccess::class)->citiesWithAll(auth()->user(), ['purchasing.manage', 'purchasing.view', 'applications.view'])->isNotEmpty())
            <livewire:project-picker target="purchasing.show" capability="purchasing.manage" :label="__('purchases_list.add')" />
        @endif
    </div>
    <livewire:purchases-list />
</x-layouts.hc>
