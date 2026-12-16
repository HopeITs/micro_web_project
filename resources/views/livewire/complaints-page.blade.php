@php
    $tone = ['new' => 'warn', 'answered' => 'info', 'closed' => 'ok', 'confirmed' => 'ok'];
@endphp
<div data-complaints>
    @include('partials.filters-style')
    @if($notice !== '')<x-hc.alert type="success" role="status" data-complaints-notice>{{ $notice }}</x-hc.alert>@endif
    @if($errors->has('confirm'))<x-hc.alert type="danger" data-complaints-error>{{ $errors->first('confirm') }}</x-hc.alert>@endif

    <x-hc.card :flush="true">
        <x-hc.list-bar :bar="$listBar" search-model="q" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>
        <div class="hc-agenda-head">
            <span class="muted">{{ __('complaints.intro') }}</span>
            @if($canAdd)<x-hc.button size="sm" icon="plus" wire:click="openAdd" data-complaint-add>{{ __('complaints.add') }}</x-hc.button>@endif
        </div>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
        @if($rows === [])
            <x-hc.empty :title="__('complaints.none')" icon="clipboard">{{ __('complaints.none_hint') }}</x-hc.empty>
        @else
            <table class="hc-table" data-smart="off">
                <thead><tr>
                    <th scope="col">{{ __('complaints.date') }}</th>
                    <th scope="col">{{ __('complaints.city') }}</th>
                    <th scope="col">{{ __('complaints.project') }}</th>
                    <th scope="col">{{ __('complaints.area') }}</th>
                    <th scope="col">{{ __('complaints.text') }}</th>
                    <th scope="col">{{ __('complaints.state') }}</th>
                    <th scope="col"><span class="sr-only">{{ __('queues.actions') }}</span></th>
                </tr></thead>
                <tbody>
                @foreach($rows as $r)
                    <tr wire:key="c-{{ $r['id'] }}" data-complaint-row="{{ $r['id'] }}" data-status="{{ $r['status'] }}">
                        <td data-label="{{ __('complaints.date') }}"><span class="ltr num">{{ $r['date'] }}</span></td>
                        <td data-label="{{ __('complaints.city') }}">{{ $r['city'] }}</td>
                        <td data-label="{{ __('complaints.project') }}">@if($r['project'])<bdi class="num"><strong>{{ $r['project'] }}</strong></bdi>@else<span class="muted">—</span>@endif</td>
                        <td data-label="{{ __('complaints.area') }}">{{ $r['area'] ?? '—' }}</td>
                        <td data-label="{{ __('complaints.text') }}">{{ \Illuminate\Support\Str::limit($r['body'], 120) }}</td>
                        <td data-label="{{ __('complaints.state') }}"><x-hc.badge :tone="$tone[$r['status']] ?? 'info'">{{ __('complaints.status.'.$r['status']) }}</x-hc.badge>
                            @if($r['latest'])<div class="muted">{{ __('complaints.outcomes.'.$r['latest']) }}</div>@endif</td>
                        <td class="hc-queue-actions"><x-hc.button size="sm" variant="secondary" wire:click="view({{ $r['id'] }})" data-complaint-open>{{ __('complaints.open') }}</x-hc.button></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        </div>
    </x-hc.card>

    @if($adding)
        <x-hc.drawer id="complaint-add" :title="__('complaints.add')" close="closeWindows">
            <form wire:submit="saveAdd" class="hc-agenda-decision" data-complaint-form>
                <x-hc.project-picker id="cp-project" :label="__('complaints.project')" :hint="__('complaints.project_hint')" :results="$projectResults" :picked="$pickedProjectLabel" :typed="trim($projectQ) !== ''"/>
                <x-hc.field :label="__('complaints.city')" for="cp-city" :error="$errors->first('add.city')">
                    <select id="cp-city" class="hc-select" wire:model="add.city" @disabled($pickedProjectId !== null)>
                        <option value="">—</option>@foreach($entryMenu as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                    </select>
                </x-hc.field>
                <x-hc.field :label="__('complaints.area')" for="cp-area" :error="$errors->first('add.area')"><input id="cp-area" class="hc-input" wire:model="add.area" maxlength="255" data-cp-area></x-hc.field>
                <x-hc.field :label="__('complaints.date')" for="cp-date" :error="$errors->first('add.date')" required><input id="cp-date" type="date" class="hc-input" wire:model="add.date" max="{{ now()->toDateString() }}"></x-hc.field>
                <x-hc.field :label="__('complaints.text')" for="cp-body" :error="$errors->first('add.body')" required><textarea id="cp-body" class="hc-input" rows="4" wire:model="add.body" data-cp-body></textarea></x-hc.field>
                <p class="muted">{{ __('complaints.who_is_told') }}</p>
                <div class="hc-form-actions">
                    <x-hc.button type="submit" wire:loading.attr="disabled" data-complaint-save>{{ __('queues.save') }}</x-hc.button>
                    <x-hc.button type="button" variant="ghost" wire:click="closeWindows">{{ __('agenda.cancel') }}</x-hc.button>
                </div>
            </form>
        </x-hc.drawer>
    @endif

    @if($open !== null)
        <x-hc.drawer id="complaint-view" :title="__('complaints.complaint').' · '.$open['date']" close="closeWindows">
            <div class="hc-agenda-decision" data-complaint-view="{{ $open['id'] }}">
                <p><x-hc.badge :tone="$tone[$open['status']] ?? 'info'">{{ __('complaints.status.'.$open['status']) }}</x-hc.badge>
                    {{ $open['city'] }}@if($open['project']) · <bdi class="num"><strong>{{ $open['project'] }}</strong></bdi>@endif @if($open['area']) · {{ $open['area'] }}@endif</p>
                <p style="white-space:pre-line">{{ $open['body'] }}</p>
                <p class="muted">{{ __('complaints.entered_by', ['name' => $open['by']]) }}</p>
                @foreach($open['replies'] as $rp)
                    <div class="hc-card" data-complaint-reply style="padding:8px 12px;margin-block:6px">
                        <strong>{{ __('complaints.outcomes.'.$rp['outcome']) }}</strong> <span class="muted">{{ $rp['by'] }} · <span class="ltr num">{{ $rp['at'] }}</span></span>
                        @if($rp['body'])<div style="white-space:pre-line">{{ $rp['body'] }}</div>@endif
                    </div>
                @endforeach
                @if($open['closed_on'])<p class="muted">{{ __('complaints.closed_on', ['date' => $open['closed_on']]) }}</p>@endif

                @if($canReply)
                    <form wire:submit="saveReply" data-complaint-reply-form>
                        <x-hc.field :label="__('complaints.answer')" for="cr-outcome" :error="$errors->first('reply.outcome')" required>
                            <select id="cr-outcome" class="hc-select" wire:model="reply.outcome">@foreach(\App\Services\Complaints\Complaints::OUTCOMES as $o)<option value="{{ $o }}">{{ __('complaints.outcomes.'.$o) }}</option>@endforeach</select>
                        </x-hc.field>
                        <x-hc.field :label="__('complaints.answer_text')" for="cr-body" :error="$errors->first('reply.body')"><textarea id="cr-body" class="hc-input" rows="3" wire:model="reply.body"></textarea></x-hc.field>
                        <x-hc.button type="submit" wire:loading.attr="disabled" data-complaint-reply-save>{{ __('complaints.send_answer') }}</x-hc.button>
                    </form>
                @endif
                @if($canConfirm)
                    <p class="muted">{{ __('complaints.confirm_hint') }}</p>
                    <x-hc.button wire:click="confirm" wire:loading.attr="disabled" data-complaint-confirm>{{ __('complaints.confirm') }}</x-hc.button>
                @elseif($open['status'] === 'answered' && $open['latest'] === 'will_solve')
                    <p class="muted">{{ __('complaints.waiting_solution') }}</p>
                @endif
            </div>
        </x-hc.drawer>
    @endif
</div>
