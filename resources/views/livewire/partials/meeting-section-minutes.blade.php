<div class="hc-field" x-data="meetingNotes">
    <label class="hc-label" for="{{ $fieldId }}">{{ $notesLabel }}</label>
    @unless($dis)
        <div class="hc-meeting-notes-toolbar" role="group" aria-label="{{ __('field.meeting.note_formatting.toolbar') }}">
            @foreach(['bold' => 'B', 'italic' => 'I', 'underline' => 'U', 'bullets' => '• ≡', 'numbers' => '1. ≡'] as $format => $glyph)
                <x-hc.button type="button" variant="secondary" size="sm"
                    :title="__('field.meeting.note_formatting.'.$format)" :aria-label="__('field.meeting.note_formatting.'.$format)"
                    :data-format="$format" x-on:mousedown.prevent x-on:click="format($el.dataset.format)">
                    <span dir="ltr" aria-hidden="true">
                        @switch($format)
                            @case('bold')<strong>{{ $glyph }}</strong>@break
                            @case('italic')<em>{{ $glyph }}</em>@break
                            @case('underline')<u>{{ $glyph }}</u>@break
                            @default{{ $glyph }}
                        @endswitch
                    </span>
                </x-hc.button>
            @endforeach
        </div>
    @endunless
    <textarea id="{{ $fieldId }}" class="hc-input" rows="3" x-ref="notes" data-notes-field="{{ $notesField }}"
        wire:model="{{ $notesField }}" @disabled($dis)></textarea>
    @if($showPreview ?? false)
        <div x-show="$wire.$get($refs.notes.dataset.notesField)" x-cloak>
            <p class="hc-hint">{{ __('field.meeting.note_formatting.preview') }}</p>
            <div class="hc-meeting-notes-preview" x-html="preview"></div>
        </div>
    @endif
</div>
