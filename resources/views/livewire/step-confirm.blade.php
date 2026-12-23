{{-- "Is the step done?" for the steps of the project whose record is complete; nothing at all when there is none to ask about. --}}
<div data-step-confirm @if($notice === '' && $steps === []) hidden @endif>
    @if($notice !== '')<x-hc.alert type="success" style="margin-block-end:12px">{{ $notice }}</x-hc.alert>@endif
    @if($steps !== [])
    <x-hc.card :title="__('follow.ask.list')" style="margin-block-end:16px">
        <ul class="hc-follow-steps">
            @foreach($steps as $step)
                <li wire:key="ask-{{ $step['id'] }}" data-ask-step="{{ $step['id'] }}">
                    <span class="hc-follow-mark" aria-hidden="true">{{ app()->isLocale('ar') ? '؟' : '?' }}</span>
                    <div class="hc-follow-body">
                        <strong>{{ $step['name'] }}</strong>
                        <span class="muted hc-follow-meta">{{ __('follow.ask.question', ['record' => __('agenda.proof.labels.'.$step['proof'])]) }}</span>
                    </div>
                    <div class="hc-follow-actions">
                        <x-hc.button size="sm" type="button" wire:click="yes({{ $step['id'] }})" wire:loading.attr="disabled" aria-label="{{ __('follow.ask.yes_for', ['step' => $step['name']]) }}">{{ __('follow.ask.yes') }}</x-hc.button>
                        <x-hc.button size="sm" type="button" variant="ghost" wire:click="no({{ $step['id'] }})" wire:loading.attr="disabled" aria-label="{{ __('follow.ask.no_for', ['step' => $step['name']]) }}">{{ __('follow.ask.no') }}</x-hc.button>
                    </div>
                </li>
            @endforeach
        </ul>
    </x-hc.card>
    @endif
</div>
