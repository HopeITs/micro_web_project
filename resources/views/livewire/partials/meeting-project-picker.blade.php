<div class="hc-meeting-project-picker"
    x-data="{
        open: false, matches: [], active: -1,
        usedProjects() {
            const path = this.$refs.number.dataset.projectField.split('.');
            path.pop();
            const currentIndex = path.pop();
            return new Set(Object.entries(this.$wire.$get(path.join('.')) ?? {})
                .filter(([index]) => index !== currentIndex)
                .map(([, row]) => String(row.project ?? '').trim().toUpperCase()));
        },
        search() {
            const query = this.$refs.number.value.trim().toLocaleLowerCase();
            const used = this.usedProjects();
            this.matches = Array.from(document.getElementById('meeting-projects').options)
                .filter(option => !used.has(option.value.toUpperCase()))
                .filter(option => (option.value + ' ' + option.label).toLocaleLowerCase().includes(query))
                .slice(0, 12).map(option => ({ number: option.value, name: option.label, speciality: option.dataset.speciality ?? '' }));
            this.active = -1;
            this.open = this.matches.length > 0;
        },
        step(direction) {
            if (!this.open) this.search();
            if (!this.open) return;
            this.active = this.active < 0 && direction < 0
                ? this.matches.length - 1
                : (this.active + direction + this.matches.length) % this.matches.length;
            this.$nextTick(() => this.$refs.results.children[this.active]?.scrollIntoView({ block: 'nearest' }));
        },
        choose(match) {
            if (this.usedProjects().has(match.number.toUpperCase())) {
                this.search();
                return;
            }
            const projectField = this.$refs.number.dataset.projectField;
            const rowField = projectField.slice(0, -'.project'.length);
            this.$wire.$set(rowField + '.name', match.name, false);
            this.$wire.$set(rowField + '.speciality', match.speciality, false);
            this.$wire.$set(projectField, match.number, this.$wire.validateAsFinal !== null);
            this.open = false;
        }
    }"
    x-on:click.outside="open = false" x-on:focusout="if (!$el.contains($event.relatedTarget)) open = false"
    x-id="['meeting-project-results']">
    <input class="hc-input ltr" x-ref="number" data-project-field="{{ $projectField }}" autocomplete="off"
        placeholder="{{ __('field.meeting.project') }}" aria-label="{{ __('field.meeting.project') }}"
        role="combobox" aria-autocomplete="list" x-bind:aria-expanded="open"
        x-bind:aria-controls="$id('meeting-project-results')"
        x-bind:aria-activedescendant="open && active >= 0 ? $id('meeting-project-results') + '-' + active : null"
        x-on:focus="search()" x-on:input="search()" x-on:keydown.down.prevent="step(1)"
        x-on:keydown.up.prevent="step(-1)" x-on:keydown.escape="open = false"
        x-on:keydown.enter.prevent="if (open && active >= 0) choose(matches[active])"
        wire:model.blur="{{ $projectField }}" @disabled($dis)>
    <ul class="hc-meeting-project-results" role="listbox" x-ref="results" x-bind:id="$id('meeting-project-results')" x-show="open" x-cloak>
        <template x-for="(match, index) in matches" :key="match.number">
            <li role="option" x-bind:id="$id('meeting-project-results') + '-' + index"
                x-bind:aria-selected="index === active" x-on:mouseenter="active = index"
                x-on:mousedown.prevent x-on:click="choose(match)">
                <strong dir="ltr" x-text="match.number"></strong>
                <span dir="auto" x-text="match.name"></span>
            </li>
        </template>
    </ul>
</div>
