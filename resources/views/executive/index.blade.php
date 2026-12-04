<x-layouts.hc :title="__('executive_list.title')">
    <div class="hc-page-head"><div><h1>{{ __('executive_list.title') }}</h1><p>{{ __('executive_list.intro') }}</p></div>
        {{-- X7 T12c: add an executive file from the list: choose the project by number or beneficiary name (only cities where executive files can be written). --}}
        @if(app(\App\Services\AccountAccess::class)->citiesWithAll(auth()->user(), ['executive_files.manage', 'executive_files.view', 'applications.view'])->isNotEmpty())
            <livewire:project-picker target="executive.show" capability="executive_files.manage" :label="__('executive_list.add')" />
        @endif
    </div>
    <livewire:executive-files-list />
</x-layouts.hc>
