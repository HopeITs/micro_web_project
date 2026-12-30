{{--
    X17.3.3: the complaints in the new list look (<x-list.plain>). The text of a complaint opens its window (text, answers, answer form); one button at
    the end of a row for whoever has the next step on it: answer it, or confirm the answer.
--}}
@php
    $look = ['new' => ['icon' => 'flag', 'tone' => null], 'answered' => ['icon' => 'clock', 'tone' => null], 'confirmed' => ['icon' => 'check', 'tone' => 'ok'], 'closed' => ['icon' => 'check', 'tone' => 'ok']];
    $state = fn (string $s) => ['text' => __('complaints.status.'.$s)] + ($look[$s] ?? ['tone' => null]);
    $columns = ['body' => ['label' => __('complaints.text'), 'kind' => 'text'], 'project' => ['label' => __('complaints.project'), 'kind' => 'text'], 'city' => ['label' => __('complaints.city'), 'kind' => 'text'],
        'area' => ['label' => __('complaints.area'), 'kind' => 'text'], 'date' => ['label' => __('complaints.date'), 'kind' => 'date'], 'status' => ['label' => __('complaints.state'), 'kind' => 'text']];
    $total = count($rows);
    $acts = array_filter($steps) !== [];
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :bar="$listBar" :all="__('complaints.all_title')" :noun="__('complaints.noun')" :count="trans_choice('complaints.count', $total, ['count' => number_format($total)])"
    :total="$total" :columns="$columns" :sort="$sortKey" :dir="$sortDir" search-model="q" :hint="__('complaints.search')" table="mon-table" class="mon-complaints" data-complaints
    :empty-title="__('complaints.none')" :empty-text="__('complaints.none_hint')" empty-icon="clipboard">
    <x-slot:actions>
        @if($canAdd)<x-hc.button size="sm" icon="plus" wire:click="openAdd" data-complaint-add><span>{{ __('complaints.add') }}</span></x-hc.button>@endif
    </x-slot:actions>
    <x-slot:notes>
        @if($notice !== '')<x-hc.alert type="success" role="status" data-complaints-notice>{{ $notice }}</x-hc.alert>@endif
        @if($errors->has('confirm'))<x-hc.alert type="danger" data-complaints-error>{{ $errors->first('confirm') }}</x-hc.alert>@endif
    </x-slot:notes>
    @if($acts)
        <x-slot:last><th scope="col" class="mon-end"><span class="sr-only">{{ __('queues.actions') }}</span></th></x-slot:last>
    @endif

    <tbody>
    @foreach($rows as $i => $r)
        <tr wire:key="c-{{ $r['id'] }}" data-complaint-row="{{ $r['id'] }}" data-status="{{ $r['status'] }}" data-row="{{ $r['id'] }}" :class="{ 'is-picked': isOn('{{ $r['id'] }}') }">
            @if($picks)<x-list.tick :id="$r['id']" :name="\Illuminate\Support\Str::limit($r['body'], 60)"/>@endif
            <td class="is-title mon-body-cell">
                <button type="button" class="row-link mon-open" wire:click="view({{ $r['id'] }})" title="{{ __('complaints.open') }}" data-complaint-open><span>{{ \Illuminate\Support\Str::limit($r['body'], 120) }}</span></button>
                <x-list.phone-card :words="[$r['project'] ?? '', $r['city'], $r['date']]"/>
            </td>
            <td class="mon-nowrap" data-label="{{ __('complaints.project') }}">@if($r['project'])<bdi class="num">{{ $r['project'] }}</bdi>@else<span class="hc-l-none">—</span>@endif</td>
            <td class="mon-nowrap" data-label="{{ __('complaints.city') }}">{{ $r['city'] }}</td>
            <td data-label="{{ __('complaints.area') }}">{{ $r['area'] ?? '—' }}</td>
            <td class="mon-nowrap" data-label="{{ __('complaints.date') }}"><span class="ltr num">{{ $r['date'] }}</span></td>
            <td class="is-state"><span class="mon-line"><x-list.row-state :cell="$state($r['status'])"/></span>@if($r['latest'])<small class="mon-sub">{{ __('complaints.outcomes.'.$r['latest']) }}</small>@endif</td>
            @if($acts)
                <td class="mon-end">@if($steps[$i] !== null)<button type="button" class="hc-l-btn" wire:click="view({{ $r['id'] }})" data-row-action="{{ $steps[$i] }}">{{ __($steps[$i] === 'reply' ? 'complaints.answer_it' : 'complaints.confirm_it') }}</button>@endif</td>
            @endif
        </tr>
    @endforeach
    </tbody>

    <x-slot:foot><p class="hc-l-note">{{ __('complaints.intro') }}</p></x-slot:foot>
    <x-slot:windows>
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
                <p><x-list.row-state :cell="$state($open['status'])"/>
                    · {{ $open['city'] }}@if($open['project']) · <bdi class="num"><strong>{{ $open['project'] }}</strong></bdi>@endif @if($open['area']) · {{ $open['area'] }}@endif</p>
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
    </x-slot:windows>
</x-list.plain>
