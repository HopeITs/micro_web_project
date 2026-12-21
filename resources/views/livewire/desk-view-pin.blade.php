<div>
    @if($own)
        <x-hc.button variant="secondary" :icon="$pinned ? 'check' : 'plus'" wire:click="toggle" aria-pressed="{{ $pinned ? 'true' : 'false' }}" data-desk-view-pin>{{ __($pinned ? 'desk.pinned' : 'desk.pin') }}</x-hc.button>
        @if($full)<p class="muted" role="status">{{ __('desk.view_full', ['count' => \App\Services\Desk\DeskSummary::SAVED_LIMIT]) }}</p>@endif
    @endif
</div>
