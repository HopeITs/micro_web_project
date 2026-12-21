<div>
    @php($locale = app()->getLocale())
    <x-hc.card>
        <form wire:submit="check" class="hc-toolbar" style="padding:0;align-items:end">
            <x-hc.field :label="__('people.fields.national_number')" for="national-number" :error="$errors->first('number')" class="grow">
                <input class="hc-input ltr" id="national-number" wire:model="number" inputmode="numeric" dir="ltr" maxlength="20" autocomplete="off" autofocus placeholder="00000000000">
            </x-hc.field>
            <div class="hc-field" style="flex-direction:row;gap:8px">
                <x-hc.button type="submit" icon="search" wire:loading.attr="disabled">{{ __('national.check') }}</x-hc.button>
                @if($result !== null || $number !== '')<x-hc.button variant="ghost" icon="x" wire:click="clear">{{ __('hc.clear') }}</x-hc.button>@endif
            </div>
        </form>
        <p class="hc-hint" style="margin-block-start:8px" wire:loading.remove>{{ __('national.hint') }}</p>
        <p class="muted" style="margin-block-start:8px" wire:loading>{{ __('national.checking') }}</p>
    </x-hc.card>

    @if($result !== null)
    @php($found = count($result['micro']) + count($result['relief']['matches']))
    <div style="margin-block:16px">
        @if($found === 0)
            <x-hc.alert type="success" :title="__('national.none_title')">{{ __('national.none') }}</x-hc.alert>
        @else
            <x-hc.alert type="warning" :title="__('national.found_title', ['count' => $found])">{{ __('national.found') }}</x-hc.alert>
        @endif
    </div>

    <div class="hc-grid" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 460px), 1fr)); align-items:start">
        <x-hc.card :title="__('national.micro')" :flush="true">
            @forelse($result['micro'] as $match)
                <x-hc.person-match :match="$match" />
            @empty
                <p class="muted" style="padding:16px 20px">{{ __('national.no_match') }}</p>
            @endforelse
        </x-hc.card>

        <x-hc.card :title="__('national.relief')" :flush="true">
            @forelse($result['relief']['matches'] as $match)
                <x-hc.person-match :match="$match" />
            @empty
                <div style="padding:16px 20px">
                    @switch($result['relief']['status'])
                        @case('unavailable')<x-hc.badge tone="danger">{{ __('national.unavailable') }}</x-hc.badge>@break
                        @case('off')<x-hc.badge>{{ __('national.off') }}</x-hc.badge>@break
                        @default<span class="muted">{{ __('national.no_match') }}</span>
                    @endswitch
                </div>
            @endforelse
        </x-hc.card>
    </div>
    @endif
</div>
