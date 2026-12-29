{{--
    X17.3.2: the lawyer's queue and the logistics queue in the new list look (<x-list.plain>). A row carries one button, its next step, for who
    may do it; the name of the row (the whole card on a phone) opens its window with the facts, the papers and every action.
--}}
@php
    $locale = app()->getLocale();
    $legal = $queue === 'legal';
    $statusKey = $legal ? 'queues.legal.status.' : 'queues.logistics.status.';
    $icons = ['open' => 'clock', 'printed' => 'printer', 'done' => 'check', 'logistics' => 'truck', 'team' => 'clock'];
    $sep = app()->isLocale('en') ? ', ' : '، ';
    $money = fn ($v) => number_format((float) $v, fmod((float) $v, 1.0) === 0.0 ? 0 : 2);
    $columns = ['project' => ['label' => __('queues.project'), 'kind' => 'text'], 'beneficiary' => ['label' => __('queues.beneficiary'), 'kind' => 'text'], 'city' => ['label' => __('queues.city'), 'kind' => 'text'],
        'career' => ['label' => __('queues.career'), 'kind' => 'text'],
        ...($legal ? ['kind' => ['label' => __('queues.kind'), 'filter' => $kindPick], 'date' => ['label' => __('queues.date'), 'kind' => 'date']]
            : ['tick1' => ['label' => __('queues.logistics.tick1'), 'kind' => 'date'], 'tick2' => ['label' => __('queues.logistics.tick2'), 'kind' => 'date'], 'amount' => ['label' => __('queues.logistics.final_amount'), 'kind' => 'number']]),
        'state' => ['label' => __('queues.state')]];
@endphp
<div class="mo-page" data-queue="{{ $queue }}" data-file-order="{{ $fileOrder }}">
    @if($notice !== '')<x-hc.alert type="success" role="status" data-queue-notice>{{ $notice }}</x-hc.alert>@endif
    @if($errors->isNotEmpty() && $ticking === null && ! $adding && $window === null)<x-hc.alert type="danger" data-queue-error>{{ $errors->has('picked') ? '' : __('queues.failed') }} {{ $errors->first() }}</x-hc.alert>@endif
    @if($synced !== [])
        {{-- Safety notice: rows added by themselves are said, with which projects and why. --}}
        <div class="hc-alert hc-alert-warning" role="alert" data-queue-synced>
            <x-hc.icon name="warning"/>
            <div><strong>{{ __('queues.logistics.synced', ['n' => count($synced)]) }}</strong> <bdi class="num">{{ implode($sep, $synced) }}</bdi>
                <x-hc.button size="sm" variant="secondary" wire:click="dismissSynced">{{ __('agenda.proof.auto.ok') }}</x-hc.button></div>
        </div>
    @endif

    <x-list.plain :bar="$listBar" search-model="q" :all="__('queues.'.$queue.'.all_title')" :noun="__('queues.'.$queue.'.noun')" :count="trans_choice('queues.count', count($rows), ['count' => number_format(count($rows))])" :total="count($rows)"
        :columns="$columns" :sort="ltrim($sort, '-')" :dir="str_starts_with($sort, '-') ? 'desc' : 'asc'" table="mo-table" empty-icon="clipboard" :empty-title="__('queues.none')" :empty-text="__('queues.'.$queue.'.none_hint')"
        :row-actions="$pickActions" :pick-total="count($shown)">
        @if($pickActions !== [])<x-slot:lead><x-list.tick/></x-slot:lead> @endif
        @if($legal)
            <x-slot:above>
                <x-list.calendar :look="$calendar === null ? 'list' : 'cal'" :month="$calendar['month'] ?? ''" :weeks="$calendar['weeks'] ?? []" :days="$calendar['days'] ?? []" :day="$calendar['day'] ?? ''">
                    <x-slot:counts>
                        @if($calendar !== null)
                            <span data-month-count="{{ $calendar['total'] }}">{{ trans_choice('queues.calendar.count', $calendar['total'], ['count' => number_format($calendar['total'])]) }}</span>
                            @if($undated)<span data-undated>{{ __('queues.calendar.no_date', ['n' => $undated]) }}</span>@endif
                        @endif
                    </x-slot:counts>
                </x-list.calendar>
            </x-slot:above>
        @endif
        <x-slot:actions><x-hc.button size="sm" icon="plus" wire:click="openAdd" data-queue-add><span>{{ __('queues.add') }}</span></x-hc.button></x-slot:actions>
        <x-slot:notes>
            @if($noLawyer !== [])<x-hc.alert type="warning" data-no-lawyer>{{ __('queues.legal.no_lawyer', ['cities' => implode($sep, $noLawyer)]) }}</x-hc.alert>@endif
        </x-slot:notes>
        <x-slot:last><th scope="col"><span class="sr-only">{{ __('queues.actions') }}</span></th></x-slot:last>

        <tbody>
        @if($shown === [])<tr class="hc-l-empty"><td colspan="{{ count($columns) + 1 + ($pickActions === [] ? 0 : 1) }}"><p class="hc-l-none ag-none">{{ __('queues.calendar.none_day') }}</p></td></tr>@endif
        @foreach($shown as $r)
            @php
                $kind = $legal ? __('queues.legal.kinds.'.$r['kind']) : '';
                $about = $legal ? implode(' · ', array_filter([$r['auto'] ? __('queues.from_agenda') : null, $r['note']])) : '';
                $when = ! $legal ? '' : ($r['done_on'] ? $r['done_on'].' · '.$r['done_by'] : ($r['printed_at'] ? __('queues.legal.printed_by', ['at' => $r['printed_at'], 'by' => $r['printed_by']]) : ''));
            @endphp
            <tr wire:key="q-{{ $r['id'] }}" data-queue-row="{{ $r['id'] }}" data-status="{{ $r['status'] }}" @if($pickActions !== []) data-row="{{ $r['id'] }}" :class="isOn('{{ $r['id'] }}') && 'is-picked'" @endif>
                @if($pickActions !== [])<x-list.tick :id="$r['id']" :name="$r['project']"/>@endif
                <td data-label="{{ $columns['project']['label'] }}"><a class="row-link hc-pnum" href="{{ route('projects.show', ['locale' => $locale, 'project' => $r['project_id']]) }}">{{ $r['project'] }}</a></td>
                <td class="is-title" data-label="{{ $columns['beneficiary']['label'] }}">
                    <button type="button" class="row-link" wire:click="openPrint({{ $r['id'] }})" title="{{ __('queues.open') }}" aria-haspopup="dialog" data-queue-open><span>{{ $r['beneficiary'] ?? $r['project'] }}</span></button>
                    <x-list.phone-card :words="$legal ? [$r['project'], $kind, (string) $r['scheduled_on']] : [$r['project'], $r['city']]" click="openPrint({{ $r['id'] }})"/>
                </td>
                <td data-label="{{ $columns['city']['label'] }}">{{ $r['city'] }}</td>
                <td data-label="{{ $columns['career']['label'] }}">@if($r['career'])<span class="hc-l-text">{{ $r['career'] }}</span>@else<span class="hc-l-none">—</span>@endif</td>
                @if($legal)
                    <td data-label="{{ $columns['kind']['label'] }}"><x-list.value :filter="$kindPick" :value="$r['kind']"><span class="mo-one">{{ $kind }}</span></x-list.value>@if($about !== '')<span class="mo-sub" title="{{ $about }}">{{ $about }}</span>@endif</td>
                    <td data-label="{{ $columns['date']['label'] }}">@if($r['scheduled_on'])<span class="ltr num mo-date" dir="ltr">{{ $r['scheduled_on'] }}@if($r['time']) {{ $r['time'] }}@endif</span>@else<span class="hc-l-none">—</span>@endif</td>
                @else
                    @foreach(['tick1' => ['logistics_on', 'logistics_by'], 'tick2' => ['team_on', 'team_by']] as $key => [$on, $by])
                        <td data-label="{{ $columns[$key]['label'] }}">@if($r[$on])<span class="mo-one"><span class="ltr num">{{ $r[$on] }}</span></span><span class="mo-sub mo-by" title="{{ $r[$by] }}">{{ $r[$by] }}</span>@else<span class="hc-l-none">—</span>@endif</td>
                    @endforeach
                    <td class="num" data-label="{{ $columns['amount']['label'] }}">
                        @if($r['team_on'])
                            <span class="mo-one" title="{{ __('queues.logistics.final_amount') }} + {{ __('queues.logistics.hold_amount') }}"><bdi>{{ $money($r['final_amount']) }}@if((float) $r['hold_amount'] > 0) + {{ $money($r['hold_amount']) }}@endif {{ $r['currency'] }}</bdi></span>
                            @if($r['tranche'])<span class="mo-sub mo-by" title="{{ __('funding.tranche') }}: {{ $r['tranche'] }}" data-row-tranche>{{ $r['tranche'] }}</span>@endif
                        @else<span class="hc-l-none">—</span>@endif
                    </td>
                @endif
                <td class="is-state" data-label="{{ $columns['state']['label'] }}"><x-list.row-state :cell="['text' => __($statusKey.$r['status']), 'tone' => $r['status'] === 'done' ? 'ok' : null, 'icon' => $icons[$r['status']]]"/>
                    @if($when !== '')<span class="mo-sub" title="{{ $when }}" @if($r['printed_at']) data-printed @endif>{{ $when }}</span>@endif</td>
                {{-- The next step only: the papers, then "done" (a kind without a paper starts there); the two ticks of logistics. --}}
                <td class="mo-act">
                    @if($legal && $r['status'] === 'open' && $r['papers'] !== [])
                        <x-hc.button size="sm" variant="secondary" wire:click="openPrint({{ $r['id'] }})" data-queue-print>{{ __('queues.print') }}</x-hc.button>
                    @elseif($legal && $r['status'] !== 'done')
                        <x-hc.button size="sm" variant="secondary" wire:click="markDone({{ $r['id'] }})" wire:confirm="{{ __('queues.legal.confirm_done', ['kind' => $kind, 'project' => $r['project']]) }}" data-queue-done>{{ __('queues.legal.done') }}</x-hc.button>
                    @elseif(! $legal && $r['status'] === 'logistics' && $r['can_logistics'])
                        <x-hc.button size="sm" variant="secondary" wire:click="tickLogistics({{ $r['id'] }})" wire:confirm="{{ __('queues.logistics.confirm_tick1', ['project' => $r['project']]) }}" data-tick1>{{ __('queues.logistics.tick1_do') }}</x-hc.button>
                    @elseif(! $legal && $r['status'] === 'team' && $r['can_team'])
                        <x-hc.button size="sm" variant="secondary" wire:click="openTeam({{ $r['id'] }})" data-tick2>{{ __('queues.logistics.tick2_do') }}</x-hc.button>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>

        <x-slot:foot><div class="mo-notes">@if(! $legal)<p class="hc-l-note">{{ __('queues.logistics.page_intro') }}</p>@endif<p class="hc-l-note">{{ __('queues.'.$queue.'.intro') }}</p></div></x-slot:foot>
    </x-list.plain>

    @if($window !== null)
        @php($w = $window['row'])
        <x-hc.drawer class="mo-window" id="queue-print" :title="__('queues.print_title', ['project' => $w['project']])" close="closeWindows">
            <div class="hc-agenda-decision" data-print-window>
                @if($errors->isNotEmpty())<x-hc.alert type="danger" data-queue-error>{{ __('queues.failed') }} {{ $errors->first() }}</x-hc.alert>@endif
                <dl class="mo-facts">
                    <dt>{{ __('queues.project') }}</dt><dd><a class="hc-pnum" href="{{ route('projects.show', ['locale' => $locale, 'project' => $w['project_id']]) }}">{{ $w['project'] }}</a> · {{ $w['city'] }}</dd>
                    @if($w['beneficiary'])<dt>{{ __('queues.beneficiary') }}</dt><dd>{{ $w['beneficiary'] }}</dd>@endif
                    @if($w['career'])<dt>{{ __('queues.career') }}</dt><dd>{{ $w['career'] }}</dd>@endif
                    <dt>{{ __('queues.state') }}</dt><dd>{{ __($statusKey.$w['status']) }}</dd>
                    @if($legal)
                        <dt>{{ __('queues.kind') }}</dt><dd>{{ __('queues.legal.kinds.'.$w['kind']) }}@if($w['auto']) · {{ __('queues.from_agenda') }}@endif</dd>
                        @if($w['scheduled_on'])<dt>{{ __('queues.date') }}</dt><dd><span class="ltr num">{{ $w['scheduled_on'] }} {{ $w['time'] }}</span></dd>@endif
                        @if($w['note'])<dt>{{ __('queues.note') }}</dt><dd>{{ $w['note'] }}</dd>@endif
                        @if($w['printed_at'])<dt>{{ __('queues.printed') }}</dt><dd><span class="ltr num">{{ $w['printed_at'] }}</span> · {{ $w['printed_by'] }}</dd>@endif
                        @if($w['done_on'])<dt>{{ __('queues.done') }}</dt><dd><span class="ltr num">{{ $w['done_on'] }}</span> · {{ $w['done_by'] }}</dd>@endif
                    @else
                        @if($w['logistics_on'])<dt>{{ __('queues.logistics.tick1') }}</dt><dd><span class="ltr num">{{ $w['logistics_on'] }}</span> · {{ $w['logistics_by'] }}</dd>@endif
                        @if($w['team_on'])
                            <dt>{{ __('queues.logistics.tick2') }}</dt><dd><span class="ltr num">{{ $w['team_on'] }}</span> · {{ $w['team_by'] }}</dd>
                            <dt>{{ __('queues.logistics.final_amount') }}</dt><dd><bdi class="num">{{ $money($w['final_amount']) }} {{ $w['currency'] }}</bdi></dd>
                            <dt>{{ __('queues.logistics.hold_amount') }}</dt><dd><bdi class="num">{{ $money($w['hold_amount']) }} {{ $w['currency'] }}</bdi></dd>
                            @if($w['tranche'])<dt>{{ __('funding.tranche') }}</dt><dd>{{ $w['tranche'] }}</dd>@endif
                        @endif
                    @endif
                </dl>
                @if($window['signatory'])
                    <x-hc.alert type="info" data-signatory>{{ __('queues.signatory', ['name' => $window['signatory']->full_name]) }}</x-hc.alert>
                @elseif($legal)
                    <x-hc.alert type="warning" data-signatory-missing>{{ __('queues.legal.no_signatory') }} <a href="{{ route('papers.settings', ['locale' => $locale]) }}">{{ __('queues.legal.settings') }}</a></x-hc.alert>
                @endif
                <p class="muted" style="margin:0">{{ __('queues.print_intro') }}</p>
                @if($window['data'])<x-hc.button variant="secondary" :href="$window['data']" data-print-data>{{ __('queues.review_data') }}</x-hc.button>@endif
                @forelse($window['papers'] as $paper => $link)
                    @if($link)
                        <x-hc.button variant="secondary" icon="printer" :href="$link" target="_blank" rel="noopener" data-print-paper="{{ $paper }}">{{ __('queues.papers.'.$paper) }}</x-hc.button>
                    @else
                        <span class="muted" data-print-paper-missing="{{ $paper }}">{{ __('queues.papers.'.$paper) }}: {{ __('queues.paper_unavailable') }}</span>
                    @endif
                @empty
                    <x-hc.alert type="info">{{ __('queues.legal.no_paper') }}</x-hc.alert>
                @endforelse
                @if($legal)<p class="muted" style="margin:0">{{ __('queues.legal.print_not_done') }}</p>@endif
            </div>
            @if($w['status'] !== 'done')
                <x-slot:footer>
                    @if($legal)
                        <x-hc.button wire:click="markDone({{ $w['id'] }})" wire:confirm="{{ __('queues.legal.confirm_done', ['kind' => __('queues.legal.kinds.'.$w['kind']), 'project' => $w['project']]) }}" data-window-done>{{ __('queues.legal.done') }}</x-hc.button>
                    @elseif($w['status'] === 'logistics' && $w['can_logistics'])
                        <x-hc.button wire:click="tickLogistics({{ $w['id'] }})" wire:confirm="{{ __('queues.logistics.confirm_tick1', ['project' => $w['project']]) }}" data-window-tick1>{{ __('queues.logistics.tick1_do') }}</x-hc.button>
                    @elseif($w['status'] === 'team' && $w['can_team'])
                        <x-hc.button wire:click="openTeam({{ $w['id'] }})" data-window-tick2>{{ __('queues.logistics.tick2_do') }}</x-hc.button>
                    @endif
                    <x-hc.button variant="ghost" wire:click="delete({{ $w['id'] }})" wire:confirm="{{ __('queues.confirm_delete', ['project' => $w['project']]) }}" data-queue-delete>{{ __('queues.delete') }}</x-hc.button>
                </x-slot:footer>
            @endif
        </x-hc.drawer>
    @endif

    @if($ticked !== null)
        <x-hc.drawer class="mo-window" id="queue-team" :title="__('queues.logistics.tick2_title', ['project' => $ticked['project']])" close="closeWindows">
            <form wire:submit="saveTeam" class="hc-agenda-decision" data-team-form>
                <x-hc.alert type="info">{{ __('queues.logistics.tick2_intro') }}</x-hc.alert>
                <x-hc.field :label="__('queues.logistics.final_amount')" for="qt-final" :error="$errors->first('team.final_amount')" required>
                    <input id="qt-final" class="hc-input num" inputmode="decimal" wire:model="team.final_amount" data-final>
                </x-hc.field>
                <x-hc.field :label="__('queues.logistics.hold_amount')" for="qt-hold" :error="$errors->first('team.hold_amount')">
                    <input id="qt-hold" class="hc-input num" inputmode="decimal" wire:model="team.hold_amount" data-hold>
                </x-hc.field>
                <x-hc.field :label="__('queues.logistics.currency')" for="qt-cur" :error="$errors->first('team.currency')">
                    <select id="qt-cur" class="hc-select" wire:model.live="team.currency">@foreach(\App\Services\Queues\LogisticsQueue::CURRENCIES as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach</select>
                </x-hc.field>
                <x-hc.field :label="__('funding.tranche')" for="qt-tranche" :error="$errors->first('team.tranche')" :hint="__('funding.tranche_hint')">
                    <select id="qt-tranche" class="hc-select" wire:model="team.tranche" data-tranche>
                        <option value="">{{ __('funding.none_chosen') }}</option>
                        @foreach($trancheOptions as $o)
                            <option value="{{ $o['id'] }}" @disabled($o['empty'])>{{ $o['label'] }} — {{ __('funding.balance') }}: {{ number_format($o['balance'], 2) }} {{ $o['currency'] }}@if($o['expired']) ({{ __('funding.expired') }})@endif</option>
                        @endforeach
                    </select>
                </x-hc.field>
                @if($trancheOptions === [])
                    <x-hc.alert type="warning" data-no-tranche>{{ __('funding.no_tranche_in_currency', ['currency' => $this->team['currency']]) }}</x-hc.alert>
                @else
                    @php($chosen = collect($trancheOptions)->firstWhere('id', (int) $this->team['tranche']))
                    @if($chosen && $chosen['near'])<x-hc.alert type="warning" data-tranche-near>{{ __('funding.near_warning', ['balance' => number_format($chosen['balance'], 2), 'currency' => $chosen['currency']]) }}</x-hc.alert>@endif
                    @if($chosen && $chosen['expired'])<x-hc.alert type="warning" data-tranche-expired>{{ __('funding.expired_warning') }}</x-hc.alert>@endif
                @endif
                @error('team')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
                <div class="hc-form-actions">
                    <x-hc.button type="submit" wire:loading.attr="disabled" data-team-save>{{ __('queues.logistics.tick2_do') }}</x-hc.button>
                    <x-hc.button type="button" variant="ghost" wire:click="closeWindows">{{ __('agenda.cancel') }}</x-hc.button>
                </div>
            </form>
        </x-hc.drawer>
    @endif

    @if($adding)
        <x-hc.drawer class="mo-window" id="queue-add" :title="__('queues.add')" close="closeWindows">
            <form wire:submit="saveAdd" class="hc-agenda-decision" data-add-form>
                <x-hc.project-picker id="qa-project" :label="__('queues.project')" :results="$projectResults" :picked="$pickedProjectLabel" :typed="trim($projectQ) !== ''"/>
                @if($legal)
                    <x-hc.field :label="__('queues.kind')" for="qa-kind" :error="$errors->first('add.kind')">
                        <select id="qa-kind" class="hc-select" wire:model="add.kind">@foreach(\App\Services\Queues\LegalQueue::KINDS as $k)<option value="{{ $k }}">{{ __('queues.legal.kinds.'.$k) }}</option>@endforeach</select>
                    </x-hc.field>
                    <x-hc.field :label="__('queues.date')" for="qa-date" :error="$errors->first('add.date')">
                        <input id="qa-date" type="date" class="hc-input" wire:model="add.date">
                    </x-hc.field>
                    <x-hc.field :label="__('queues.time')" for="qa-time">
                        <input id="qa-time" type="time" class="hc-input" wire:model="add.time">
                    </x-hc.field>
                    <x-hc.field :label="__('queues.note')" for="qa-note">
                        <textarea id="qa-note" class="hc-input" rows="2" wire:model="add.note"></textarea>
                    </x-hc.field>
                @endif
                <div class="hc-form-actions">
                    <x-hc.button type="submit" wire:loading.attr="disabled" data-add-save>{{ __('queues.save') }}</x-hc.button>
                    <x-hc.button type="button" variant="ghost" wire:click="closeWindows">{{ __('agenda.cancel') }}</x-hc.button>
                </div>
            </form>
        </x-hc.drawer>
    @endif
</div>
