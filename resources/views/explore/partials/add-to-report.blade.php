{{--
    X16 "+ to the report", beside the download action of the analysis, the data page and the summary. $reportMenu is null for an account
    that may not open the report documents (no button then). The result goes to the person's report basket (ReportBasket) and the
    person stays here; «تقريري: N» opens the basket. When the full editor sent the person here ("a result from the data page"), its
    report is offered too, as before (that one opens the editor).
--}}
@if($reportMenu !== null)
    <div class="hc-basket-add" x-data="{ said: '', t: null }"
         x-on:basket-added.window="said = $event.detail.text; clearTimeout(t); t = setTimeout(() => said = '', 4000)" data-add-report>
        <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" wire:click="addToBasket" wire:loading.attr="disabled" wire:target="addToBasket"
                title="{{ __('data.add_to_report_hint') }}" data-add-basket>
            <x-hc.icon name="file" :size="16"/><span class="hc-act-text">{{ __('data.add_to_report') }}</span>
        </button>
        @if(($reportMenu['basket'] ?? 0) > 0)
            <a class="hc-basket-link" href="{{ route('reports.basket', ['locale' => app()->getLocale()]) }}" data-basket-link>
                <x-hc.icon name="file" :size="16"/>{{ __('basket.mine') }}: <strong>{{ $reportMenu['basket'] }}</strong>
            </a>
        @endif
        @if($reportMenu['target'] !== null)
            <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" wire:click="addToReport({{ $reportMenu['target']['id'] }})" data-add-target>
                {{ __('data.add_to_target', ['name' => $reportMenu['target']['name']]) }}
            </button>
        @endif
        <span class="hc-basket-said" role="status" aria-live="polite" x-show="said !== ''" x-text="said" x-cloak></span>
    </div>
@endif
