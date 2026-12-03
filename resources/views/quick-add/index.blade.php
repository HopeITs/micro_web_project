<x-layouts.hc :title="$kind === 'finance' ? __('hc.qa.finance_title') : __('hc.qa.title')">
    <div class="hc-page-head"><div><h1>{{ $kind === 'finance' ? __('hc.qa.finance_title') : __('hc.qa.title') }}</h1><p>{{ $kind === 'finance' ? __('hc.qa.finance_intro') : __('hc.qa.intro') }}</p></div></div>
    <livewire:quick-add :kind="$kind" />
</x-layouts.hc>
