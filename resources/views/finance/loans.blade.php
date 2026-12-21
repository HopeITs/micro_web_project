<x-layouts.hc :title="__('finance.section.title')">
    <div class="hc-page-head"><div><h1>{{ __('finance.section.title') }}</h1><p>{{ __('finance.loans.intro') }}</p></div>
        {{-- X7 T7c: add a loan and funding from the list, like special cases: choose the project by number or beneficiary name (only cities where finance can be recorded). --}}
        @if(app(\App\Services\AccountAccess::class)->citiesWithAll(auth()->user(), ['finance.manage', 'finance.view', 'applications.view'])->isNotEmpty())
            @include('smart-search.analyze-button', ['ds' => 'search_loans'])
    <livewire:project-picker target="finance.show" capability="finance.manage" :label="__('hc.nav_add_loan')" />
        @endif
    </div>
    @include('partials.section-tabs', ['section' => 'finance', 'current' => 'loans'])
    <livewire:loans-list />
</x-layouts.hc>
