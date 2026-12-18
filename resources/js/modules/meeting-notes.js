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
            let start = input.selectionStart;
            let end = input.selectionEnd;
            let replacement;
            if (kind === 'bullets' || kind === 'numbers') {
                start = input.value.slice(0, start).lastIndexOf('\n') + 1;
                const nextBreak = input.value.indexOf('\n', end);
                end = nextBreak < 0 ? input.value.length : nextBreak;
                replacement = input.value.slice(start, end).split('\n').map((line, index) =>
                    (kind === 'numbers' ? (index + 1) + '. ' : '- ') + line.replace(/^(?:\d+\.|[-*])\s+/, '')).join('\n');
                input.setRangeText(replacement, start, end, 'end');
            } else {
                const markers = { bold: ['**', '**'], italic: ['_', '_'], underline: ['++', '++'] };
                const [before, after] = markers[kind];
                const selected = input.value.slice(start, end);
                input.setRangeText(before + selected + after, start, end, 'end');
                input.setSelectionRange(start + before.length, start + before.length + selected.length);
            }
            input.focus();
            input.dispatchEvent(new Event('input', { bubbles: true }));
        },
    }));
});
