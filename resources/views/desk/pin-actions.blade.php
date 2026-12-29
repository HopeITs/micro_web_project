{{-- Opens a pin, or takes it off this page (the project or the saved view itself stays as it is). --}}
<span class="hc-td-pin">
    <a class="hc-td-link" href="{{ $href }}" aria-label="{{ __('desk.open') }}: {{ $title }}">{{ __('desk.open') }}</a>
    <button type="button" wire:click="{{ $remove }}" wire:loading.attr="disabled" aria-label="{{ __('desk.unpin') }}: {{ $title }}" title="{{ __('desk.unpin') }}" data-unpin><x-hc.icon name="x" :size="16"/></button>
</span>
