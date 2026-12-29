@php
    $locale = app()->getLocale();
    $pct = fn (?int $p) => $p === null ? '—' : $p.'%';
    $hours = fn (int $m) => $m === 0 ? '—' : intdiv($m, 60).':'.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT);
    $names = array_map(fn ($c) => $allCities[$c] ?? $c, $scope);
    $where = count($scope) > 1 && count($scope) === count($allCities) ? __('plan.in_all') : __('plan.in', ['cities' => implode(__('lists.and'), $names)]);
    $all = $plan['totals']['all'] ?? ['target' => 0, 'scheduled' => 0, 'done' => 0, 'percent' => null, 'delayed' => 0, 'canceled' => 0];
    $canCopy = $planCity !== null && $targets === null && $tab === 'plan' && ($all['target'] ?? 0) === 0;
    $canWrite = $planCity !== null && $targets === null && $tab === 'plan';
@endphp
{{--
    X13.3 in the look of X17: one title sentence, one row of conditions (month and cities), the two tabs inside the card. The numbers, the entry of
    the targets and of the note, the print and the Excel file are those of App\Services\Agenda\MonthlyReport, unchanged.
--}}
<div data-plan-page>
    @if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif
    @if($auto !== '')<x-hc.alert type="warning" :title="__('agenda.proof.auto.title')" data-auto-notice>{{ $auto }} <a href="{{ route('agenda.index', ['locale' => app()->getLocale()]) }}">{{ __('plan.auto_see') }}</a></x-hc.alert>@endif

    <x-list.frame :picks="false" :tabs-label="__('plan.title')" class="plan">
        <x-slot:head>
            <x-list.title :title="__('plan.heading.'.$tab, ['month' => $monthName, 'where' => $where])" :count="$all['target'] ? __('plan.done_of', ['done' => $all['done'], 'target' => $all['target']]) : __('plan.done_n', ['done' => $all['done']])">
                <div class="hc-l-acts" role="group" aria-label="{{ __('lists.actions') }}">
                    @if($canWrite)<button type="button" class="hc-l-btn" wire:click="editTargets" data-edit-targets><x-hc.icon name="edit" :size="18"/>{{ __('plan.edit_targets') }}</button>@endif
                    <div class="hc-l-own hc-l-desk">
                        @if($canCopy)<button type="button" class="hc-l-btn" wire:click="copyPrevious" data-copy><x-hc.icon name="copy" :size="18"/>{{ __('plan.copy_previous') }}</button>@endif
                        <button type="button" class="hc-l-btn" onclick="window.print()" data-print><x-hc.icon name="printer" :size="18"/>{{ __('plan.print') }}</button>
                        @if($canExport)<button type="button" class="hc-l-btn" wire:click="export" wire:loading.attr="disabled" wire:target="export" data-export><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>@endif
                    </div>
                    <div class="hc-l-more hc-l-phone" x-on:click.outside="moreOpen = false" x-on:keydown.escape.stop="moreOpen = false; $refs.more.focus()">
                        <button type="button" class="hc-l-btn is-icon" x-ref="more" x-on:click="moreOpen = ! moreOpen" aria-haspopup="menu" :aria-expanded="moreOpen ? 'true' : 'false'" aria-label="{{ __('lists.more_actions') }}" title="{{ __('lists.more_actions') }}" data-open="more"><span aria-hidden="true">⋮</span></button>
                        <div class="hc-l-menu is-more" x-show="moreOpen" x-cloak role="menu" x-on:click="moreOpen = false">
                            @if($canCopy)<button type="button" role="menuitem" wire:click="copyPrevious"><x-hc.icon name="copy" :size="18"/>{{ __('plan.copy_previous') }}</button>@endif
                            <button type="button" role="menuitem" onclick="window.print()"><x-hc.icon name="printer" :size="18"/>{{ __('plan.print') }}</button>
                            @if($canExport)<button type="button" role="menuitem" wire:click="export"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>@endif
                        </div>
                    </div>
                </div>
            </x-list.title>
            <div class="hc-l-bar plan-bar">
                <div class="ag-nav">
                    <button type="button" class="hc-icon-btn" wire:click="shiftMonth(-1)" aria-label="{{ __('agenda.prev') }}" title="{{ __('agenda.prev') }}" data-month-prev><x-hc.icon name="chevron" class="ag-prev"/></button>
                    <h2 data-month="{{ $month }}">{{ $monthName }}</h2>
                    <button type="button" class="hc-icon-btn" wire:click="shiftMonth(1)" aria-label="{{ __('agenda.next') }}" title="{{ __('agenda.next') }}" data-month-next><x-hc.icon name="chevron" class="ag-next"/></button>
                    <button type="button" class="hc-l-btn" wire:click="thisMonth">{{ __('plan.this_month') }}</button>
                </div>
                @if(count($allCities) > 1)
                    <div class="plan-cities" role="group" aria-label="{{ __('plan.cities') }}">
                        <button type="button" aria-pressed="{{ $cities === [] ? 'true' : 'false' }}" wire:click="$set('cities', [])" data-city="all">{{ __('plan.all_cities') }}</button>
                        @foreach($allCities as $id => $name)
                            <button type="button" aria-pressed="{{ in_array($id, array_map('intval', $cities), true) ? 'true' : 'false' }}" wire:click="toggleCity({{ $id }})" data-city="{{ $id }}">{{ $name }}</button>
                        @endforeach
                    </div>
                @endif
            </div>
        </x-slot:head>
        <x-slot:tabs>
            @foreach(['plan', 'report'] as $t)<button type="button" class="hc-l-tab" wire:click="selectTab('{{ $t }}')" aria-pressed="{{ $tab === $t ? 'true' : 'false' }}" data-tab="{{ $t }}">{{ __('plan.tabs.'.$t) }}</button>@endforeach
        </x-slot:tabs>

        <p class="plan-sums">
            @foreach(['target' => $all['target'] ?: '—', 'scheduled' => $all['scheduled'], 'done' => $all['done'], 'percent' => $pct($all['percent'])] as $key => $n)<span data-sum="{{ $key }}"><b class="num">{{ $n }}</b> {{ __('plan.cols.'.$key) }}</span>@endforeach
        </p>

    @if($tab === 'plan')
        <section class="plan-sec is-flush" aria-label="{{ __('plan.plan_title') }}" data-plan-table>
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
                                                <div class="hc-plan-bar{{ $r['percent'] >= 100 ? ' is-ok' : '' }}" role="img" aria-label="{{ __('plan.of', ['done' => $r['done'], 'target' => $r['target']]) }}">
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
                    <div class="hc-agenda-form-actions plan-form-acts">
                        <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="saveTargets" data-save-targets>{{ __('agenda.save') }}</x-hc.button>
                        <x-hc.button type="button" variant="ghost" wire:click="cancelTargets">{{ __('agenda.cancel') }}</x-hc.button>
                    </div>
                @endif
            </form>
        </section>
    @else
        <div class="hc-plan-report">
            {{-- 1. Activities by inside / outside (the table per kind is on the plan tab). --}}
            <section class="plan-sec" data-section="activities">
                <h2>{{ __('plan.report.activities') }}</h2>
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
                        @foreach($free as $r)<span class="plan-pair">{{ $r['name'] }} <b class="num">{{ $r['done'] }}/{{ $r['scheduled'] }}</b></span>@endforeach</p>
                @endif
            </section>

            {{-- 2. The volunteers. --}}
            <section class="plan-sec" data-section="people">
                <h2>{{ __('plan.report.people') }}</h2>
                @if($people === [])<p class="muted" style="margin:0">{{ __('plan.report.no_activities') }}</p>
                @else
                    <div class="hc-table-wrap">
                        <table class="hc-table">
                            <thead><tr><th scope="col">{{ __('agenda.team') }}</th><th class="num">{{ __('plan.report.count') }}</th><th class="num">{{ __('plan.cols.done') }}</th><th class="num">{{ __('plan.report.hours') }}</th><th class="num">{{ __('agenda.places.external') }}</th><th class="num">{{ __('agenda.places.internal') }}</th><th class="num">{{ __('agenda.desk.late') }}</th></tr></thead>
                            <tbody>
                                @foreach($people as $p)
                                    <tr data-person="{{ $p['id'] }}"><th scope="row">{{ $p['name'] }}</th><td class="num">{{ $p['count'] }}</td><td class="num"><strong>{{ $p['done'] }}</strong></td>
                                        <td class="num">{{ $hours($p['minutes']) }}</td><td class="num">{{ $p['external'] }}</td><td class="num">{{ $p['internal'] }}</td>
                                        <td class="num">@if($p['late'])<span class="is-late">{{ $p['late'] }}</span>@else — @endif</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            {{-- 3. The projects' movement and 4. the committees. --}}
            <div class="hc-plan-two">
                <section class="plan-sec" data-section="movement">
                <h2>{{ __('plan.report.movement') }}</h2>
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
                </section>
                <section class="plan-sec" data-section="committees">
                <h2>{{ __('plan.report.committees') }}</h2>
                    <ul class="hc-plan-list">
                        @foreach($committees as $c)
                            <li><span>{{ $c['name'] }}</span><b class="num">{{ __('plan.report.held', ['n' => $c['done']]) }}</b>@if($c['planned'])<span class="muted">{{ __('plan.report.planned', ['n' => $c['planned']]) }}</span>@endif</li>
                        @endforeach
                    </ul>
                    @php($decided = collect($movement['states'])->whereIn('name_en', ['Accepted', 'Delayed', 'Rejected']))
                    <p class="hc-plan-line">{{ __('plan.report.decisions') }}:
                        @forelse($decided as $d)<span class="plan-pair">{{ $d['name'] }} <b class="num">{{ $d['count'] }}</b></span>@empty<span class="muted">—</span>@endforelse</p>
                </section>
            </div>

            {{-- 6. What is late now. --}}
            <section class="plan-sec" data-section="late">
                <h2>{{ __('plan.report.late') }}</h2>
                <ul class="hc-plan-list">
                    @foreach(['stuck' => route('follow.index', ['locale' => $locale, 'tab' => 'stuck']), 'rejected' => route('follow.index', ['locale' => $locale, 'tab' => 'rejected']),
                        'nobody' => route('follow.index', ['locale' => $locale, 'tab' => 'team']), 'activities' => route('agenda.index', ['locale' => $locale, 'tab' => 'team'])] as $key => $url)
                        <li><a href="{{ $url }}" data-late="{{ $key }}">{{ __('plan.report.late_'.$key) }}</a><b @class(['num', 'is-late' => $late[$key] > 0])>{{ $late[$key] }}</b></li>
                    @endforeach
                </ul>
                <p class="hc-hint" style="margin-bottom:0">{{ __('plan.report.late_now') }}</p>
            </section>

            {{-- 7. M&E. --}}
            <section class="plan-sec" data-section="monitoring">
                <h2>{{ __('plan.report.monitoring') }}</h2>
                <ul class="hc-plan-list">
                    <li><span>{{ __('plan.report.me_visits') }}</span><b class="num">{{ $monitoring['me_visits'] }}</b></li>
                    @foreach($monitoring['visits'] as $v)<li><span>{{ __('plan.report.visits_kind', ['kind' => $v['kind']]) }}</span><b class="num">{{ $v['count'] }}</b></li>@endforeach
                    @if($monitoring['due'] !== null)
                    <li><span>{{ __('plan.report.installments_due') }}</span><b class="num">{{ $monitoring['paid'] }} / {{ $monitoring['due'] }}</b></li>
                    <li><span>{{ __('plan.report.installments_overdue') }}</span><b @class(['num', 'is-late' => $monitoring['overdue'] > 0])>{{ $monitoring['overdue'] }}</b></li>
                    @endif
                </ul>
            </section>

            {{-- 5 and 8 come with their phases. --}}
            <p class="hc-hint">{{ __('plan.report.later') }}</p>

            {{-- 10. The manager's notes. --}}
            <section class="plan-sec" data-section="notes">
                <h2>{{ __('plan.report.notes') }}</h2>
                @if($planCity !== null && $note === null)<button type="button" class="hc-l-btn hc-no-print plan-sec-act" wire:click="editNote" data-edit-note><x-hc.icon name="edit" :size="18"/>{{ __('plan.report.write_note') }}</button>@endif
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
            </section>
        </div>
    @endif

        <x-slot:foot>
            @if($tab === 'plan' && $planCity === null && $targets === null)<p class="hc-l-note hc-no-print">{{ count($scope) > 1 ? __('plan.one_city') : __('plan.read_only') }}</p>@endif
            <p class="hc-l-note hc-no-print">{{ __('plan.intro') }}</p>
        </x-slot:foot>
    </x-list.frame>
</div>
