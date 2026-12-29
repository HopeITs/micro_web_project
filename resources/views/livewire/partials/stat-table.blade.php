{{--
    X17.2.5: one table of the statistics page (App\Livewire\PivotWorkbench), one per currency: each row holds its label, its bar, its numbers
    and its percent, so the chart and the table are one thing. Every number and every bar is a link to its own list ($link; no link where no
    list could show exactly those rows). The largest row is black, the others grey; with a comparison each row has one bar per compared
    value with its number written beside it, and the same numbers in their own columns.
    Needs $pivot (ReportTable::pivot()), $index, $heads, $levels, $table, $link, $chartMeasure, $sentence, $dataset.
--}}
@php
    $cur = $pivot['currency'];
    $levelCount = count($levels);
    $compared = $table->hasColumns;
    $groups = $compared ? [...$pivot['cols'], ['key' => null, 'label' => __('pivot.sum')]] : [['key' => null, 'label' => '']];
    $main = collect($heads)->firstWhere('key', $chartMeasure);
    $format = fn (?float $v, array $m) => $v === null ? '—' : number_format($v, $m['money'] || fmod($v, 1.0) !== 0.0 ? 2 : 0);
    $pct = fn (?float $v) => $v === null ? '' : number_format($v, 1).'%';
    // A part of the total means something for counts and sums only; an average of the whole is not a sum of its rows.
    $adds = in_array($main['type'], ['count', 'distinct', 'persons', 'families', 'sum', 'filled', 'empty'], true);
    $grand = $pivot['grand'][$main['key']]['value'] ?? null;
    $share = ! $compared && ($adds || $main['percent'] !== null);
    $shareOf = fn (array $pairs) => $main['percent'] !== null ? ($pairs[$main['key']]['pct'] ?? null)
        : (($pairs[$main['key']]['value'] ?? null) === null || ! $grand ? null : $pairs[$main['key']]['value'] / $grand * 100);
    $series = $compared ? array_slice($pivot['cols'], 0, \App\Livewire\PivotWorkbench::CHART_SERIES) : [];
    $own = array_values(array_filter($pivot['rows'], fn ($r) => ! $r['subtotal']));
    $values = [];
    foreach ($own as $r) {
        foreach ($compared ? array_column($series, 'key') : [null] as $c) {
            $values[] = ($c === null ? $r['total'] : ($r['cells'][$c] ?? []))[$main['key']]['value'] ?? 0;
        }
    }
    $most = max([0, ...$values]);
    $width = fn (?float $v) => $most > 0 ? round(max(0, (float) $v) / $most, 4) : 0;
    // The largest outer row: named above the table; without a second level its bar is the black one.
    $outer = array_values(array_filter($pivot['rows'], fn ($r) => $r['level'] === 1 && ($r['total'][$main['key']]['value'] ?? null) !== null));
    $top = collect($outer)->sortByDesc(fn ($r) => $r['total'][$main['key']]['value'])->first();
    $topOwn = collect($own)->sortByDesc(fn ($r) => $r['total'][$main['key']]['value'] ?? -INF)->first();
    $what = fn (?array $row, ?array $col) => implode(' · ', array_filter([$row === null ? __('pivot.sum') : implode(' · ', $row['labels']), ($col['key'] ?? null) === null ? null : $col['label'], $cur], fn ($v) => $v !== null && $v !== ''));
    $name = fn (string $value, ?array $row, ?array $col, array $m) => __('pivot.open_list', ['value' => $value, 'what' => $what($row, $col), 'measure' => $m['label']]);
    $simple = ! $compared && $levelCount === 1 && count($heads) === 1;
    $previous = [];
@endphp
<x-hc.card :title="$cur !== null ? __('report_builder.in_currency', ['currency' => $cur]) : null" wire:key="pv-slice-{{ $index }}-{{ $cur }}" class="hc-sb-card">
    @if($top !== null && ($adds || count($outer) > 1))
        <p class="hc-sb-top" data-headline>{{ $adds && $grand
            ? __('pivot.top_of', ['name' => $top['label'], 'value' => $format($top['total'][$main['key']]['value'], $main), 'total' => $format($grand, $main)])
            : __('pivot.top_one', ['name' => $top['label'], 'value' => $format($top['total'][$main['key']]['value'], $main)]) }}</p>
    @endif
    @isset($charts[$index])
        @php $drawn = $charts[$index]; @endphp
        <div class="hc-sb-chart" data-links="{{ json_encode($drawn['links']) }}"
             x-data x-on:hc-chart-pick="const to = (JSON.parse($el.dataset.links)[$event.detail.series] || [])[$event.detail.key]; if (to) window.location.assign(to)">
            <x-hc.chart :type="$chartType === 'column' ? 'bar' : $chartType" :labels="$drawn['labels']" :datasets="$drawn['datasets']" data-pick="mark"
                        :data-keys="json_encode(array_map('strval', array_keys($drawn['labels'])))" :title="$main['label'].($cur !== null ? ' - '.$cur : '')"/>
        </div>
    @endisset
    @if($series !== [])
        <ul class="hc-sb-legend" aria-label="{{ __('pivot.legend') }}">
            @foreach($series as $n => $s)<li><i class="hc-sb-tone is-{{ $n + 1 }}" aria-hidden="true"></i>{{ $s['label'] }}</li>@endforeach
        </ul>
    @endif
    <div class="hc-table-wrap hc-sb-wrap">
        <table @class(['hc-sb', 'is-simple' => $simple, 'is-compared' => $compared]) data-smart="off" data-stat-table>
            <caption>{{ $sentence['measures'][$sentence['measure']] }} · {{ implode(' · ', $levels) }}{{ $compared ? ' · '.($sentence['compares'][$sentence['compare']] ?? '') : '' }}{{ $cur !== null ? ' · '.$cur : '' }}</caption>
            <thead>
                <tr>
                    @foreach($levels as $level)<th scope="col" @if($compared && count($heads) > 1) rowspan="2" @endif>{{ $level }}</th>@endforeach
                    <td class="hc-sb-bars" @if($compared && count($heads) > 1) rowspan="2" @endif></td>
                    @if($compared && count($heads) > 1)
                        @foreach($groups as $g)<th scope="colgroup" colspan="{{ count($heads) }}" class="hc-sb-group">{{ $g['label'] }}</th>@endforeach
                    @elseif($compared)
                        @foreach($groups as $g)<th scope="col" class="num">{{ $g['label'] }}</th>@endforeach
                    @else
                        @foreach($heads as $m)
                            <th scope="col" class="num">{{ $simple ? ($main['type'] === 'count' ? __('pivot.number') : $m['label']) : $m['label'] }}</th>
                            @if($share && $m['key'] === $main['key'])<th scope="col" class="num">{{ __('pivot.percent') }}</th>@endif
                        @endforeach
                    @endif
                </tr>
                @if($compared && count($heads) > 1)
                    <tr>@foreach($groups as $g)@foreach($heads as $m)<th scope="col" class="num">{{ $m['label'] }}</th>@endforeach @endforeach</tr>
                @endif
            </thead>
            {{-- The rows, then the total row, drawn the same way. --}}
            @foreach(['tbody' => $pivot['rows'], 'tfoot' => [null]] as $part => $list)
                <{{ $part }}>
                    @foreach($list as $row)
                        @php $rowKey = $row === null ? null : (string) $row['key']; @endphp
                        <tr wire:key="pv-r-{{ $index }}-{{ $row === null ? 'total' : md5($rowKey) }}" @class(['hc-sb-sub' => $row['subtotal'] ?? false, 'is-most' => $row !== null && $rowKey === (string) ($topOwn['key'] ?? '')])>
                            @if($row === null)
                                <th scope="row" colspan="{{ $levelCount }}">{{ __('pivot.sum') }}</th>
                            @elseif($row['subtotal'])
                                @for($l = 0; $l < $row['level'] - 1; $l++)<td class="hc-sb-gap"></td>@endfor
                                <th scope="row" colspan="{{ $levelCount - $row['level'] + 1 }}">{{ __('pivot.subtotal', ['value' => $row['label']]) }}</th>
                                @php $previous = []; @endphp
                            @else
                                @foreach($row['labels'] as $l => $text)
                                    @php $same = $l < $levelCount - 1 && ($previous[$l] ?? null) === $text && array_slice($previous, 0, $l) === array_slice($row['labels'], 0, $l); @endphp
                                    <th scope="row"><span @class(['hc-sb-again' => $same])>{{ $text }}</span></th>
                                @endforeach
                                @php $previous = $row['labels']; @endphp
                            @endif
                            <td class="hc-sb-bars">
                                @if($row !== null && ! $row['subtotal'])
                                    @if($compared)
                                        @foreach($series as $n => $s)
                                            @php
                                                $value = $row['cells'][$s['key']][$main['key']]['value'] ?? null;
                                                $to = $value === null ? null : $link($rowKey, (string) $s['key'], $cur, $main['key']);
                                                $shown = $format($value, $main);
                                            @endphp
                                            @if($value !== null)
                                                <{{ $to === null ? 'span' : 'a' }} class="hc-sb-bar" @if($to !== null) href="{{ $to }}" aria-label="{{ $name($shown, $row, $s, $main) }}" @endif style="--w:{{ $width($value) }}">
                                                    <span class="hc-sb-series">{{ $s['label'] }}</span><i class="hc-sb-tone is-{{ $n + 1 }}" aria-hidden="true"></i><b>{{ $shown }}</b>
                                                </{{ $to === null ? 'span' : 'a' }}>
                                            @endif
                                        @endforeach
                                    @elseif(($value = $row['total'][$main['key']]['value'] ?? null) !== null)
                                        {{-- The number beside it is the same link by name; the bar only answers the pointer. --}}
                                        @php $to = $link($rowKey, null, $cur, $main['key']); @endphp
                                        <{{ $to === null ? 'span' : 'a' }} class="hc-sb-bar" @if($to !== null) href="{{ $to }}" @endif tabindex="-1" aria-hidden="true" style="--w:{{ $width($value) }}"><i class="hc-sb-tone"></i></{{ $to === null ? 'span' : 'a' }}>
                                    @endif
                                @endif
                            </td>
                            @foreach($groups as $n => $g)
                                @php $pairs = $g['key'] === null ? ($row === null ? $pivot['grand'] : $row['total']) : ($row === null ? ($pivot['colTotals'][$g['key']] ?? []) : ($row['cells'][$g['key']] ?? [])); @endphp
                                @foreach($heads as $m)
                                    @php
                                        $pair = $pairs[$m['key']] ?? ['value' => null, 'pct' => null];
                                        $to = $pair['value'] === null ? null : $link($rowKey, $g['key'] === null ? null : (string) $g['key'], $cur, $m['key']);
                                        $shown = $format($pair['value'], $m);
                                        $inBars = $compared && $row !== null && ! $row['subtotal'] && $g['key'] !== null && $n < count($series) && $m['key'] === $main['key'];
                                    @endphp
                                    <td @class(['num', 'hc-sb-in-bars' => $inBars]) data-label="{{ $compared ? $g['label'].(count($heads) > 1 ? ' · '.$m['label'] : '') : $m['label'] }}">
                                        @if($to !== null)<a href="{{ $to }}" class="hc-sb-n" aria-label="{{ $name($shown, $row, $g, $m) }}">{{ $shown }}</a>@else<span class="hc-sb-n">{{ $shown }}</span>@endif
                                        @if($m['percent'] !== null && $pair['value'] !== null && ! ($share && $m['key'] === $main['key']))<small>{{ $pct($pair['pct']) }}</small>@endif
                                    </td>
                                    @if($share && $m['key'] === $main['key'])<td class="num hc-sb-pct" data-label="{{ __('pivot.percent') }}">{{ $pct($shareOf($pairs)) }}</td>@endif
                                @endforeach
                            @endforeach
                        </tr>
                    @endforeach
                </{{ $part }}>
            @endforeach
        </table>
    </div>
    @if($pivot['truncated'])
        <p class="hc-hint" role="status">{{ __('pivot.truncated', ['rows' => \App\Services\Reports\ReportQuery::MAX_ROWS, 'cols' => $maxCols]) }}</p>
    @endif
</x-hc.card>
