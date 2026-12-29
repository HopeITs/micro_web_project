@php
    $locale = app()->getLocale();
    $pct = fn (?int $p) => $p === null ? '—' : $p.'%';
    $barTone = fn (?int $p) => $p === null ? '' : ($p >= 100 ? 'is-ok' : ($p >= 60 ? 'is-mid' : 'is-low'));
    $hours = fn (int $m) => $m === 0 ? '—' : intdiv($m, 60).':'.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT);
@endphp
<div data-plan-page>
    @if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif
    @if($auto !== '')<x-hc.alert type="warning" :title="__('agenda.proof.auto.title')" data-auto-notice>{{ $auto }} <a href="{{ route('agenda.index', ['locale' => app()->getLocale()]) }}">{{ __('plan.auto_see') }}</a></x-hc.alert>@endif

    <x-hc.card :flush="true">
        <div class="hc-agenda-head hc-plan-head">
            <div class="hc-agenda-nav">
                <x-hc.button size="sm" variant="ghost" wire:click="shiftMonth(-1)" :aria-label="__('agenda.prev')" data-month-prev>‹</x-hc.button>
                <h2 data-month="{{ $month }}">{{ $monthName }}</h2>
                <x-hc.button size="sm" variant="ghost" wire:click="shiftMonth(1)" :aria-label="__('agenda.next')" data-month-next>›</x-hc.button>
                <x-hc.button size="sm" variant="secondary" wire:click="thisMonth">{{ __('plan.this_month') }}</x-hc.button>
            </div>
            <div class="hc-plan-tabs" role="tablist">
                @foreach(['plan', 'report'] as $t)
                    <button type="button" role="tab" wire:click="selectTab('{{ $t }}')" aria-selected="{{ $tab === $t ? 'true' : 'false' }}" @class(['hc-plan-tab', 'is-active' => $tab === $t]) data-tab="{{ $t }}">{{ __('plan.tabs.'.$t) }}</button>
                @endforeach
            </div>
            <div class="hc-plan-tools hc-no-print">
                <x-hc.button size="sm" variant="ghost" icon="printer" onclick="window.print()" data-print>{{ __('plan.print') }}</x-hc.button>
                @if($canExport)<x-hc.button size="sm" variant="ghost" icon="download" wire:click="export" data-export>Excel</x-hc.button>@endif
            </div>
        </div>
        @if(count($allCities) > 1)
            <div class="hc-plan-cities hc-no-print" role="group" aria-label="{{ __('plan.cities') }}">
                <x-hc.chip :active="$cities === []" wire:click="$set('cities', [])" data-city="all">{{ __('plan.all_cities') }}</x-hc.chip>
                @foreach($allCities as $id => $name)
                    <x-hc.chip :active="in_array($id, array_map('intval', $cities), true)" wire:click="toggleCity({{ $id }})" data-city="{{ $id }}">{{ $name }}</x-hc.chip>
                @endforeach
            </div>
        @endif
        <p class="hc-plan-scope">{{ __('plan.scope', ['cities' => implode('، ', array_map(fn ($c) => $allCities[$c] ?? $c, $scope)), 'month' => $monthName]) }}</p>
    </x-hc.card>

    @php($all = $plan['totals']['all'] ?? ['target' => 0, 'scheduled' => 0, 'done' => 0, 'percent' => null, 'delayed' => 0, 'canceled' => 0])
    <div class="hc-counts hc-plan-summary">
        <x-hc.count-tile :count="$all['target'] ?: '—'" :label="__('plan.cols.target')" data-sum="target"/>
        <x-hc.count-tile :count="$all['scheduled']" :label="__('plan.cols.scheduled')" tone="info" data-sum="scheduled"/>
        <x-hc.count-tile :count="$all['done']" :label="__('plan.cols.done')" tone="ok" data-sum="done"/>
        <x-hc.count-tile :count="$pct($all['percent'])" :label="__('plan.cols.percent')" :tone="$all['percent'] === null ? null : ($all['percent'] >= 100 ? 'ok' : 'warn')" data-sum="percent"/>
    </div>

    @if($tab === 'plan')
        <x-hc.card :title="__('plan.plan_title')" data-plan-table>
            <x-slot:actions>
                @if($planCity !== null && $targets === null)
                    <div class="hc-plan-actions hc-no-print">
                        @if(($all['target'] ?? 0) === 0)<x-hc.button size="sm" variant="ghost" wire:click="copyPrevious" data-copy>{{ __('plan.copy_previous') }}</x-hc.button>@endif
                        <x-hc.button size="sm" variant="secondary" wire:click="editTargets" data-edit-targets>{{ __('plan.edit_targets') }}</x-hc.button>
                    </div>
                @endif
            </x-slot:actions>
            @if($planCity === null && $targets === null)
                <p class="hc-hint hc-no-print" style="margin-top:0">{{ count($scope) > 1 ? __('plan.one_city') : __('plan.read_only') }}</p>
            @endif
            <form wire:submit="saveTargets">
                <div class="hc-table-wrap">
                    <table class="hc-table hc-plan-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('plan.cols.kind') }}</th>
                                <th scope="col" class="num">{{ __('plan.cols.target') }}</th>
                                <th scope="col" class="num">{{ __('plan.cols.scheduled') }}</th>
                                <th scope="col" class="num">{{ __('plan.cols.done') }}</th>
                                <th scope="col" class="num">{{ __('plan.cols.delayed') }}</th>
                                <th scope="col" class="num">{{ __('plan.cols.canceled') }}</th>
                                <th scope="col" class="hc-plan-progress-col">{{ __('plan.cols.percent') }}</th>
                            </tr>
                        </thead>
                        @foreach(['external', 'internal'] as $place)
                            @php($t = $plan['totals'][$place] ?? null)
                            <tbody>
                                <tr class="hc-plan-group"><th scope="rowgroup" colspan="7">{{ __('agenda.places.'.$place) }}</th></tr>
                                @foreach(collect($plan['rows'])->where('place', $place) as $r)
                                    <tr wire:key="k-{{ $r['id'] }}" data-kind="{{ $r['id'] }}">
                                        <th scope="row">{{ $r['name'] }}@if(! $r['needs_project']) <span class="muted hc-plan-free">{{ __('plan.no_project') }}</span>@endif</th>
                                        <td class="num">
                                            @if($targets !== null)
                                                <input class="hc-input hc-plan-target" type="number" min="0" max="9999" inputmode="numeric" wire:model="targets.{{ $r['id'] }}" aria-label="{{ __('plan.cols.target') }} — {{ $r['name'] }}" data-target-input="{{ $r['id'] }}">
                                                @error('targets.'.$r['id'])<span class="hc-error">{{ $message }}</span>@enderror
                                            @else{{ $r['target'] ?? '—' }}@endif
                                        </td>
                                        <td class="num">{{ $r['scheduled'] ?: '—' }}</td>
                                        <td class="num"><strong>{{ $r['done'] ?: '—' }}</strong></td>
                                        <td class="num">{{ $r['delayed'] ?: '—' }}</td>
                                        <td class="num">{{ $r['canceled'] ?: '—' }}</td>
                                        <td>
                                            @if($r['percent'] !== null)
                                                <div class="hc-plan-bar {{ $barTone($r['percent']) }}" role="img" aria-label="{{ __('plan.of', ['done' => $r['done'], 'target' => $r['target']]) }}">
                                                    <span style="width: {{ min(100, $r['percent']) }}%"></span>
                                                </div>
                                                <span class="num hc-plan-pct">{{ __('plan.of', ['done' => $r['done'], 'target' => $r['target']]) }} · {{ $r['percent'] }}%</span>
                                            @else<span class="muted">—</span>@endif
                                        </td>
                                    </tr>
                                @endforeach
                                @if($t)
                                    <tr class="hc-plan-total">
                                        <th scope="row">{{ __('plan.total', ['group' => __('agenda.places.'.$place)]) }}</th>
                                        <td class="num">{{ $t['target'] ?: '—' }}</td><td class="num">{{ $t['scheduled'] }}</td><td class="num"><strong>{{ $t['done'] }}</strong></td>
                                        <td class="num">{{ $t['delayed'] }}</td><td class="num">{{ $t['canceled'] }}</td><td class="num">{{ $pct($t['percent']) }}</td>
                                    </tr>
                                @endif
                            </tbody>
                        @endforeach
                    </table>
                </div>
                @if($targets !== null)
                    <div class="hc-agenda-form-actions" style="margin-top:12px">
                        <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="saveTargets" data-save-targets>{{ __('agenda.save') }}</x-hc.button>
                        <x-hc.button type="button" variant="ghost" wire:click="cancelTargets">{{ __('agenda.cancel') }}</x-hc.button>
                    </div>
                @endif
            </form>
        </x-hc.card>
    @else
        <div class="hc-plan-report">
            {{-- 1. Activities by inside / outside (the table per kind is on the plan tab). --}}
            <x-hc.card :title="__('plan.report.activities')" data-section="activities">
                <div class="hc-table-wrap">
                    <table class="hc-table">
                        <thead><tr><th scope="col"></th><th class="num">{{ __('plan.cols.target') }}</th><th class="num">{{ __('plan.cols.done') }}</th><th class="num">{{ __('plan.cols.delayed') }}</th><th class="num">{{ __('plan.cols.canceled') }}</th><th class="num">{{ __('plan.cols.percent') }}</th></tr></thead>
                        <tbody>
                            @foreach(['external', 'internal', 'all'] as $g)
                                @php($t = $plan['totals'][$g] ?? ['target' => 0, 'done' => 0, 'delayed' => 0, 'canceled' => 0, 'percent' => null])
                                <tr @class(['hc-plan-total' => $g === 'all'])><th scope="row">{{ $g === 'all' ? __('plan.all') : __('agenda.places.'.$g) }}</th>
                                    <td class="num">{{ $t['target'] ?: '—' }}</td><td class="num"><strong>{{ $t['done'] }}</strong></td><td class="num">{{ $t['delayed'] }}</td><td class="num">{{ $t['canceled'] }}</td><td class="num">{{ $pct($t['percent']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @php($free = collect($plan['rows'])->where('needs_project', false)->filter(fn ($r) => $r['scheduled'] > 0))
                @if($free->isNotEmpty())
                    <p class="hc-plan-line">{{ __('plan.report.free') }}:
                        @foreach($free as $r)<span class="hc-plan-pill">{{ $r['name'] }} <b class="num">{{ $r['done'] }}/{{ $r['scheduled'] }}</b></span>@endforeach</p>
                @endif
            </x-hc.card>

            {{-- 2. The volunteers. --}}
            <x-hc.card :title="__('plan.report.people')" data-section="people">
                @if($people === [])<p class="muted" style="margin:0">{{ __('plan.report.no_activities') }}</p>
                @else
                    <div class="hc-table-wrap">
                        <table class="hc-table">
                            <thead><tr><th scope="col">{{ __('agenda.team') }}</th><th class="num">{{ __('plan.report.count') }}</th><th class="num">{{ __('plan.cols.done') }}</th><th class="num">{{ __('plan.report.hours') }}</th><th class="num">{{ __('agenda.places.external') }}</th><th class="num">{{ __('agenda.places.internal') }}</th><th class="num">{{ __('agenda.desk.late') }}</th></tr></thead>
                            <tbody>
                                @foreach($people as $p)
                                    <tr data-person="{{ $p['id'] }}"><th scope="row">{{ $p['name'] }}</th><td class="num">{{ $p['count'] }}</td><td class="num"><strong>{{ $p['done'] }}</strong></td>
                                        <td class="num">{{ $hours($p['minutes']) }}</td><td class="num">{{ $p['external'] }}</td><td class="num">{{ $p['internal'] }}</td>
                                        <td class="num">@if($p['late'])<span class="hc-follow-late">{{ $p['late'] }}</span>@else — @endif</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-hc.card>

            {{-- 3. The projects' movement and 4. the committees. --}}
            <div class="hc-plan-two">
                <x-hc.card :title="__('plan.report.movement')" data-section="movement">
                    <ul class="hc-plan-list">
                        <li><span>{{ __('plan.report.new') }}</span><b class="num">{{ $movement['new'] }}</b></li>
                        @foreach($movement['states'] as $s)
                            <li data-state="{{ $s['name_en'] }}"><span>{{ $s['name'] }}</span><b class="num">{{ $s['count'] }}</b>
                                @if($s['reasons'] !== [])
                                    <ul class="hc-plan-reasons">@foreach(array_slice($s['reasons'], 0, 5) as $r)<li><span class="muted">{{ $r['name'] }}</span><span class="num">{{ $r['count'] }}</span></li>@endforeach</ul>
                                @endif
                            </li>
                        @endforeach
                        @if($movement['states'] === [])<li class="muted">{{ __('plan.report.no_movement') }}</li>@endif
                    </ul>
                </x-hc.card>
                <x-hc.card :title="__('plan.report.committees')" data-section="committees">
                    <ul class="hc-plan-list">
                        @foreach($committees as $c)
                            <li><span>{{ $c['name'] }}</span><b class="num">{{ __('plan.report.held', ['n' => $c['done']]) }}</b>@if($c['planned'])<span class="muted">{{ __('plan.report.planned', ['n' => $c['planned']]) }}</span>@endif</li>
                        @endforeach
                    </ul>
                    @php($decided = collect($movement['states'])->whereIn('name_en', ['Accepted', 'Delayed', 'Rejected']))
                    <p class="hc-plan-line">{{ __('plan.report.decisions') }}:
                        @forelse($decided as $d)<span class="hc-plan-pill">{{ $d['name'] }} <b class="num">{{ $d['count'] }}</b></span>@empty<span class="muted">—</span>@endforelse</p>
                </x-hc.card>
            </div>

            {{-- 6. What is late now. --}}
            <x-hc.card :title="__('plan.report.late')" data-section="late">
                <div class="hc-counts">
                    <x-hc.count-tile :count="$late['stuck']" :label="__('plan.report.late_stuck')" :tone="$late['stuck'] ? 'warn' : null" :href="route('follow.index', ['locale' => $locale, 'tab' => 'stuck'])"/>
                    <x-hc.count-tile :count="$late['rejected']" :label="__('plan.report.late_rejected')" :tone="$late['rejected'] ? 'danger' : null" :href="route('follow.index', ['locale' => $locale, 'tab' => 'rejected'])"/>
                    <x-hc.count-tile :count="$late['nobody']" :label="__('plan.report.late_nobody')" :tone="$late['nobody'] ? 'warn' : null" :href="route('follow.index', ['locale' => $locale, 'tab' => 'team'])"/>
                    <x-hc.count-tile :count="$late['activities']" :label="__('plan.report.late_activities')" :tone="$late['activities'] ? 'warn' : null" :href="route('agenda.index', ['locale' => $locale, 'tab' => 'team'])"/>
                </div>
                <p class="hc-hint" style="margin-bottom:0">{{ __('plan.report.late_now') }}</p>
            </x-hc.card>

            {{-- 7. M&E. --}}
            <x-hc.card :title="__('plan.report.monitoring')" data-section="monitoring">
                <ul class="hc-plan-list">
                    <li><span>{{ __('plan.report.me_visits') }}</span><b class="num">{{ $monitoring['me_visits'] }}</b></li>
                    @foreach($monitoring['visits'] as $v)<li><span>{{ __('plan.report.visits_kind', ['kind' => $v['kind']]) }}</span><b class="num">{{ $v['count'] }}</b></li>@endforeach
                    @if($monitoring['due'] !== null)
                    <li><span>{{ __('plan.report.installments_due') }}</span><b class="num">{{ $monitoring['paid'] }} / {{ $monitoring['due'] }}</b></li>
                    <li><span>{{ __('plan.report.installments_overdue') }}</span><b @class(['num', 'hc-follow-late' => $monitoring['overdue'] > 0])>{{ $monitoring['overdue'] }}</b></li>
                    @endif
                </ul>
            </x-hc.card>

            {{-- 5 and 8 come with their phases. --}}
            <p class="hc-hint">{{ __('plan.report.later') }}</p>

            {{-- 10. The manager's notes. --}}
            <x-hc.card :title="__('plan.report.notes')" data-section="notes">
                @if($planCity !== null && $note === null)
                    <x-slot:actions><x-hc.button size="sm" variant="secondary" wire:click="editNote" data-edit-note class="hc-no-print">{{ __('plan.report.write_note') }}</x-hc.button></x-slot:actions>
                @endif
                @if($note !== null)
                    <form wire:submit="saveNote">
                        <label class="hc-label" for="plan-note">{{ __('plan.report.notes') }}</label>
                        <textarea class="hc-textarea" id="plan-note" rows="6" maxlength="10000" wire:model="note" data-note-input></textarea>
                        <div class="hc-agenda-form-actions" style="margin-top:8px">
                            <x-hc.button type="submit" data-save-note>{{ __('agenda.save') }}</x-hc.button>
                            <x-hc.button type="button" variant="ghost" wire:click="cancelNote">{{ __('agenda.cancel') }}</x-hc.button>
                        </div>
                    </form>
                @elseif($notes === [])<p class="muted" style="margin:0">{{ __('plan.report.no_notes') }}</p>
                @else
                    @foreach($notes as $n)
                        <div class="hc-plan-note" data-note="{{ $n['city_id'] }}">
                            @if(count($scope) > 1)<strong>{{ $n['city'] }}</strong>@endif
                            <p>{!! nl2br(e($n['body'])) !!}</p>
                            <span class="muted">{{ $n['by'] }} · <bdi class="num">{{ $n['on'] }}</bdi></span>
                        </div>
                    @endforeach
                @endif
            </x-hc.card>
        </div>
    @endif
</div>
