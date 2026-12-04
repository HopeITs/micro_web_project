// Module script: report documents (X8.5b, App\Livewire\ReportsPage). Imported by ../app.js; Alpine is provided by Livewire.
//
// rpWriter: a writing block of a report page. The editable area is wire:ignore'd; its text is read back as plain blocks
// ({kind: p|h|li, text}, "**x**" bold, "{{n:key}}" a live number) and sent to setBlocks() on blur, after a toolbar action and
// after a pause in typing. The server reduces whatever arrives to that shape again; nothing here decides what is stored.

const BLOCK = new Set(['P', 'DIV', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'UL', 'OL', 'LI', 'BLOCKQUOTE', 'SECTION']);

// Plain text of a text node: no "**" or "{{ }}" of its own, so only the editor's bold and live numbers make them.
const plain = (text) => String(text ?? '').replace(/ /g, ' ').replace(/\*{2,}/g, '*').replace(/\{\{|\}\}/g, '');

const isBold = (el) => {
    if (el.tagName === 'B' || el.tagName === 'STRONG') return true;
    const weight = el.style?.fontWeight ?? '';
    return weight === 'bold' || parseInt(weight, 10) >= 600;
};

// The blocks of an editable area.
export function readBlocks(root) {
    const blocks = [];
    let cur = null;
    const start = (kind) => { cur = { kind, segs: [] }; blocks.push(cur); };
    const push = (t, b) => { if (!cur) start('p'); cur.segs.push({ t, b }); };
    const inline = (node, bold) => {
        if (node.nodeType === Node.TEXT_NODE) { push(plain(node.nodeValue), bold); return; }
        if (node.nodeType !== Node.ELEMENT_NODE) return;
        if (node.dataset && node.dataset.key) { push('{{n:' + node.dataset.key + '}}', bold); return; }
        if (node.tagName === 'BR') { if (cur) start(cur.kind); return; }
        if (BLOCK.has(node.tagName)) { block(node); cur = null; return; }
        const b = bold || isBold(node);
        node.childNodes.forEach((child) => inline(child, b));
    };
    const block = (node) => {
        if (node.tagName === 'UL' || node.tagName === 'OL') {
            node.childNodes.forEach((child) => {
                if (child.nodeType === Node.ELEMENT_NODE && child.tagName === 'LI') {
                    start('li');
                    child.childNodes.forEach((x) => inline(x, false));
                } else if (child.nodeType === Node.ELEMENT_NODE) {
                    block(child);
                }
            });
            cur = null;
            return;
        }
        start(/^H[1-6]$/.test(node.tagName) ? 'h' : node.tagName === 'LI' ? 'li' : 'p');
        node.childNodes.forEach((child) => inline(child, false));
        cur = null;
    };
    root.childNodes.forEach((node) => {
        if (node.nodeType === Node.ELEMENT_NODE && BLOCK.has(node.tagName)) block(node);
        else inline(node, false);
    });

    return blocks.map(({ kind, segs }) => {
        const merged = [];
        segs.forEach((s) => {
            const last = merged[merged.length - 1];
            if (last && last.b === s.b) last.t += s.t; else merged.push({ ...s });
        });
        const text = merged.map((s) => {
            if (!s.b || s.t.trim() === '') return s.t;
            const [, lead, mid, trail] = s.t.match(/^(\s*)([\s\S]*?)(\s*)$/);
            return lead + '**' + mid + '**' + trail;
        }).join('').replace(/\s+/g, ' ').trim();
        return { kind, text };
    }).filter((b) => b.text.replace(/\*\*/g, '').trim() !== '');
}

// rpFigures: the figures of the open report that were not computed yet are loaded after the page, one at a time in page order,
// each request starting when the previous one returned (loadFigure() is renderless: nothing on the page is drawn again, so the
// writing blocks keep their text, focus and caret). A table or chart is put in its placeholder; live numbers fill their chips
// ("…") by key inside their block. A figure that fails is drawn by the server with its reason and "try again".
const pumps = new Set();
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('commit', ({ succeed }) => succeed(() => setTimeout(() => pumps.forEach((p) => p.pump()), 30)));
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('rpFigures', () => ({
        busy: false,
        init() {
            pumps.add(this);
            this.$nextTick(() => this.pump());
        },
        destroy() {
            pumps.delete(this);
        },
        pump() {
            if (this.busy) return;
            const el = this.$root.querySelector('[data-fig]:not([data-fig-error])');
            if (!el) return;
            const hash = el.dataset.fig;
            this.busy = true;
            Promise.resolve(this.$wire.loadFigure(hash))
                .then((r) => this.apply(hash, r), () => this.skip(hash))
                .finally(() => { this.busy = false; this.pump(); });
        },
        // Not to be asked again until the page is drawn again (a failure is drawn by the server with its reason).
        skip(hash) {
            this.$root.querySelectorAll(`[data-fig="${hash}"]`).forEach((el) => el.setAttribute('data-fig-error', '1'));
        },
        apply(hash, r) {
            if (!r || r.status !== 'done') { this.skip(hash); return; }
            const css = document.getElementById('rp-fig-css');
            if (css && r.css && css.textContent.trim() === '') css.textContent = r.css;
            this.$root.querySelectorAll(`[data-fig="${hash}"]`).forEach((el) => {
                if (r.kind === 'item') {
                    el.innerHTML = r.value;
                    el.classList.remove('is-pending');
                    el.removeAttribute('aria-busy');
                } else {
                    const scope = document.getElementById(el.dataset.scope);
                    Object.entries(r.value || {}).forEach(([key, value]) => {
                        scope?.querySelectorAll(`.rpb-num[data-key="${key}"]`).forEach((chip) => { chip.textContent = value; });
                    });
                }
                el.removeAttribute('data-fig');
            });
        },
    }));

    window.Alpine.data('rpWriter', (page, index, rev) => ({
        last: '',
        range: null,
        timer: null,
        keep: null,
        flushNow: null,
        init() {
            this.last = JSON.stringify(readBlocks(this.$refs.area));
            this.mark();
            this.keep = () => {
                const sel = window.getSelection();
                if (sel && sel.rangeCount && this.$refs.area.contains(sel.anchorNode)) this.range = sel.getRangeAt(0).cloneRange();
            };
            document.addEventListener('selectionchange', this.keep);
            // Text typed just before the tab is hidden or left is sent at once, not lost with the pause timer.
            this.flushNow = () => { if (this.timer) this.sync(); };
            document.addEventListener('visibilitychange', this.flushNow);
            window.addEventListener('pagehide', this.flushNow);
        },
        destroy() {
            document.removeEventListener('selectionchange', this.keep);
            document.removeEventListener('visibilitychange', this.flushNow);
            window.removeEventListener('pagehide', this.flushNow);
            // Not sent from here: after a redraw the page/item numbers of this editor may point at another block.
            // Blur, a hidden tab and leaving the page have already sent it.
            clearTimeout(this.timer);
            this.timer = null;
        },
        mark() {
            const area = this.$refs.area;
            area.classList.toggle('is-empty', area.textContent.trim() === '' && !area.querySelector('[data-key]'));
        },
        typed() {
            this.mark();
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.sync(), 1500);
        },
        sync() {
            clearTimeout(this.timer);
            this.timer = null;
            const blocks = readBlocks(this.$refs.area);
            const json = JSON.stringify(blocks);
            if (json === this.last) return Promise.resolve();
            this.last = json;
            return this.$wire.setBlocks(page, index, blocks, rev);
        },
        restore() {
            const area = this.$refs.area;
            area.focus();
            if (this.range) {
                const sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(this.range);
            }
        },
        exec(command, value = null) {
            this.restore();
            document.execCommand(command, false, value);
            this.mark();
            this.sync();
        },
        bold() { this.exec('bold'); },
        list() { this.exec('insertUnorderedList'); },
        heading() {
            this.restore();
            const current = String(document.queryCommandValue('formatBlock') || '').toLowerCase().replace(/[<>]/g, '');
            this.exec('formatBlock', current === 'h3' ? '<p>' : '<h3>');
        },
        paste(event) {
            const text = event.clipboardData?.getData('text/plain') ?? '';
            document.execCommand('insertText', false, text);
            this.typed();
        },
        number() {
            Promise.resolve(this.sync()).then(() => this.$wire.addNumber(page, index, rev));
        },
        remove() {
            clearTimeout(this.timer);
            this.timer = null;
            this.$wire.removeItem(index, page, rev);
        },
    }));
});
