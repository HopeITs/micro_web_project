@php
    $locale = app()->getLocale();
    $legal = $queue === 'legal';
    $tone = ['open' => 'warn', 'printed' => 'info', 'done' => 'ok', 'logistics' => 'warn', 'team' => 'info'];
    $statusKey = $legal ? 'queues.legal.status.' : 'queues.logistics.status.';
@endphp
<div data-queue="{{ $queue }}">
    @include('partials.filters-style')
    @if($notice !== '')<x-hc.alert type="success" role="status" data-queue-notice>{{ $notice }}</x-hc.alert>@endif
    @if($errors->isNotEmpty() && $ticking === null && ! $adding)<x-hc.alert type="danger" data-queue-error>{{ __('queues.failed') }} {{ $errors->first() }}</x-hc.alert>@endif
    @if($synced !== [])
        {{-- Safety notice: rows added by themselves are said, with which projects and why. --}}
        <div class="hc-alert hc-alert-warning" role="alert" data-queue-synced>
            <x-hc.icon name="warning"/>
            <div><strong>{{ __('queues.logistics.synced', ['n' => count($synced)]) }}</strong> <bdi class="num">{{ implode(app()->isLocale('en') ? ', ' : '، ', $synced) }}</bdi>
                <x-hc.button size="sm" variant="secondary" wire:click="dismissSynced">{{ __('agenda.proof.auto.ok') }}</x-hc.button></div>
        </div>
    @endif
    @if($noLawyer !== [])
        <x-hc.alert type="warning" data-no-lawyer>{{ __('queues.legal.no_lawyer', ['cities' => implode(app()->isLocale('en') ? ', ' : '، ', $noLawyer)]) }}</x-hc.alert>
    @endif

    <x-hc.card :flush="true">
        <x-hc.list-bar :bar="$listBar" search-model="q" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>
        <div class="hc-agenda-head">
            <span class="muted">{{ __('queues.'.$queue.'.intro') }}</span>
            <x-hc.button size="sm" icon="plus" wire:click="openAdd" data-queue-add>{{ __('queues.add') }}</x-hc.button>
        </div>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
        @if($rows === [])
            <x-hc.empty :title="__('queues.none')" icon="clipboard">{{ __('queues.'.$queue.'.none_hint') }}</x-hc.empty>
        @else
            <table class="hc-table" data-smart="off">
                <thead><tr>
                    <th scope="col">{{ __('queues.project') }}</th>
                    <th scope="col">{{ __('queues.beneficiary') }}</th>
                    <th scope="col">{{ __('queues.career') }}</th>
                    @if($legal)
                        <th scope="col">{{ __('queues.kind') }}</th>
                        <th scope="col">{{ __('queues.date') }}</th>
                    @else
                        <th scope="col">{{ __('queues.logistics.tick1') }}</th>
                        <th scope="col">{{ __('queues.logistics.tick2') }}</th>
                    @endif
                    <th scope="col">{{ __('queues.state') }}</th>
                    <th scope="col"><span class="sr-only">{{ __('queues.actions') }}</span></th>
                </tr></thead>
                <tbody>
                @foreach($rows as $r)
                    <tr wire:key="q-{{ $r['id'] }}" data-queue-row="{{ $r['id'] }}" data-status="{{ $r['status'] }}">
                        <td data-label="{{ __('queues.project') }}"><a class="row-link hc-pnum" href="{{ route('projects.show', ['locale' => $locale, 'project' => $r['project_id']]) }}">{{ $r['project'] }}</a>
                            <div class="muted">{{ $r['city'] }}</div></td>
                        <td data-label="{{ __('queues.beneficiary') }}">{{ $r['beneficiary'] ?? '—' }}</td>
                        <td data-label="{{ __('queues.career') }}">{{ $r['career'] ?? '—' }}</td>
                        @if($legal)
                            <td data-label="{{ __('queues.kind') }}">{{ __('queues.legal.kinds.'.$r['kind']) }}
                                @if($r['auto'])<x-hc.badge tone="info">{{ __('queues.from_agenda') }}</x-hc.badge>@endif
                                @if($r['note'])<div class="muted">{{ $r['note'] }}</div>@endif</td>
                            <td data-label="{{ __('queues.date') }}"><span class="ltr num">{{ $r['scheduled_on'] ?? '—' }}@if($r['time']) {{ $r['time'] }}@endif</span></td>
                        @else
                            <td data-label="{{ __('queues.logistics.tick1') }}">@if($r['logistics_on'])✓ <span class="ltr num">{{ $r['logistics_on'] }}</span> · {{ $r['logistics_by'] }}@else — @endif</td>
                            <td data-label="{{ __('queues.logistics.tick2') }}">@if($r['team_on'])✓ <span class="ltr num">{{ $r['team_on'] }}</span> · {{ $r['team_by'] }}
                                <div class="muted"><span class="num">{{ $r['final_amount'] }}</span> + <span class="num">{{ $r['hold_amount'] }}</span> {{ $r['currency'] }}</div>
                                @if($r['tranche'])<div class="muted" data-row-tranche>{{ __('funding.tranche') }}: {{ $r['tranche'] }}</div>@endif @else — @endif</td>
                        @endif
                        <td data-label="{{ __('queues.state') }}"><x-hc.badge :tone="$tone[$r['status']]">{{ __($statusKey.$r['status']) }}</x-hc.badge>
                            @if($legal && $r['printed_at'])<div class="muted" data-printed>{{ __('queues.legal.printed_by', ['at' => $r['printed_at'], 'by' => $r['printed_by']]) }}</div>@endif
                            @if($legal && $r['done_on'])<div class="muted">{{ $r['done_on'] }} · {{ $r['done_by'] }}</div>@endif</td>
                        <td class="hc-queue-actions">
                            <x-hc.button size="sm" variant="secondary" icon="printer" wire:click="openPrint({{ $r['id'] }})" data-queue-print>{{ __('queues.print') }}</x-hc.button>
                            @if($legal && $r['status'] !== 'done')
                                <x-hc.button size="sm" wire:click="markDone({{ $r['id'] }})" wire:confirm="{{ __('queues.legal.confirm_done', ['kind' => __('queues.legal.kinds.'.$r['kind']), 'project' => $r['project']]) }}" data-queue-done>{{ __('queues.legal.done') }}</x-hc.button>
                            @endif
                            @if(! $legal && $r['status'] === 'logistics' && $r['can_logistics'])
                                <x-hc.button size="sm" wire:click="tickLogistics({{ $r['id'] }})" wire:confirm="{{ __('queues.logistics.confirm_tick1', ['project' => $r['project']]) }}" data-tick1>{{ __('queues.logistics.tick1_do') }}</x-hc.button>
                            @endif
                            @if(! $legal && $r['status'] === 'team' && $r['can_team'])
                                <x-hc.button size="sm" wire:click="openTeam({{ $r['id'] }})" data-tick2>{{ __('queues.logistics.tick2_do') }}</x-hc.button>
                            @endif
                            @if($r['status'] !== 'done')
                                <x-hc.button size="sm" variant="ghost" wire:click="delete({{ $r['id'] }})" wire:confirm="{{ __('queues.confirm_delete', ['project' => $r['project']]) }}" data-queue-delete>{{ __('queues.delete') }}</x-hc.button>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        </div>
    </x-hc.card>

    @if($window !== null)
        @php($w = $window['row'])
        <x-hc.drawer id="queue-print" :title="__('queues.print_title', ['project' => $w['project']])" close="closeWindows">
            <div class="hc-agenda-decision" data-print-window>
                <p style="margin:0"><strong>{{ $legal ? __('queues.legal.kinds.'.$w['kind']) : __('hc.nav_logistics_queue') }}</strong> · <bdi class="num">{{ $w['project'] }}</bdi>@if($w['beneficiary']) · {{ $w['beneficiary'] }}@endif @if($w['career']) · {{ $w['career'] }}@endif</p>
                @if($window['signatory'])
                    <x-hc.alert type="info" data-signatory>{{ __('queues.signatory', ['name' => $window['signatory']->full_name]) }}</x-hc.alert>
                @elseif($legal)
                    <x-hc.alert type="warning" data-signatory-missing>{{ __('queues.legal.no_signatory') }} <a href="{{ route('papers.settings', ['locale' => $locale]) }}">{{ __('queues.legal.settings') }}</a></x-hc.alert>
                @endif
                <p class="muted" style="margin:0">{{ __('queues.print_intro') }}</p>
                @if($window['data'])<x-hc.button variant="secondary" :href="$window['data']" data-print-data>{{ __('queues.review_data') }}</x-hc.button>@endif
                @forelse($window['papers'] as $paper => $link)
                    @if($link)
                        <x-hc.button icon="printer" :href="$link" target="_blank" rel="noopener" data-print-paper="{{ $paper }}">{{ __('queues.papers.'.$paper) }}</x-hc.button>
                    @else
                        <span class="muted" data-print-paper-missing="{{ $paper }}">{{ __('queues.papers.'.$paper) }}: {{ __('queues.paper_unavailable') }}</span>
                    @endif
                @empty
                    <x-hc.alert type="info">{{ __('queues.legal.no_paper') }}</x-hc.alert>
                @endforelse
                @if($legal)<p class="muted" style="margin:0">{{ __('queues.legal.print_not_done') }}</p>@endif
            </div>
        </x-hc.drawer>
    @endif

    @if($ticked !== null)
        <x-hc.drawer id="queue-team" :title="__('queues.logistics.tick2_title', ['project' => $ticked['project']])" close="closeWindows">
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
        <x-hc.drawer id="queue-add" :title="__('queues.add')" close="closeWindows">
            <form wire:submit="saveAdd" class="hc-agenda-decision" data-add-form>
                <x-hc.field :label="__('queues.project')" for="qa-project" :error="$errors->first('add.project')" :hint="__('queues.project_hint')" required>
                    <input id="qa-project" class="hc-input ltr" wire:model="add.project" placeholder="ALP-444" data-add-project>
                </x-hc.field>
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
