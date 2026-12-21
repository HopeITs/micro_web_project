{{-- A box with suggestions from the values already stored ($path: the row's key in the meeting state, e.g. attendees.0.speciality).
     Specializations by default; with $source (an option id) the texts already written for that option. --}}
<div class="hc-suggest" style="{{ $boxStyle ?? 'width:'.($width ?? '11rem') }}" x-data="meetingSuggest(@js($path), @js($source ?? null))" x-id="['meeting-suggest']"
    x-on:click.outside="close()" x-on:focusout="if (!$el.contains($event.relatedTarget)) close()">
    <input class="hc-input" x-ref="input" placeholder="{{ $placeholder }}" aria-label="{{ $placeholder }}" autocomplete="off" maxlength="{{ $max ?? 200 }}"
        role="combobox" aria-autocomplete="list" x-bind:aria-expanded="open ? 'true' : 'false'" x-bind:aria-controls="$id('meeting-suggest')"
        x-bind:aria-activedescendant="open && active >= 0 ? $id('meeting-suggest') + '-' + active : null"
        x-on:focus="refresh()" x-on:input="refresh()"
        x-on:keydown.down.prevent="step(1)" x-on:keydown.up.prevent="step(-1)"
        x-on:keydown.enter="if (open && active >= 0) { $event.preventDefault(); choose(items[active].value) }"
        x-on:keydown.escape="if (open) { $event.stopPropagation(); close() }" x-on:keydown.tab="close()"
        wire:model.blur="state.{{ $path }}" @disabled($dis)>
    <ul class="hc-suggest-list" role="listbox" x-ref="list" x-bind:id="$id('meeting-suggest')" x-show="open && items.length" x-cloak wire:ignore
        aria-label="{{ $placeholder }}">
        <template x-for="(item, i) in items" x-bind:key="item.value">
            <li role="option" x-bind:id="$id('meeting-suggest') + '-' + i" x-bind:aria-selected="active === i ? 'true' : 'false'" x-on:mouseenter="active = i">
                <button type="button" tabindex="-1" x-on:mousedown.prevent x-on:click="choose(item.value)"><span x-text="item.before"></span><mark x-text="item.match"></mark><span x-text="item.after"></span></button>
            </li>
        </template>
    </ul>
</div>
