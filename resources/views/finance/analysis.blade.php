<x-layouts.hc :title="__('finance.section.title')">
    <div class="hc-page-head"><div><h1>{{ __('finance.section.title') }}</h1><p>{{ __('finance.section.analysis_intro') }}</p></div></div>
    @include('finance._tabs', ['current' => 'finance.analysis'])
    <livewire:pivot-workbench :datasets="['search_loans', 'installments']"/>
</x-layouts.hc>
