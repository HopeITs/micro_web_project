{{-- $path identifies the attendee or participant row in the meeting state. --}}
<div class="hc-meeting-project-picker" data-meeting-project
    x-data="{
        open: false, active: -1,
        step(direction) {
            const rows = this.$refs.results?.children;
            if (!rows?.length) return;
            this.open = true;
            this.active = this.active < 0 && direction < 0
                ? rows.length - 1
                : (this.active + direction + rows.length) % rows.length;
            this.$nextTick(() => rows[this.active]?.scrollIntoView({ block: 'nearest' }));
        },
        chooseActive() {
            this.$refs.results?.children[this.active]?.querySelector('button').click();
        }
    }"
    x-id="['meeting-project-results']"
    x-on:click.outside="open = false" x-on:focusout="open = open && $el.contains($event.relatedTarget)">
    <input class="hc-input ltr" type="search" placeholder="{{ __('field.meeting.project') }}" aria-label="{{ __('field.meeting.project') }}" autocomplete="off"
        role="combobox" aria-autocomplete="list" x-bind:aria-controls="$id('meeting-project-results')"
        @if($activeRow === $path && $rowHits->isNotEmpty())
            x-bind:aria-expanded="open" x-bind:aria-activedescendant="open && active >= 0 ? $id('meeting-project-results') + '-' + active : null"
        @else
            aria-expanded="false"
        @endif
        x-on:focus="open = true; active = -1" x-on:input="open = true; active = -1"
        x-on:keydown.down.prevent="step(1)" x-on:keydown.up.prevent="step(-1)"
        x-on:keydown.escape="open = false" x-on:keydown.enter.prevent="chooseActive()"
        wire:model.live.debounce.300ms="state.{{ $path }}.project" wire:focus="focusRow('{{ $path }}')" @disabled($dis)>
    @if($activeRow === $path && $rowHits->isNotEmpty())
        <ul class="hc-meeting-project-results" role="listbox" x-ref="results" x-bind:id="$id('meeting-project-results')" x-show="open" x-cloak>
            @foreach($rowHits as $i => $b)
                <li role="option" x-bind:id="$id('meeting-project-results') + '-{{ $i }}'" x-bind:aria-selected="active === {{ $i }}"
                    x-on:mouseenter="active = {{ $i }}" wire:key="mp-{{ $path }}-{{ $b->project }}">
                    <button type="button" tabindex="-1" wire:click="pickRow('{{ $path }}', '{{ $b->project }}')" data-pick-row="{{ $b->project }}"
                        x-on:mousedown.prevent x-on:click="open = false">
                        <strong dir="ltr">{{ $b->project }}</strong>
                        <span dir="auto">{{ $b->name }}</span>
                        <span class="muted">{{ $b->state }}</span>
                    </button>
                </li>
            @endforeach
        </ul>
    @endif
</div>
