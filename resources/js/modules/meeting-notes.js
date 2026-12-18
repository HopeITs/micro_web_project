import '../../css/modules/meeting-notes.css';

function formatInline(text) {
    return text.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
        .replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>')
        .replace(/_([^_\n]+)_/g, '<em>$1</em>')
        .replace(/\+\+([^+\n]+)\+\+/g, '<u>$1</u>');
}

function renderNotes(value) {
    let html = '';
    let list = null;
    for (const line of String(value ?? '').split(/\r?\n/)) {
        const item = line.match(/^(\d+\.|[-*])\s+(.+)$/);
        const nextList = item ? (/^\d/.test(item[1]) ? 'ol' : 'ul') : null;
        if (list !== nextList) {
            if (list) html += '</' + list + '>';
            if (nextList) html += '<' + nextList + '>';
            list = nextList;
        }
        html += item ? '<li dir="auto">' + formatInline(item[2]) + '</li>'
            : '<div dir="auto">' + (formatInline(line) || '<br>') + '</div>';
    }
    return html + (list ? '</' + list + '>' : '');
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('meetingNotes', () => ({
        get preview() {
            return renderNotes(this.$wire.$get(this.$refs.notes.dataset.notesField));
        },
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
