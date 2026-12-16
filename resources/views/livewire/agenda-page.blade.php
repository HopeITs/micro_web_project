@php
    $locale = app()->getLocale();
    // Syrian month names (كانون الأول, not ديسمبر).
    $dateLocale = $locale === 'ar' ? 'ar_SY' : 'en';
    $dayName = fn (string $d) => \Illuminate\Support\Carbon::parse($d)->locale($dateLocale)->translatedFormat('l j F');
    $weekdays = collect(range(0, 6))->map(fn ($i) => \Illuminate\Support\Carbon::parse('2026-12-12')->addDays($i)->locale($dateLocale)->translatedFormat($locale === 'ar' ? 'l' : 'D'));
    $tone = ['scheduled' => 'info', 'in_progress' => 'warn', 'done' => 'ok', 'delayed' => 'warn', 'canceled' => null];
@endphp
<div data-agenda>
    @include('partials.filters-style')
    @if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif
    @if($errors->isNotEmpty() && $proofWin === null && $decision === null && $editing === null)<x-hc.alert type="danger">{{ __('agenda.failed') }} {{ $errors->first() }}</x-hc.alert>@endif
    @if($auto['done'] !== [] || $auto['created'] !== [])
        {{-- Safety notice (owner, 15 Dec 2026): every automatic change is said, with what, which project and why. --}}
        <div class="hc-alert hc-alert-warning" role="alert" data-auto-notice>
            <x-hc.icon name="warning"/>
            <div><strong>{{ __('agenda.proof.auto.title') }}</strong>
            @foreach(['done', 'created'] as $what)
                @if($auto[$what] !== [])
                    <span class="hc-agenda-auto-head">{{ __('agenda.proof.auto.'.$what, ['n' => count($auto[$what])]) }}</span>
                    <ul class="hc-agenda-auto-list" data-auto="{{ $what }}">
                        @foreach($auto[$what] as $x)
                            <li><a href="{{ route('projects.show', ['locale' => $locale, 'project' => $x['project_id']]) }}#progress">{{ __('agenda.proof.auto.item', ['kind' => $x['kind'], 'project' => $x['project'], 'date' => $x['date'], 'record' => $x['record']]) }}</a></li>
                        @endforeach
                    </ul>
                @endif
            @endforeach
            <x-hc.button size="sm" variant="secondary" wire:click="dismissAuto" data-auto-ok>{{ __('agenda.proof.auto.ok') }}</x-hc.button>
            </div>
        </div>
    @endif

    <x-hc.card :flush="true">
        <x-hc.list-bar :bar="$listBar" search-model="q" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-agenda-head">
            <div class="hc-agenda-nav">
                <x-hc.button size="sm" variant="ghost" wire:click="shiftMonth(-1)" :aria-label="__('agenda.prev')" data-month-prev>‹</x-hc.button>
                <h2 data-month="{{ $month }}">{{ $monthName }}</h2>
                <x-hc.button size="sm" variant="ghost" wire:click="shiftMonth(1)" :aria-label="__('agenda.next')" data-month-next>›</x-hc.button>
                <x-hc.button size="sm" variant="secondary" wire:click="today">{{ __('agenda.today') }}</x-hc.button>
            </div>
            <span class="muted hc-agenda-counts">
                @foreach(\App\Services\Agenda\Agenda::STATUSES as $s)@if($counts[$s] ?? 0)<span>{{ __('agenda.status.'.$s) }}: <b class="num">{{ $counts[$s] }}</b></span>@endif @endforeach
            </span>
            @if($canAdd)<x-hc.button size="sm" icon="plus" wire:click="add" data-agenda-add>{{ __('agenda.add') }}</x-hc.button>@endif
        </div>

        <div class="hc-agenda-month" role="grid" aria-label="{{ $monthName }}" wire:loading.class="opacity-60">
            <div class="hc-agenda-row hc-agenda-weekdays" role="row">@foreach($weekdays as $w)<span role="columnheader">{{ $w }}</span>@endforeach</div>
            @foreach($weeks as $week)
                <div class="hc-agenda-row" role="row">
                    @foreach($week as $d)
                        @if($d === null)<span class="hc-agenda-day is-out" role="gridcell"></span>
                        @else
                            @php($items = $byDay[$d] ?? [])
                            <button type="button" role="gridcell" wire:key="d-{{ $d }}" wire:click="pickDay('{{ $d }}')" data-day="{{ $d }}"
                                @class(['hc-agenda-day', 'is-today' => $d === $today, 'is-picked' => $d === $day]) aria-pressed="{{ $d === $day ? 'true' : 'false' }}">
                                <span class="hc-agenda-date num">{{ (int) substr($d, 8) }}</span>
                                @foreach(array_slice($items, 0, 3) as $it)
                                    <span class="hc-agenda-chip is-{{ $it['status'] }}">@if($it['starts_at'])<bdi class="num">{{ $it['starts_at'] }}</bdi> @endif{{ $it['kind'] }}</span>
                                @endforeach
                                @if(count($items) > 3)<span class="hc-agenda-more">{{ __('agenda.more', ['n' => count($items) - 3]) }}</span>@endif
                                @if($items !== [])<span class="hc-agenda-dot num" aria-label="{{ __('agenda.count', ['n' => count($items)]) }}">{{ count($items) }}</span>@endif
                            </button>
                        @endif
                    @endforeach
                </div>
            @endforeach
        </div>
    </x-hc.card>

    {{-- The sheet of the chosen day. --}}
    <x-hc.card :title="$dayName($day)" data-day-sheet="{{ $day }}">
        @if($canAdd)
            <x-slot:actions><x-hc.button size="sm" variant="secondary" icon="plus" wire:click="add('{{ $day }}')">{{ __('agenda.add_day') }}</x-hc.button></x-slot:actions>
        @endif
        @if($dayRows === [])
            <p class="muted" style="margin:0">{{ __('agenda.none_day') }}</p>
        @else
            <ul class="hc-agenda-list">
                @foreach($dayRows as $r)
                    <li wire:key="a-{{ $r['id'] }}" data-activity="{{ $r['id'] }}" data-status="{{ $r['status'] }}">
                        <div class="hc-agenda-time num">@if($r['starts_at']){{ $r['starts_at'] }}@if($r['ends_at'])–{{ $r['ends_at'] }}@endif @else — @endif</div>
                        <div class="hc-agenda-body">
                            <strong>{{ $r['kind'] }}</strong>
                            <x-hc.badge :tone="$tone[$r['status']]">{{ __('agenda.status.'.$r['status']) }}</x-hc.badge>
                            <span class="muted">{{ __('agenda.places.'.$r['kind_place']) }}</span>
                            @if($r['project'])<div><a href="{{ route('projects.show', ['locale' => $locale, 'project' => $r['project_id']]) }}#progress"><bdi>{{ $r['project'] }}</bdi></a>@if($r['beneficiary']) · {{ $r['beneficiary'] }}@endif</div>@endif
                            <div class="muted">{{ implode('، ', array_column($r['team'], 'name')) }}@if($r['place']) · {{ $r['place'] }}@endif</div>
                            @if($r['by_step'])<div class="hc-hint">{{ __('agenda.by_step', ['step' => $r['step']]) }}</div>@endif
                            @if($r['result'])<div>{{ __('agenda.result') }}: {{ $r['result'] }}</div>@endif
                            @if($r['note'])<div class="muted">{{ $r['note'] }}</div>@endif
                            @if($r['auto'])<span class="hc-badge hc-badge-warn" data-auto-badge>{{ __('agenda.proof.auto.badge') }}</span>@endif
                        </div>
                        @if($r['can_edit'])
                            <div class="hc-agenda-actions">
                                @if(in_array($r['stored_status'], \App\Services\Agenda\Agenda::OPEN, true) && ! $r['by_step'])
                                    <x-hc.button size="sm" wire:click="markDone({{ $r['id'] }})" data-done="{{ $r['id'] }}">{{ __('agenda.mark_done') }}</x-hc.button>
                                @endif
                                <x-hc.button size="sm" variant="secondary" wire:click="edit({{ $r['id'] }})" data-edit="{{ $r['id'] }}">{{ __('agenda.edit') }}</x-hc.button>
                                <x-hc.button size="sm" variant="ghost" wire:click="delete({{ $r['id'] }})" wire:confirm="{{ __('agenda.confirm_delete_named', ['kind' => $r['kind'], 'date' => $r['on_date']]).($r['auto'] ? __('agenda.confirm_delete_auto') : '') }}" data-delete="{{ $r['id'] }}">{{ __('agenda.delete') }}</x-hc.button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-hc.card>

    @if($editing !== null)
        <x-hc.card :title="$editing === 0 ? __('agenda.new') : __('agenda.change')" id="agenda-form">
            <form wire:submit="save" class="hc-agenda-form" data-agenda-form>
                <div class="hc-agenda-project is-wide" data-project-picker>
                    <label class="hc-label" for="ag-project">{{ __('agenda.project') }}@if($smart['kind']?->needs_project) <span aria-hidden="true">*</span>@endif</label>
                    @if($smart['facts'])
                        @php($f = $smart['facts'])
                        <div class="hc-agenda-picked" data-picked="{{ $f['id'] }}">
                            <div>
                                <bdi class="num"><strong>{{ $f['label'] }}</strong></bdi>@if($f['name']) · {{ $f['name'] }}@endif
                                <div class="muted">
                                    @if($f['state']){{ $f['state'] }}@endif
                                    @if($f['next']) · {{ __('agenda.smart.next', ['step' => $f['next']]) }}@endif
                                    @if($f['responsible']) · {{ __('agenda.smart.responsible', ['name' => $f['responsible']]) }}@endif
                                </div>
                                @if($smart['kind']?->follow_step_id && in_array((int) $smart['kind']->follow_step_id, $f['done_steps'], true))
                                    <div class="hc-hint is-warn" data-step-done>{{ __('agenda.smart.step_done') }}</div>
                                @endif
                            </div>
                            <x-hc.button type="button" size="sm" variant="ghost" wire:click="clearProject" data-project-clear>{{ __('agenda.smart.change') }}</x-hc.button>
                        </div>
                    @else
                        <input class="hc-input" type="search" id="ag-project" wire:model.live.debounce.300ms="projectQ" placeholder="{{ __('agenda.smart.placeholder') }}" autocomplete="off" aria-describedby="ag-project-hint">
                        <p class="hc-hint" id="ag-project-hint">{{ __('agenda.project_hint') }}</p>
                        @php($list = trim($projectQ) !== '' ? $smart['found'] : $smart['suggested'])
                        @if(trim($projectQ) !== '' && $list === [])<p class="muted" style="margin:4px 0 0">{{ __('agenda.smart.none') }}</p>@endif
                        @if($list !== [])
                            @if(trim($projectQ) === '')<p class="hc-agenda-suggest-title">{{ $smart['kind'] ? __('agenda.smart.waiting', ['kind' => $smart['kind']->name]) : __('agenda.smart.my_files') }}</p>@endif
                            <ul class="hc-agenda-results" role="listbox" aria-label="{{ __('agenda.project') }}">
                                @foreach($list as $p)
                                    <li role="option" aria-selected="false" wire:key="pp-{{ $p['id'] }}">
                                        <button type="button" wire:click="pickProject({{ $p['id'] }})" data-pick="{{ $p['id'] }}">
                                            <bdi class="num"><strong>{{ $p['label'] }}</strong></bdi>
                                            <span>{{ $p['name'] ?? '—' }}</span>
                                            <span class="muted">@if($p['next']){{ __('agenda.smart.next', ['step' => $p['next']]) }}@else{{ $p['state'] }}@endif</span>
                                            @if($p['mine'])<x-hc.badge tone="info">{{ __('agenda.smart.mine') }}</x-hc.badge>@endif
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                    @error('form.project')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
                </div>
                @if(count($manageCities) > 1 && ! $smart['facts'])
                    <x-hc.field :label="__('agenda.city')" for="ag-city" :error="$errors->first('form.city_id')" :hint="__('agenda.city_hint')">
                        <select class="hc-select" id="ag-city" wire:model.live="form.city_id">
                            <option value="">—</option>
                            @foreach($manageCities as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                        </select>
                    </x-hc.field>
                @elseif($errors->has('form.city_id'))<p class="hc-error" role="alert">{{ $errors->first('form.city_id') }}</p>
                @endif
                <x-hc.field :label="__('agenda.kind')" for="ag-kind" :error="$errors->first('form.kind_id')" required>
                    <select class="hc-select" id="ag-kind" wire:model.live="form.kind_id" required>
                        <option value="">—</option>
                        @foreach(['external', 'internal'] as $p)
                            <optgroup label="{{ __('agenda.places.'.$p) }}">
                                @foreach($kinds->where('place', $p) as $k)<option value="{{ $k->id }}">{{ $k->name }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    @if($smart['facts'] && ($smart['facts']['next_kind_id'] ?? null) !== null && (string) $smart['facts']['next_kind_id'] === (string) ($form['kind_id'] ?? ''))<p class="hc-hint" data-kind-guessed>{{ __('agenda.smart.kind_guessed') }}</p>@endif
                </x-hc.field>
                <x-hc.field :label="__('agenda.date')" for="ag-date" :error="$errors->first('form.on_date')" required>
                    <input class="hc-input" type="date" id="ag-date" wire:model="form.on_date" required>
                </x-hc.field>
                <x-hc.field :label="__('agenda.from')" for="ag-from" :error="$errors->first('form.ends_at')">
                    <input class="hc-input" type="time" id="ag-from" wire:model.live="form.starts_at">
                </x-hc.field>
                <x-hc.field :label="__('agenda.to')" for="ag-to">
                    <input class="hc-input" type="time" id="ag-to" wire:model="form.ends_at">
                </x-hc.field>
                <x-hc.field :label="__('agenda.where')" for="ag-place">
                    <input class="hc-input" type="text" id="ag-place" wire:model="form.place" maxlength="255">
                </x-hc.field>
                <x-hc.field :label="__('agenda.status_label')" for="ag-status" :error="$errors->first('form.status')">
                    <select class="hc-select" id="ag-status" wire:model="form.status">
                        @foreach(\App\Services\Agenda\Agenda::STATUSES as $s)<option value="{{ $s }}">{{ __('agenda.status.'.$s) }}</option>@endforeach
                    </select>
                </x-hc.field>
                @php($chosenTeam = array_map('intval', $form['team'] ?? []))
                @php($responsibleId = $smart['facts']['responsible_id'] ?? null)
                <fieldset class="hc-agenda-team" x-data="{ q: '' }" data-team>
                    <legend>{{ __('agenda.team') }} <span aria-hidden="true">*</span>
                        @if($chosenTeam !== [])<span class="muted hc-agenda-team-count">{{ __('agenda.smart.chosen', ['n' => count($chosenTeam)]) }}</span>@endif
                    </legend>
                    @if($candidates->isEmpty())<p class="muted" style="margin:0">{{ __('agenda.team_city_first') }}</p>
                    @else
                        @if($candidates->count() > 10)
                            <input class="hc-input hc-agenda-team-search" type="search" x-model="q" placeholder="{{ __('agenda.smart.team_search') }}" aria-label="{{ __('agenda.smart.team_search') }}">
                        @endif
                        <div class="hc-agenda-people">
                            @foreach($candidates->sortBy(fn ($c) => [! in_array((int) $c->id, $chosenTeam, true), (int) $c->id !== $responsibleId, mb_strtolower($c->name)]) as $c)
                                @php($on = in_array((int) $c->id, $chosenTeam, true))
                                @php($roleNames = collect($c->roles ?? [])->map(fn ($r) => __('admin.bundles.'.$r) === 'admin.bundles.'.$r ? $r : __('admin.bundles.'.$r))->implode('، '))
                                <button type="button" wire:key="tm-{{ $c->id }}" wire:click="toggleMember({{ $c->id }})" @class(['hc-person', 'is-on' => $on])
                                    aria-pressed="{{ $on ? 'true' : 'false' }}" data-member="{{ $c->id }}" x-show="q === '' || {{ json_encode(mb_strtolower($c->username.' '.$c->name.' '.$roleNames)) }}.includes(q.toLowerCase())">
                                    <span class="hc-person-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($c->name, 0, 1)) }}</span>
                                    <span class="hc-person-text"><span class="hc-person-name">{{ $c->name }}</span>
                                        <span class="hc-person-role">@if((int) $c->id === $responsibleId){{ __('agenda.smart.responsible_short') }} · @endif{{ $roleNames }}</span></span>
                                    @if($on)<x-hc.icon name="check" class="hc-person-check"/>@endif
                                </button>
                            @endforeach
                        </div>
                    @endif
                    @error('form.team')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
                </fieldset>
                <x-hc.field :label="__('agenda.result')" for="ag-result" class="is-wide">
                    <textarea class="hc-textarea" id="ag-result" wire:model="form.result" rows="2" maxlength="5000"></textarea>
                </x-hc.field>
                <x-hc.field :label="__('agenda.note')" for="ag-note" class="is-wide">
                    <textarea class="hc-textarea" id="ag-note" wire:model="form.note" rows="2" maxlength="5000"></textarea>
                </x-hc.field>
                <div class="hc-agenda-form-actions">
                    <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="save">{{ __('agenda.save') }}</x-hc.button>
                    <x-hc.button type="button" variant="ghost" wire:click="cancel">{{ __('agenda.cancel') }}</x-hc.button>
                </div>
            </form>
        </x-hc.card>
    @endif

    @if($proofWindow)
        @php($a = $proofWindow['activity'])
        @php($label = __('agenda.proof.labels.'.$proofWindow['proof']))
        <x-hc.drawer id="proof-window" :title="__('agenda.proof.title', ['record' => $label])" close="closeProof">
            <form wire:submit="saveProof" class="hc-agenda-decision" data-proof="{{ $proofWindow['proof'] }}">
                <p style="margin:0"><strong>{{ $a['kind'] }}</strong> · <bdi class="num">{{ $a['project'] }}</bdi>@if($a['beneficiary']) · {{ $a['beneficiary'] }}@endif</p>
                @if($proofWindow['inline'] && $proofWindow['can'])
                    <x-hc.alert type="info">{{ __('agenda.proof.intro_inline', ['record' => $label]) }}</x-hc.alert>
                    @php($p = $proofWindow['proof'])
                    @if($proofWindow['filled'])<p class="hc-hint">{{ __('agenda.proof.auto_filled', ['record' => $label.' '.$proofWindow['filled']]) }}</p>@endif
                    @if($p === 'church_opinion')
                        <x-hc.field :label="__('agenda.proof.fields.opinion')" for="pw-text" :error="$errors->first('proof.text')" required>
                            <textarea class="hc-textarea" id="pw-text" wire:model="proofWin.data.text" rows="3" maxlength="2000" required></textarea>
                        </x-hc.field>
                    @elseif($p === 'key_people')
                        <x-hc.field :label="__('agenda.proof.fields.member')" for="pw-member" :error="$errors->first('proof.member')" required>
                            <select class="hc-select" id="pw-member" wire:model="proofWin.data.member" required>
                                <option value="">—</option>
                                @foreach($proofWindow['key_people'] as $m)<option value="{{ $m->id }}">{{ $m->label }}</option>@endforeach
                            </select>
                        </x-hc.field>
                        <x-hc.field :label="__('agenda.proof.fields.name')" for="pw-name"><input class="hc-input" id="pw-name" wire:model="proofWin.data.name" maxlength="255"></x-hc.field>
                        <x-hc.field :label="__('agenda.proof.fields.key_opinion')" for="pw-text" required>
                            <textarea class="hc-textarea" id="pw-text" wire:model="proofWin.data.text" rows="3" maxlength="2000" required></textarea>
                        </x-hc.field>
                    @else
                        <x-hc.field :label="__('agenda.proof.fields.date')" for="pw-date" :error="$errors->first('proof.date')" required>
                            <input class="hc-input" type="date" id="pw-date" wire:model="proofWin.data.date" required>
                        </x-hc.field>
                        @if(in_array($p, ['checklist_shop_visit', 'checklist_home_visit'], true))
                            <x-hc.field :label="__('agenda.proof.fields.time')" for="pw-time"><input class="hc-input" id="pw-time" wire:model="proofWin.data.time" maxlength="20"></x-hc.field>
                            @foreach(['visitor_1', 'visitor_2'] as $v)
                                <x-hc.field :label="__('agenda.proof.fields.'.$v)" for="pw-{{ $v }}" :required="$v === 'visitor_1'">
                                    <select class="hc-select" id="pw-{{ $v }}" wire:model="proofWin.data.{{ $v }}" @required($v === 'visitor_1')>
                                        <option value="">—</option>
                                        @foreach($proofWindow['team'] as $m)<option value="{{ $m->id }}">{{ $m->label }}</option>@endforeach
                                    </select>
                                </x-hc.field>
                            @endforeach
                            <x-hc.field :label="__('agenda.proof.fields.visit_note')" for="pw-text"><textarea class="hc-textarea" id="pw-text" wire:model="proofWin.data.text" rows="2" maxlength="2000"></textarea></x-hc.field>
                        @elseif($p === 'skills_test')
                            <x-hc.field :label="__('agenda.proof.fields.examiner')" for="pw-examiner" required><input class="hc-input" id="pw-examiner" wire:model="proofWin.data.examiner" maxlength="255" required></x-hc.field>
                            <x-hc.field :label="__('agenda.proof.fields.tester')" for="pw-tester" required>
                                <select class="hc-select" id="pw-tester" wire:model="proofWin.data.tester" required>
                                    <option value="">—</option>
                                    @foreach($proofWindow['team'] as $m)<option value="{{ $m->id }}">{{ $m->label }}</option>@endforeach
                                </select>
                            </x-hc.field>
                            <x-hc.field :label="__('agenda.proof.fields.result')" for="pw-result">
                                <select class="hc-select" id="pw-result" wire:model="proofWin.data.result">
                                    <option value="">—</option>
                                    @foreach(['1', '0', '-1'] as $v)<option value="{{ $v }}">{{ __('people.choices.professional_test_result.'.$v) }}</option>@endforeach
                                </select>
                            </x-hc.field>
                        @elseif($p === 'notified')
                            <x-hc.field :label="__('agenda.proof.fields.sender')" for="pw-sender" required>
                                <select class="hc-select" id="pw-sender" wire:model="proofWin.data.sender" required>
                                    @foreach($proofWindow['senders'] as $m)<option value="{{ $m->id }}">{{ $m->label }}</option>@endforeach
                                </select>
                            </x-hc.field>
                        @elseif($p === 'checklist_management_training')
                            <x-hc.field :label="__('agenda.proof.fields.trainer')" for="pw-trainer" required><input class="hc-input" id="pw-trainer" wire:model="proofWin.data.trainer" maxlength="255" required></x-hc.field>
                            <x-hc.field :label="__('agenda.proof.fields.place')" for="pw-place" required><input class="hc-input" id="pw-place" wire:model="proofWin.data.place" maxlength="255" required></x-hc.field>
                        @endif
                    @endif
                    @error('proof.record')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
                    <div class="hc-agenda-form-actions">
                        <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="saveProof" data-proof-save>{{ __('agenda.proof.save') }}</x-hc.button>
                        <x-hc.button type="button" variant="ghost" wire:click="closeProof">{{ __('agenda.cancel') }}</x-hc.button>
                    </div>
                @else
                    <x-hc.alert type="info">{{ $proofWindow['inline'] ? __('agenda.proof.no_right') : __('agenda.proof.intro_page', ['record' => $label]) }}</x-hc.alert>
                    <div class="hc-agenda-form-actions">
                        @if($proofWindow['link'])<x-hc.button :href="$proofWindow['link']" data-proof-link>{{ __('agenda.proof.open') }}</x-hc.button>@endif
                        <x-hc.button type="button" variant="ghost" wire:click="closeProof">{{ __('agenda.cancel') }}</x-hc.button>
                    </div>
                @endif
            </form>
        </x-hc.drawer>
    @endif

    @if($window)
        @php($a = $window['activity'])
        <x-hc.drawer id="committee-window" :title="__('agenda.committee.title', ['kind' => $a['kind']])" close="closeDecision">
            <form wire:submit="saveDecision" class="hc-agenda-decision" data-committee="{{ $a['id'] }}">
                <p style="margin:0"><bdi class="num"><strong>{{ $a['project'] }}</strong></bdi>@if($a['beneficiary']) · {{ $a['beneficiary'] }}@endif
                    @if($window['state'])<br><span class="muted">{{ __('agenda.committee.state_now', ['state' => $window['state']]) }}</span>@endif</p>
                <fieldset class="hc-agenda-results-pick">
                    <legend>{{ __('agenda.committee.result') }}</legend>
                    @foreach($window['results'] as $r)
                        <label @class(['hc-agenda-choice', 'is-'.$r])><input type="radio" name="decision-result" value="{{ $r }}" wire:model.live="decision.result" data-result="{{ $r }}">
                            <span><strong>{{ __('agenda.committee.results.'.$r) }}</strong><span class="muted">{{ __('agenda.committee.explain.'.$r) }}</span></span></label>
                    @endforeach
                    @error('decision.result')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
                    @if(! $window['can_decide'])<p class="hc-hint">{{ __('agenda.committee.no_right') }}</p>@endif
                </fieldset>
                @if(($decision['result'] ?? '') === 'accepted')
                    <x-hc.field :label="__('agenda.committee.donor')" for="cw-donor" :error="$errors->first('decision.donor_id')" required>
                        <select class="hc-select" id="cw-donor" wire:model="decision.donor_id" required>
                            <option value="">—</option>
                            @foreach($window['donors'] as $d)<option value="{{ $d['id'] }}">{{ $d['name'] }}</option>@endforeach
                        </select>
                    </x-hc.field>
                @endif
                @if(in_array($decision['result'] ?? '', ['delayed', 'rejected'], true))
                    <x-hc.field :label="__('agenda.committee.reason')" for="cw-reason">
                        <select class="hc-select" id="cw-reason" wire:model="decision.reason_id">
                            <option value="">—</option>
                            @foreach($window['reasons'] as $r)<option value="{{ $r['id'] }}">{{ $r['name'] }}</option>@endforeach
                        </select>
                    </x-hc.field>
                @endif
                @if(($decision['result'] ?? '') === 'delayed')
                    <x-hc.field :label="__('agenda.committee.recheck')" for="cw-recheck" :error="$errors->first('decision.recheck')">
                        <input class="hc-input" type="date" id="cw-recheck" wire:model="decision.recheck">
                    </x-hc.field>
                @endif
                @if($window['records'] ?? null)<p class="hc-hint" data-committee-record>{{ __('agenda.proof.auto_filled', ['record' => $window['records']]) }}</p>@endif
                <x-hc.field :label="__('agenda.note')" for="cw-note">
                    <textarea class="hc-textarea" id="cw-note" wire:model="decision.note" rows="3" maxlength="900"></textarea>
                </x-hc.field>
                <div class="hc-agenda-form-actions">
                    <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="saveDecision" data-decision-save>{{ __('agenda.committee.save') }}</x-hc.button>
                    <x-hc.button type="button" variant="ghost" wire:click="closeDecision">{{ __('agenda.cancel') }}</x-hc.button>
                </div>
            </form>
        </x-hc.drawer>
    @endif
</div>
