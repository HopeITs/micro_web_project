{{--
    The window that asks for the record of a step before it is done: filled here (fields of the checklist) or on its own page. Shared by the
    agenda and the project follow-up page. $proofWindow: ActivityProof::window() + activity + filled; $texts: the translation group of the
    sentences that name the page; the component has proofWin.data, saveProof and closeProof.
--}}
@php($a = $proofWindow['activity'])
@php($label = __('agenda.proof.labels.'.$proofWindow['proof']))
<x-hc.drawer id="proof-window" :title="__('agenda.proof.title', ['record' => $label])" close="closeProof">
    <form wire:submit="saveProof" class="hc-agenda-decision" data-proof="{{ $proofWindow['proof'] }}">
        <p style="margin:0"><strong>{{ $a['kind'] }}</strong> · <bdi class="num">{{ $a['project'] }}</bdi>@if($a['beneficiary']) · {{ $a['beneficiary'] }}@endif</p>
        @if($proofWindow['inline'] && $proofWindow['can'])
            <x-hc.alert type="info">{{ __($texts.'.intro_inline', ['record' => $label]) }}</x-hc.alert>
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
</x-hc.drawer>
