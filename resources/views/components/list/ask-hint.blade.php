{{-- What the smart search reads in the words being typed, before it is applied: one press turns them into conditions. words + dataset (read here), or text. --}}
@props(['dataset' => null, 'words' => '', 'text' => null])
@php($text ??= $dataset === null || auth()->user() === null ? '' : app(\App\Services\Ask\AskService::class)->hint(auth()->user(), $dataset, (string) $words))
@if($text !== '')
    <p class="hc-l-note hc-l-hint" role="status" data-ask-hint><x-hc.icon name="spark" :size="16"/><span>{{ __('lists.read_as') }} <b>{{ $text }}</b></span> <button type="button" class="hc-l-btn" wire:click="askSearch">{{ __('lists.apply_words') }}</button></p>
@endif
