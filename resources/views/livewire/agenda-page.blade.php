@php
    $locale = app()->getLocale();
    // Syrian month names (كانون الأول, not ديسمبر).
    $dateLocale = $locale === 'ar' ? 'ar_SY' : 'en';
    $dayName = fn (string $d) => \Illuminate\Support\Carbon::parse($d)->locale($dateLocale)->translatedFormat('l j F');
    $weekdays = collect(range(0, 6))->map(fn ($i) => \Illuminate\Support\Carbon::parse('2026-12-12')->addDays($i)->locale($dateLocale)->translatedFormat($locale === 'ar' ? 'l' : 'D'));
    // In the list of the whole month: the day's name and number; in the list of one project, which covers every month, the date.
    $shortDay = fn (string $d) => $always ? $d : \Illuminate\Support\Carbon::parse($d)->locale($dateLocale)->translatedFormat($locale === 'ar' ? 'l j' : 'D j');
    $comma = $locale === 'ar' ? '، ' : ', ';
    // One sentence says whose activities and which month; the column names carry the same conditions as the panel.
    $heading = $always ? __('agenda.heading_all.'.$tab) : __('agenda.heading.'.$tab, ['month' => $monthName]);
    $filter = fn (string $key) => collect($this->plainFilterSections())->where('key', $key)->map(fn ($f) => ['kind' => 'multi', 'field' => $key, 'options' => array_column($f['options'], 'label', 'value'),
        'selected' => $selected = array_column(array_filter($f['options'], fn ($o) => $o['selected']), 'value'), 'value' => implode(',', $selected)])->first();
    $columns = ['when' => ['label' => $look === 'list' ? __('agenda.date') : __('agenda.time'), 'kind' => 'date'], 'kind' => ['label' => __('agenda.kind'), 'kind' => 'text', 'filter' => $filter('kind')],
        'project' => ['label' => __('agenda.project'), 'kind' => 'text'], 'assignee' => ['label' => __('agenda.team'), 'kind' => 'text', 'filter' => $filter('assignee')],
        'where' => ['label' => __('agenda.where'), 'kind' => 'text'], 'status' => ['label' => __('agenda.status_label'), 'kind' => 'text', 'filter' => $filter('status')]];
@endphp
<div data-agenda data-file-order="{{ $fileOrder }}">
    @include('partials.filters-style')
    @if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif
    @if($errors->isNotEmpty() && $proofWin === null && $decision === null && $editing === null)<x-hc.alert type="danger">{{ $errors->has('picked') ? '' : __('agenda.failed') }} {{ $errors->first() }}</x-hc.alert>@endif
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

    <x-list.plain :bar="$listBar" :all="$heading" :noun="$heading" :tab-in-title="false" :count="trans_choice('agenda.count_words', $total, ['count' => number_format($total)])" search-model="q"
        :rows="$look === 'list' ? $dayRows : null" :total="$total" :columns="$columns" :sort="$sort" :dir="$dir" :table="'ag-table'.($pickActions !== [] ? ' has-ticks' : '')" :tabs-label="__('agenda.whose')" class="ag" empty-icon="calendar" :empty-title="__('agenda.none_month')"
        :row-actions="$pickActions" :pick-total="$look === 'cal' ? count($dayRows) : null">
        @if($pickActions !== [])<x-slot:lead><x-list.tick/></x-slot:lead> @endif
        <x-slot:actions>
            @if($canAdd && $editing === null)<x-hc.button size="sm" icon="plus" wire:click="add" data-agenda-add><span>{{ __('agenda.add') }}</span></x-hc.button>@endif
        </x-slot:actions>
        <x-slot:above>@include('agenda.calendar')</x-slot:above>
        <x-slot:last><th scope="col" class="ag-c-next"><span class="sr-only">{{ __('agenda.mark_done') }}</span></th></x-slot:last>

        @include('agenda.rows')

        <x-slot:foot><p class="hc-l-note">{{ __('agenda.intro') }}</p></x-slot:foot>
        <x-slot:windows>
    @if($editing !== null)
        <div class="ag-form" id="agenda-form" wire:key="form-{{ $editing }}" x-data x-init="$nextTick(() => $el.scrollIntoView({ block: 'start' }))">
        <x-hc.card :title="$editing === 0 ? __('agenda.new') : __('agenda.change')">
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
        </div>
    @endif

    @if($proofWindow)@include('partials.proof-window', ['texts' => 'agenda.proof'])@endif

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
        </x-slot:windows>
    </x-list.plain>
</div>
