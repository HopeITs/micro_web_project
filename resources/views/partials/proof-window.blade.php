{{--
    The window that asks for the record of a step before it is done: filled here (fields of the checklist) or on its own page. Shared by the
    agenda and the project follow-up page. $proofWindow: ActivityProof::window() + activity; $texts: the translation group of the
    sentences that name the page; the component has proofWin.data, saveProof and closeProof. With $proofWindow['ask'] (the project follow-up
    page only) the record is complete and the window asks whether the step is done: confirmStep and leaveStep.
--}}
@php($a = $proofWindow['activity'])
@php($label = __('agenda.proof.labels.'.$proofWindow['proof']))
@php($asking = $proofWindow['ask'] ?? false)
<x-hc.drawer id="proof-window" :title="$asking ? __('follow.ask.title') : __('agenda.proof.title', ['record' => $label])" close="closeProof">
    @if($asking)
    <div class="hc-agenda-decision" wire:key="proof-ask" data-proof-ask="{{ $proofWindow['proof'] }}">
        <p style="margin:0"><strong>{{ $a['kind'] }}</strong> · <bdi class="num">{{ $a['project'] }}</bdi>@if($a['beneficiary']) · {{ $a['beneficiary'] }}@endif</p>
        <x-hc.alert type="info">{{ __('follow.ask.question', ['record' => $label]) }}</x-hc.alert>
        <div class="hc-agenda-form-actions">
            {{-- The form that held the focus is gone: the first answer takes it, inside the drawer's focus trap. --}}
            <x-hc.button type="button" wire:click="confirmStep" wire:loading.attr="disabled" x-init="$nextTick(() => $el.focus())" data-ask-yes>{{ __('follow.ask.yes') }}</x-hc.button>
            <x-hc.button type="button" variant="ghost" wire:click="leaveStep" data-ask-no>{{ __('follow.ask.no') }}</x-hc.button>
        </div>
    </div>
    @else
    <form wire:submit="saveProof" wire:key="proof-form" class="hc-agenda-decision" data-proof="{{ $proofWindow['proof'] }}">
        <p style="margin:0"><strong>{{ $a['kind'] }}</strong> · <bdi class="num">{{ $a['project'] }}</bdi>@if($a['beneficiary']) · {{ $a['beneficiary'] }}@endif</p>
        @if($proofWindow['missing'] !== [])<x-hc.alert type="warning" data-proof-missing>{{ __('follow.proof.partial', ['missing' => \App\Services\FollowUp\FollowPath::sentence($proofWindow['missing'])]) }}</x-hc.alert>@endif
        @if($proofWindow['inline'] && $proofWindow['can'])
            <x-hc.alert type="info">{{ __($texts.'.intro_inline', ['record' => $label]) }}</x-hc.alert>
            @php($p = $proofWindow['proof'])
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
                <x-hc.field :label="__('agenda.proof.fields.name')" for="pw-name" required><input class="hc-input" id="pw-name" wire:model="proofWin.data.name" maxlength="255" required></x-hc.field>
                <x-hc.field :label="__('agenda.proof.fields.key_opinion')" for="pw-text" required>
                    <textarea class="hc-textarea" id="pw-text" wire:model="proofWin.data.text" rows="3" maxlength="2000" required></textarea>
                </x-hc.field>
            @else
                <x-hc.field :label="__('agenda.proof.fields.date')" for="pw-date" :error="$errors->first('proof.date')" required>
                    <input class="hc-input" type="date" id="pw-date" wire:model="proofWin.data.date" max="{{ now()->toDateString() }}" required>
                </x-hc.field>
                @if(in_array($p, ['checklist_shop_visit', 'checklist_home_visit'], true))
                    <x-hc.field :label="__('agenda.proof.fields.time')" for="pw-time"><input class="hc-input" id="pw-time" wire:model="proofWin.data.time" maxlength="20"></x-hc.field>
                    @foreach(['visitor_1', 'visitor_2'] as $v)
                        <x-hc.field :label="__('agenda.proof.fields.'.$v)" for="pw-{{ $v }}" :error="$errors->first('proof.'.$v)" :required="$v === 'visitor_1'">
                            <select class="hc-select" id="pw-{{ $v }}" wire:model="proofWin.data.{{ $v }}" @required($v === 'visitor_1')>
                                <option value="">—</option>
                                @foreach($proofWindow['team'] as $m)<option value="{{ $m->id }}">{{ $m->label }}</option>@endforeach
                            </select>
                        </x-hc.field>
                    @endforeach
                    <x-hc.field :label="__('agenda.proof.fields.visit_note')" for="pw-text"><textarea class="hc-textarea" id="pw-text" wire:model="proofWin.data.text" rows="2" maxlength="2000"></textarea></x-hc.field>
                @elseif($p === 'skills_test')
                    <x-hc.field :label="__('agenda.proof.fields.examiner')" for="pw-examiner" :error="$errors->first('proof.examiner')" required><input class="hc-input" id="pw-examiner" wire:model="proofWin.data.examiner" maxlength="255" required></x-hc.field>
                    <x-hc.field :label="__('agenda.proof.fields.tester')" for="pw-tester" :error="$errors->first('proof.tester')" required>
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
                    <x-hc.field :label="__('agenda.proof.fields.sender')" for="pw-sender" :error="$errors->first('proof.sender')" required>
                        <select class="hc-select" id="pw-sender" wire:model="proofWin.data.sender" required>
                            @foreach($proofWindow['senders'] as $m)<option value="{{ $m->id }}">{{ $m->label }}</option>@endforeach
                        </select>
                    </x-hc.field>
                @elseif($p === 'checklist_management_training')
                    <x-hc.field :label="__('agenda.proof.fields.trainer')" for="pw-trainer" :error="$errors->first('proof.trainer')" required><input class="hc-input" id="pw-trainer" wire:model="proofWin.data.trainer" maxlength="255" required></x-hc.field>
                    <x-hc.field :label="__('agenda.proof.fields.place')" for="pw-place" :error="$errors->first('proof.place')" required><input class="hc-input" id="pw-place" wire:model="proofWin.data.place" maxlength="255" required></x-hc.field>
                @endif
            @endif
            @error('proof.record')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
            <div class="hc-agenda-form-actions">
                <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="saveProof" data-proof-save>{{ __($texts.'.save') }}</x-hc.button>
                <x-hc.button type="button" variant="ghost" wire:click="closeProof">{{ __('agenda.cancel') }}</x-hc.button>
            </div>
        @else
            <x-hc.alert type="info">{{ $proofWindow['inline'] ? __($texts.'.no_right') : __($texts.'.intro_page', ['record' => $label]) }}</x-hc.alert>
            <div class="hc-agenda-form-actions">
                @if($proofWindow['link'])<x-hc.button :href="$proofWindow['link']" data-proof-link>{{ __('agenda.proof.open') }}</x-hc.button>@endif
                <x-hc.button type="button" variant="ghost" wire:click="closeProof">{{ __('agenda.cancel') }}</x-hc.button>
            </div>
        @endif
    </form>
    @endif
</x-hc.drawer>
