{{-- X17.4: the reports screen and one report as a paper (App\Livewire\ReportsPage). Styles: report-paper.css; the editors' fields: reports.css. --}}
@php($locale = app()->getLocale())
<div class="rpb rpt" x-data
    x-on:report-print.window="if (! window.open($event.detail.url, '_blank')) { window.location.href = $event.detail.url }"
    x-on:report-scroll.window="$nextTick(() => setTimeout(() => { const el = document.getElementById($event.detail.id); if (el) { el.scrollIntoView({ block: 'start' }); el.classList.add('is-flash'); setTimeout(() => el.classList.remove('is-flash'), 3500) } }, 60))"
    x-on:report-focus.window="$nextTick(() => setTimeout(() => document.getElementById($event.detail.id)?.focus(), 60))">

    @if($message)
        <x-hc.alert type="success" class="rpb-alert" wire:key="rp-msg">{{ $message }}</x-hc.alert>
    @endif

    @if(! $open)
        @if($error)
            <x-hc.alert type="danger" class="rpb-alert" wire:key="rp-err">{{ $error }}</x-hc.alert>
        @endif
        @if($mine)
            {{-- "My report" with nothing collected yet --}}
            <h1 class="rpt-h1">{{ __('basket.mine') }}</h1>
            <x-hc.empty :title="__('basket.empty_title')" icon="file">{{ __('basket.empty_text') }}
                <x-slot:action><x-hc.button :href="route('analyze', ['locale' => $locale])" data-basket-back>{{ __('basket.back') }}</x-hc.button></x-slot:action>
            </x-hc.empty>
        @else
            @include('livewire.reports-page.start')
        @endif
    @else
        @include('livewire.reports-page.paper')
    @endif
</div>
