<div class="hc-field" x-data="meetingNotes">
    @if($showLabel ?? true)<label class="hc-label" for="{{ $fieldId }}">{{ $notesLabel }}</label>@endif
    @unless($dis)
        <div class="hc-meeting-notes-toolbar" role="group" aria-label="{{ __('field.meeting.note_formatting.toolbar') }}">
            @foreach(['bullets' => '• ≡', 'numbers' => '1. ≡'] as $format => $glyph)
                <x-hc.button type="button" variant="secondary" size="sm"
                    :title="__('field.meeting.note_formatting.'.$format)" :aria-label="__('field.meeting.note_formatting.'.$format)"
                    :data-format="$format" x-on:mousedown.prevent x-on:click="format($el.dataset.format)">
                    <span dir="ltr" aria-hidden="true">{{ $glyph }}</span>
                </x-hc.button>
            @endforeach
        </div>
    @endunless
    <textarea id="{{ $fieldId }}" class="hc-input" rows="{{ $rows ?? 3 }}" x-ref="notes" data-notes-field="{{ $notesField }}"
        aria-label="{{ $notesLabel }}" placeholder="{{ $placeholder ?? '' }}" x-on:keydown.enter="continueList($event)"
        wire:model="{{ $notesField }}" x-on:blur="if ($wire.validateAsFinal !== null && @js($recheck ?? false)) $wire.$commit()" @disabled($dis)></textarea>
    @if($showPreview ?? false)
        <div x-show="$wire.$get($refs.notes.dataset.notesField)" x-cloak>
            <p class="hc-hint">{{ __('field.meeting.note_formatting.preview') }}</p>
            <div class="hc-meeting-notes-preview" x-html="preview"></div>
        </div>
    @endif
</div>
