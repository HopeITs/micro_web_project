<div class="hc-field" x-data="{
    replace(start, end, content) {
        const input = this.$refs.answer;
        input.focus();
        input.setRangeText(content, start, end, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    },
    numberLines() {
        const input = this.$refs.answer;
        const start = input.value.slice(0, input.selectionStart).lastIndexOf('\n') + 1;
        const nextBreak = input.value.indexOf('\n', input.selectionEnd);
        const end = nextBreak === -1 ? input.value.length : nextBreak;
        const lines = input.value.slice(start, end).split('\n');
        const previous = input.value.slice(0, Math.max(0, start - 1)).split('\n').pop();
        const previousNumber = previous?.match(/^(\d+)\. /);
        const first = previousNumber ? Number(previousNumber[1]) + 1 : 1;
        this.replace(start, end, lines.map((line, index) => (first + index) + '. ' + line.replace(/^\d+\. /, '')).join('\n'));
    },
    continueList(event) {
        const input = this.$refs.answer;
        const cursor = input.selectionStart;
        if (event.isComposing || event.shiftKey || cursor !== input.selectionEnd || (cursor !== input.value.length && input.value[cursor] !== '\n')) return;
        const start = input.value.slice(0, cursor).lastIndexOf('\n') + 1;
        const item = input.value.slice(start, cursor).match(/^(\d+)\. (.*)$/);
        if (!item) return;
        event.preventDefault();
        if (item[2].trim() === '') {
            this.replace(start, cursor, '');
        } else {
            this.replace(cursor, cursor, '\n' + (Number(item[1]) + 1) + '. ');
        }
    }
}">
    @unless($dis)
        <div class="hc-chips">
            <x-hc.button type="button" variant="secondary" size="sm"
                x-on:mousedown.prevent x-on:click="numberLines()">{{ __('field.meeting.numbered_list') }}</x-hc.button>
        </div>
    @endunless
    <textarea class="hc-input" rows="3" x-ref="answer" aria-label="{{ $q->label }}"
        x-on:keydown.enter="continueList($event)" wire:model.blur="state.tx.{{ $q->id }}" @disabled($dis)></textarea>
</div>
