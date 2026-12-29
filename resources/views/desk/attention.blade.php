{{-- Where attention is needed: each city's numbers, each one opening its list in that city. --}}
<section class="hc-card" aria-labelledby="td-cities">
    <h2 class="hc-td-title" id="td-cities">{{ __('desk.attention') }}</h2>
    <div class="hc-td-scroll">
        <table class="hc-td-table">
            <thead><tr><th scope="col">{{ __('desk.city') }}</th>@foreach($today['attention']['columns'] as $column)<th scope="col" class="num">{{ __('desk.col.'.$column) }}</th>@endforeach</tr></thead>
            <tbody>
                @foreach($today['attention']['rows'] as $row)
                    <tr>
                        <th scope="row">{{ $row['city'] }}</th>
                        @foreach($today['attention']['columns'] as $column)
                            @php $cell = $row['cells'][$column] ?? ['count' => null]; @endphp
                            <td class="num" data-cell="{{ $column }}">@if(! $cell['count']){{ $cell['count'] ?? '—' }} @else <a href="{{ $cell['href'] }}" aria-label="{{ __('desk.col.'.$column) }}{{ app()->isLocale('ar') ? '،' : ',' }} {{ $row['city'] }}: {{ number_format($cell['count']) }}">{{ number_format($cell['count']) }}</a> @endif</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
