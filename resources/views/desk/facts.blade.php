{{-- X4: the three counting units for every project the account may read, and the projects per stage. --}}
@php($most = max(1, ...array_values($overview['byPath'])))
<x-hc.card class="hc-home-facts" :title="__('desk.overview')">
    <x-hc.reach :reach="$overview['reach']"/>
    <h3>{{ __('hc.home_by_path') }}</h3>
    <ul class="hc-stage-bars">
        @foreach($overview['byPath'] as $group => $count)
            <li>
                <a href="{{ route('projects.index', ['locale' => app()->getLocale(), 'f' => ['state' => ['op' => 'in', 'values' => $overview['stageStates'][$group]]]]) }}" data-home-stage="{{ $group }}">
                    <span>{{ __('hc.path_group_'.$group) }}</span>
                    <i aria-hidden="true"><b class="is-{{ \App\Support\ProjectStatus::groupTone($group) ?? 'plain' }}" style="width: {{ round($count / $most * 100, 1) }}%"></b></i>
                    <strong class="num">{{ number_format($count) }}</strong>
                </a>
            </li>
        @endforeach
    </ul>
</x-hc.card>
