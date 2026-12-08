@php($en = app()->getLocale() === 'en')
<x-hc.card :title="__('hc.by_city')" :flush="true">
    <div class="hc-table-wrap">
    <table class="hc-table" data-smart="off">
        <thead><tr><th>{{ __('hc.city') }}</th><th class="num">{{ __('hc.stat_projects') }}</th><th class="num">{{ __('hc.stat_beneficiaries') }}</th><th class="num">{{ __('hc.stat_financed') }}</th><th>{{ __('hc.collected') }}</th></tr></thead>
        <tbody>
        @foreach($cities['rows'] as $row)
            <tr>
                <td><strong>{{ $en ? $row['city']->name_en : $row['city']->name_ar }}</strong> <span class="muted ltr">{{ $row['city']->code }}</span></td>
                <td class="num">{{ number_format($row['projects']) }}</td>
                <td class="num">{{ number_format($row['beneficiaries']) }}</td>
                <td class="num">{{ number_format($row['financed']) }}</td>
                <td style="min-width:140px">
                    @if($row['collected'] !== null)
                        <div style="display:flex;align-items:center;gap:8px"><div class="hc-progress" style="flex:1" role="img" aria-label="{{ $row['collected'] }}%"><span style="width: {{ $row['collected'] }}%"></span></div><span class="num">{{ $row['collected'] }}%</span></div>
                    @else <span class="muted">{{ __('hc.not_set') }}</span> @endif
                </td>
            </tr>
        @endforeach
        </tbody>
        <tfoot><tr>
            <td>{{ __('hc.total') }}</td>
            <td class="num">{{ number_format($cities['totals']['projects']) }}</td>
            <td class="num">{{ number_format($cities['totals']['beneficiaries']) }}</td>
            <td class="num">{{ number_format($cities['totals']['financed']) }}</td>
            <td></td>
        </tr></tfoot>
    </table>
    </div>
</x-hc.card>
