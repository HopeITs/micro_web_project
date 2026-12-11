{{-- Strength score and axes on the Checklist (screen and paper): no owner name, no recommendations. --}}
@php($S = \App\Services\Strength\StrengthScoring::class)
@php($screen = $screen ?? false)
<div class="{{ $screen ? 'hc-table-wrap' : '' }}"><table class="{{ $screen ? 'hc-table stack' : 'grid' }}" @if($screen) data-smart="off" @endif aria-label="{{ __('strength.title') }}">
    <thead><tr><th style="width:28%">{{ __('strength.report.axis') }}</th><th style="width:14%">{{ __('strength.report.mark') }}</th><th>{{ __('strength.report.reason') }}</th></tr></thead>
    <tbody>
    @foreach($strength['axes'] as $axis)
        <tr><td data-label="{{ __('strength.report.axis') }}">{{ __('strength.axes.'.$axis['key']) }}</td><td data-label="{{ __('strength.report.mark') }}"><bdi>{{ $S::fixed((float) $axis['score'], 1) }} / {{ $S::fixed((float) $axis['max'], 1) }}</bdi></td><td data-label="{{ __('strength.report.reason') }}">{{ $S::display($axis['reason']) }}</td></tr>
    @endforeach
        <tr data-strength-total><th>{{ __('strength.report.total') }}</th><th><bdi>{{ $S::fixed((float) $strength['total'], 1) }} / 100</bdi></th><th>{{ __('strength.report.overall') }}: {{ __('strength.status.'.$strength['status']) }}</th></tr>
    </tbody>
</table></div>
