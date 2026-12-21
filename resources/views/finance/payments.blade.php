<x-layouts.hc :title="__('finance.section.title')">
    <div class="hc-page-head"><div><h1>{{ __('finance.section.title') }}</h1><p>{{ __('finance.payments.intro') }}</p></div>
        {{-- X7 T6: record a loan and funding from here too: choose the project by number or beneficiary name (only cities where finance can be recorded). --}}
        @if(app(\App\Services\AccountAccess::class)->citiesWithAll(auth()->user(), ['finance.manage', 'finance.view', 'applications.view'])->isNotEmpty())
            @include('smart-search.analyze-button', ['ds' => 'installments'])
    <livewire:project-picker target="finance.show" capability="finance.manage" :label="__('hc.nav_add_loan')" />
        @endif
    </div>
    @include('partials.section-tabs', ['section' => 'finance', 'current' => 'payments'])
    <livewire:payment-schedule />
</x-layouts.hc>
