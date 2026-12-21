{{-- W4: the «تحليل» button of a section's list: «البحث الذكي» opened on its source ($ds), only for an account that reads it. --}}
@php($analyzeUrl = \App\Support\SmartSearch::analyzeUrl(auth()->user(), $ds))
@if($analyzeUrl !== null)
    <x-hc.button variant="secondary" size="sm" icon="chart" :href="$analyzeUrl" data-analyze="{{ $ds }}" title="{{ __('smart.analyze_hint') }}">{{ __('smart.analyze') }}</x-hc.button>
@endif
