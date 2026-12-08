<div>
    <x-hc.button variant="secondary" :icon="$pinned ? 'check' : 'plus'" wire:click="toggle" aria-pressed="{{ $pinned ? 'true' : 'false' }}" data-desk-pin>{{ __($pinned ? 'desk.pinned' : 'desk.pin') }}</x-hc.button>
    @if($full)<p class="muted" role="status">{{ __('desk.pin_full', ['count' => \App\Services\Desk\DeskArrangement::MAX_PINS]) }}</p>@endif
</div>
