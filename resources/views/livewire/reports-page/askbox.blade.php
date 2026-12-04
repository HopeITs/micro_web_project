{{-- "Table or chart": one sentence (ReportQuestion) or a ready one; the answer is inserted at the place of the box. --}}
<div class="rpb-ask" wire:key="ask-{{ $p }}-{{ $at }}">
    <form class="rpb-ask-form" wire:submit="ask">
        <label class="sr-only" for="rp-ask-input">{{ __('reports_page.ask_label') }}</label>
        <input id="rp-ask-input" type="text" class="hc-input" maxlength="300" wire:model="question" placeholder="{{ __('reports_page.ask_placeholder') }}" autocomplete="off">
        <x-hc.button type="submit">{{ __('reports_page.ask_add') }}</x-hc.button>
        <x-hc.button variant="ghost" wire:click="closeAsk">{{ __('reports_page.ask_close') }}</x-hc.button>
    </form>
    <div class="rpb-chips">
        <span class="hc-hint">{{ __('reports_page.ask_or') }}</span>
        @foreach(\App\Livewire\ReportsPage::SUGGESTIONS as $suggestion)
            <button type="button" class="hc-chip" wire:click="askSuggestion('{{ $suggestion }}')">{{ __('reports_page.suggestions.'.$suggestion) }}</button>
        @endforeach
    </div>
    @if($error)
        <p class="rpb-err" role="alert">{{ $error }}</p>
    @endif
</div>
