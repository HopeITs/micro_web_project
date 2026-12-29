{{-- X17.3.6 what an action on several rows did (App\Livewire\Concerns\ActsOnRows): how many, the rows left with the reason, and the undo while it lasts. --}}
@props(['acted'])
@php($comma = app()->isLocale('en') ? ', ' : '، ')
<div class="hc-alert hc-alert-{{ $acted['left'] === [] ? 'success' : 'warning' }} hc-l-acted" role="status" wire:key="acted-{{ $acted['token'] ?? 'done' }}" x-data x-init="$el.scrollIntoView({ block: 'center' })" data-acted>
    <x-hc.icon :name="$acted['left'] === [] ? 'check' : 'warning'"/>
    <div>
        <strong data-acted-done>{{ __($acted['undone'] ? 'row_actions.undone' : 'row_actions.done', ['action' => $acted['label'], 'n' => $acted['done']]) }}</strong>
        @if($acted['left'] !== [])
            <p data-acted-left>{{ __('row_actions.left_n', ['n' => array_sum(array_map('count', $acted['left']))]) }}</p>
            <ul>@foreach($acted['left'] as $why => $names)<li><bdi>{{ implode($comma, $names) }}</bdi>: {{ $why }}</li>@endforeach</ul>
        @endif
        <div class="hc-l-acted-acts">
            @if($acted['token'])
                <span x-data="{ on: true }" x-init="setTimeout(() => on = false, {{ max(0, $acted['ends'] - now()->getTimestamp()) * 1000 }})" x-show="on">
                    <button type="button" class="hc-l-btn" wire:click="undoActed" wire:loading.attr="disabled" wire:target="undoActed" data-undo>{{ __('row_actions.undo') }}</button>
                    <small>{{ __('row_actions.undo_for', ['n' => $acted['minutes']]) }}</small></span>
            @endif
            <button type="button" class="hc-l-btn" wire:click="dismissActed" data-acted-close>{{ __('row_actions.close') }}</button>
        </div>
    </div>
</div>
