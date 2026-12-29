{{-- X16: «سجلات / تلخيص», the same rows as a list (ExplorePage) or as totals and charts (PivotWorkbench); both ways the source, cities,
     filters, conditions and search words go along. $current: 'records' or 'summary'. --}}
<div class="hc-chips hc-ss-modes" role="group" aria-label="{{ __('smart.view') }}" data-view-switch>
    <button type="button" class="hc-chip" @if($current !== 'records') wire:click="setMode('records')" @endif aria-pressed="{{ $current === 'records' ? 'true' : 'false' }}" title="{{ __('smart.view_records_hint') }}" data-view="records"><x-hc.icon name="clipboard" :size="15"/>{{ __('smart.mode_records') }}</button>
    <button type="button" class="hc-chip" @if($current !== 'summary') wire:click="toSummary" data-handoff="summary" @endif aria-pressed="{{ $current === 'summary' ? 'true' : 'false' }}" title="{{ __('smart.view_summary_hint') }}" data-view="summary"><x-hc.icon name="chart" :size="15"/><span class="hc-l-desk">{{ __('smart.mode_summary') }}</span><span class="hc-l-phone">{{ __('lists.stat') }}</span></button>
</div>
