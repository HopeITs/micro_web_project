@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $name = fn ($row) => $en && $row->name_en ? $row->name_en : $row->name_ar;
@endphp
<div>
    @include('partials.filters-style')
    @if($notice)<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif

@if($mine)
    <x-hc.card :flush="true">
        {{-- X7 T10b: the three boards are the tabs of the shared list bar (counts under the current filters). --}}
        <x-hc.list-bar :bar="$listBar" :tabs-only="true"/>
        <div class="hc-toolbar"><span class="muted" aria-live="polite">{{ __('staff.tasks.mine_total', ['count' => number_format($total)]) }}</span></div>
        @if($projects->isEmpty())
            <x-hc.empty :title="$responsible ? __('staff.tasks.mine_none') : __('staff.tasks.mine_unassigned')" icon="task">{{ $responsible ? __('staff.tasks.mine_none_hint') : __('staff.tasks.mine_unassigned_hint') }}</x-hc.empty>
        @else
            <div class="hc-table-wrap"><table class="hc-table">
                <thead><tr><th>{{ __('staff.tasks.project') }}</th><th>{{ __('staff.tasks.beneficiary') }}</th><th>{{ __('staff.tasks.open_tasks') }}</th></tr></thead>
                <tbody>
                @foreach($projects as $p)
                    <tr wire:key="mine-{{ $p->id }}">
                        <td><a class="num ltr" href="{{ route('projects.show', ['locale' => $locale, 'project' => $p->id]) }}">{{ $p->display }}</a><div class="muted">{{ $p->name }} · {{ $p->city }}</div></td>
                        <td>{{ $p->beneficiary ?: '—' }}</td>
                        <td><div class="hc-chips">
                            @foreach($p->tasks as $t)
                                <button type="button" class="hc-chip" wire:click="toggle({{ $t->cell }}, false)" wire:confirm="{{ __('staff.tasks.confirm_done', ['task' => $t->label]) }}" title="{{ __('staff.tasks.mark_done') }}">{{ $t->label }} <x-hc.icon name="check" :size="16"/></button>
                            @endforeach
                        </div></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-hc.card>
@else
    <x-hc.card :flush="true">
        {{-- X7 T10b: the shared list bar: tabs with counts, search, cities, filters drawer (multi-choice) and one Excel button for every matching project. --}}
        <x-hc.list-bar :bar="$listBar" search-model="q" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>
        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->total() === 0)
                <x-hc.empty :title="__('staff.tasks.empty')" icon="task"/>
            @else
                <table class="hc-table" data-smart="off">
                    <thead><tr>
                        <x-hc.sort-th column="number" :label="__('staff.tasks.project')" :sort="$sortKey" :dir="$sortDir"/>
                        <x-hc.sort-th column="beneficiary" :label="__('staff.tasks.beneficiary')" :sort="$sortKey" :dir="$sortDir"/>
                        <x-hc.sort-th column="state" :label="__('staff.tasks.state')" :sort="$sortKey" :dir="$sortDir"/>
                        @if($kind === 'f')<x-hc.sort-th column="loan" :label="__('staff.tasks.loan_date')" :sort="$sortKey" :dir="$sortDir"/>@endif
                        @foreach($columns as $c)<x-hc.sort-th wire:key="tbh-{{ $c->id }}" :column="'task-'.$c->id" :label="$c->label" :sort="$sortKey" :dir="$sortDir" style="min-width:6rem" :title="collect($responsible)->flatMap(fn ($byTask) => $byTask[$c->id] ?? [])->unique()->implode('، ')"/>@endforeach
                    </tr></thead>
                    <tbody>
                    @foreach($rows as $row)
                        <tr wire:key="tb-{{ $row->id }}">
                            <td><a class="num ltr" href="{{ route('projects.show', ['locale' => $locale, 'project' => $row->id]) }}">{{ $row->display }}</a><div class="muted">{{ $row->name }}</div></td>
                            <td>{{ implode('، ', $row->people) ?: '—' }}@if($row->mobile)<div class="muted num ltr">{{ $row->mobile }}</div>@endif</td>
                            <td>{{ $row->state_name ?? '—' }}</td>
                            @if($kind === 'f')<td class="num ltr">{{ $row->loan_day ?? '—' }}</td>@endif
                            @foreach($columns as $c)
                                @php($cell = $row->cells[$c->id])
                                <td>
                                    @if(! $cell['exists'])<span class="muted" title="{{ __('staff.tasks.not_assigned') }}">—</span>
                                    @elseif($cell['manageable'])
                                        <button type="button" class="hc-chip" wire:click="toggle({{ $cell['id'] }}, {{ $cell['done'] ? 'true' : 'false' }})" aria-pressed="{{ $cell['done'] ? 'true' : 'false' }}" title="{{ $cell['done'] ? __('staff.tasks.mark_undone') : __('staff.tasks.mark_done') }}">{{ $cell['done'] ? '✓ '.__('staff.tasks.done') : __('staff.tasks.open') }}</button>
                                    @else<span class="{{ $cell['done'] ? 'text-success' : 'muted' }}">{{ $cell['done'] ? '✓' : '○' }}<span class="sr-only"> {{ $cell['done'] ? __('staff.tasks.done') : __('staff.tasks.open') }}</span></span>@endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </div>
        @if($rows->lastPage() > 1)
        <div class="hc-pagination">
            <span>{{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}</span>
            <div style="display:flex;gap:8px">
                @if(! $rows->onFirstPage())<x-hc.button variant="secondary" size="sm" wire:click="previousPage">{{ __('hc.previous') }}</x-hc.button>@endif
                @if($rows->hasMorePages())<x-hc.button variant="secondary" size="sm" wire:click="nextPage">{{ __('hc.next') }}</x-hc.button>@endif
            </div>
        </div>
        @endif
    </x-hc.card>
@endif
</div>
