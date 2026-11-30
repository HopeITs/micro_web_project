<x-layouts.hc :title="__('hc.nav_home')">
    @php
        $en = app()->getLocale() === 'en';
        $locale = app()->getLocale();
        $most = max(1, ...array_values($byPath));
    @endphp
    {{-- X6.2: what the account has to do (My desk), beside the numbers of its cities. --}}
    <div class="hc-home">
        <livewire:my-desk />

        <x-hc.card class="hc-home-facts" :title="__('desk.overview')">
            {{-- X4: the three counting units for every project the account may read. --}}
            <x-hc.reach :reach="$reach"/>
            <h3>{{ __('hc.home_by_path') }}</h3>
            <ul class="hc-stage-bars">
                @foreach($byPath as $group => $count)
                    <li>
                        <a href="{{ route('projects.index', ['locale' => $locale, 'f' => ['state' => ['op' => 'in', 'values' => $stageStates[$group]]]]) }}" data-home-stage="{{ $group }}">
                            <span>{{ __('hc.path_group_'.$group) }}</span>
                            <i aria-hidden="true"><b class="is-{{ \App\Support\ProjectStatus::groupTone($group) ?? 'plain' }}" style="width: {{ round($count / $most * 100, 1) }}%"></b></i>
                            <strong class="num">{{ number_format($count) }}</strong>
                        </a>
                    </li>
                @endforeach
            </ul>
        </x-hc.card>
    </div>

    <details class="hc-home-more">
        <summary>{{ __('desk.more_details') }}</summary>
        <div class="hc-grid hc-grid-2">
            <x-hc.card :title="__('hc.by_city')" :flush="true">
                <div class="hc-table-wrap">
                <table class="hc-table" data-smart="off">
                    <thead><tr><th>{{ __('hc.city') }}</th><th class="num">{{ __('hc.stat_projects') }}</th><th class="num">{{ __('hc.stat_beneficiaries') }}</th><th class="num">{{ __('hc.stat_financed') }}</th><th>{{ __('hc.collected') }}</th></tr></thead>
                    <tbody>
                    @foreach($perCity as $row)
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
                        <td class="num">{{ number_format($reach['projects']) }}</td>
                        <td class="num">{{ number_format($reach['beneficiaries']) }}</td>
                        <td class="num">{{ number_format($financed) }}</td>
                        <td></td>
                    </tr></tfoot>
                </table>
                </div>
            </x-hc.card>

            <x-hc.card :title="__('hc.recent')" :flush="true">
                <x-slot:actions><x-hc.button variant="ghost" size="sm" :href="route('projects.index', ['locale' => $locale])">{{ __('hc.all_projects') }}</x-hc.button></x-slot:actions>
                <div class="hc-table-wrap">
                {{-- Only the latest few projects: searching them here would mislead. --}}
                <table class="hc-table" data-smart="off">
                    <tbody>
                    @foreach($recent as $p)
                        @php $person = $p->projectApplicants->first()?->person; @endphp
                        <tr>
                            <td><a class="row-link" href="{{ route('projects.show', ['locale' => $locale, 'project' => $p->id]) }}"><x-hc.project-number :code="$p->city->code" :number="$p->project_number"/></a></td>
                            <td>{{ $person ? $person->first_name.' '.$person->last_name : __('hc.not_set') }}<br><span class="muted" style="font-size:.85rem">{{ $p->name }}</span></td>
                            <td class="num muted">{{ $p->request_date?->format('Y-m-d') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                </div>
            </x-hc.card>
        </div>
    </details>
</x-layouts.hc>
