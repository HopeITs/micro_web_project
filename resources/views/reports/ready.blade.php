{{-- X16 M4: the ready reports of one section (App\Support\ReadyReports). --}}
<x-layouts.hc :title="__('hc.ready_reports')">
    <div class="hc-page-head"><div><h1>{{ __(\App\Support\Sections::ALL[$section]['title']) }}</h1><p>{{ __('hc.ready_reports_hint') }}</p></div></div>
    @include('partials.section-tabs', ['section' => $section, 'current' => 'ready'])
    @foreach($groups as $group)
        <x-hc.card :title="$group['label']">
            <div class="hc-chips">
                @foreach($group['items'] as $item)
                    <a class="hc-chip" href="{{ $item['href'] }}" data-ready-report>
                        <x-hc.icon :name="['chart' => 'chart', 'table' => 'table', 'records' => 'clipboard'][$item['mode']]" :size="15"/>{{ $item['label'] }}
                    </a>
                @endforeach
            </div>
        </x-hc.card>
    @endforeach
</x-layouts.hc>
