import '../../css/modules/meeting-notes.css';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('meetingNotes', () => ({
        format(kind) {
            const input = this.$refs.notes;
            const start = input.value.slice(0, input.selectionStart).lastIndexOf('\n') + 1;
            const nextBreak = input.value.indexOf('\n', input.selectionEnd);
            const end = nextBreak < 0 ? input.value.length : nextBreak;
            const replacement = input.value.slice(start, end).split('\n').map((line, index) =>
                (kind === 'numbers' ? (index + 1) + '. ' : '- ') + line.replace(/^(?:\d+\.|[-*])\s+/, '')).join('\n');
            this.replace(input, start, end, replacement);
        },
        continueList(event) {
            const input = this.$refs.notes;
            const cursor = input.selectionStart;
            if (event.isComposing || event.shiftKey || cursor !== input.selectionEnd || (cursor !== input.value.length && input.value[cursor] !== '\n')) return;
            const start = input.value.slice(0, cursor).lastIndexOf('\n') + 1;
            const item = input.value.slice(start, cursor).match(/^(\d+\.|[-*]) (.*)$/);
            if (!item) return;
            event.preventDefault();
            if (item[2].trim() === '') {
                this.replace(input, start, cursor, '');
                return;
            }
            const marker = /^\d/.test(item[1]) ? (parseInt(item[1], 10) + 1) + '.' : item[1];
            this.replace(input, cursor, cursor, '\n' + marker + ' ');
        },
        replace(input, start, end, replacement) {
            input.focus();
            input.setRangeText(replacement, start, end, 'end');
            input.dispatchEvent(new Event('input', { bubbles: true }));
        },
    }));
});
