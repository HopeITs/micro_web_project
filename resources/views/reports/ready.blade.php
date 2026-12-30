{{-- X16 M4, X17.4: the ready questions of one section (App\Support\ReadyReports). --}}
<x-layouts.hc :title="__('hc.ready_reports')">
    <div class="rpt">
        <header class="rpt-head"><div>
            <h1 class="rpt-h1">{{ __(\App\Support\Sections::ALL[$section]['title']) }}</h1>
            <p class="hc-l-note">{{ __('hc.ready_reports_hint') }}</p>
        </div></header>
        @include('partials.section-tabs', ['section' => $section, 'current' => 'ready'])
        <div class="rpt-cols">
            @foreach($groups as $group)
                <section class="rpt-col">
                    <h2>{{ $group['label'] }}</h2>
                    <ul>
                        @foreach($group['items'] as $item)
                            <li><a href="{{ $item['href'] }}" data-ready-report>{{ $item['label'] }}</a></li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
    </div>
</x-layouts.hc>
