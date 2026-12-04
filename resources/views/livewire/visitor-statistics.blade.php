@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $stages = \App\Services\Field\VisitorStatisticsService::STAGES;
@endphp
<div>
    <x-hc.list-bar :bar="$listBar"/>
    @error('from')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
    <x-hc.card :flush="true">
        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->isEmpty())
                <x-hc.empty :title="__('visits.statistics.none')" icon="users">{{ __('visits.schedule.none_hint') }}</x-hc.empty>
            @else
            <table class="hc-table stack">
                <thead><tr><th>{{ __('visits.statistics.visitor') }}</th>@foreach($stages as $s)<th class="num">{{ $s }}</th>@endforeach<th class="num">{{ __('visits.statistics.total') }}</th></tr></thead>
                <tbody>
                @foreach($rows as $i => $r)
                    <tr wire:key="v-{{ $i }}">
                        <td data-label="{{ __('visits.statistics.visitor') }}" class="full"><strong>{{ $r->name }}</strong></td>
                        @foreach($stages as $s)<td data-label="{{ $s }}" class="num">{{ $r->stages[$s] }}</td>@endforeach
                        <td data-label="{{ __('visits.statistics.total') }}" class="num"><strong>{{ $r->total }}</strong></td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot><tr>
                    <th>{{ __('visits.statistics.totals') }}</th>@foreach($stages as $s)<th class="num">{{ $totals[$s] }}</th>@endforeach<th class="num">{{ $totals['total'] }}</th>
                </tr></tfoot>
            </table>
            @endif
        </div>
    </x-hc.card>
</div>
