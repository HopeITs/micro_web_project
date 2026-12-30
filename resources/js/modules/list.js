// X17.2 the list screen (resources/views/components/list/frame.blade.php): which rows are picked, their totals, and the menus of the column names.
// The ticks are the Livewire properties `picked` and `pickedAll` (App\Livewire\Concerns\PicksRows): changed here without a request, sent with the next
// one. With pickedAll the list `picked` holds the rows taken OUT of the whole list.

// Puts an open menu under what opened it, inside the window (position: fixed).
const stand = (menu, opener) => {
    const at = opener.getBoundingClientRect(); const rtl = getComputedStyle(menu).direction === 'rtl';
    const left = rtl ? at.right - menu.offsetWidth : at.left;
    menu.style.left = Math.max(8, Math.min(left, document.documentElement.clientWidth - menu.offsetWidth - 8)) + 'px';
    menu.style.top = Math.max(8, Math.min(at.bottom + 4, window.innerHeight - menu.offsetHeight - 8)) + 'px';
};
const wide = window.matchMedia('(min-width: 641px)'); // a phone draws the rows as cards: their values are plain words

document.addEventListener('alpine:init', () => {
    window.Alpine.data('hcList', ({ max, picks = true, rows = false, sums = true }) => ({
        max, // rows: an action on several rows (ActsOnRows): every tick is a row of its own, so "select all" asks for the rows
        panelOpen: false, moreOpen: false, downloadOpen: false, saveOpen: false, savedOpen: false,
        selecting: false, // the phone shows the tick boxes only after "select rows"
        full: false, figures: null, tick: 0, timer: null, off: null, watcher: null,
        cellOpen: false, cell: { name: '', hide: false, on: false }, // the value of a cell whose menu is open (<x-list.value-menu>)
        init() {
            const id = this.$wire.$id;
            this.off = window.Livewire.hook('commit', ({ component, succeed }) => {
                if (component.id === id) succeed(() => queueMicrotask(() => { this.tick++; if (this.n() === 0) this.figures = null; this.fit(); this.dress(); if (this.gone) this.head(0); }));
            });
            this.watcher = new ResizeObserver(() => this.fit());
            this.$nextTick(() => { if (this.$refs.scroll) this.watcher.observe(this.$refs.scroll); this.fit(); });
            this.$watch('n() > 0 || selecting', (on) => document.body.classList.toggle('has-list-pick', on));
            if (this.n() > 0) this.count();
            this.$root.addEventListener('click', (e) => { const el = e.target.closest('.hc-l-val[role]'); if (el) this.openCell(el); });
            // These buttons go with what they do: the focus goes to the names of the columns.
            this.$root.addEventListener('click', (e) => { if (e.target.closest('[data-without], [data-restore-last]')) this.gone = true; });
            this.$root.addEventListener('keydown', (e) => { if (e.target.matches('.hc-l-val[role]')) this.keys(e); });
            this.redress = () => this.dress();
            this.follow = () => { if (this.cellOpen && this.stop?.isConnected) stand(this.$refs.values, this.stop); };
            wide.addEventListener('change', this.redress);
            window.addEventListener('scroll', this.follow, { passive: true, capture: true });
            window.addEventListener('resize', this.follow, { passive: true });
            this.dress();
        },
        destroy() {
            wide.removeEventListener('change', this.redress); window.removeEventListener('scroll', this.follow, { capture: true }); window.removeEventListener('resize', this.follow);
            this.off?.(); this.watcher?.disconnect(); document.body.classList.remove('has-list-pick');
        },
        values() { return [...this.$root.querySelectorAll('.hc-l-val')]; },
        // Values are buttons on a wide screen. All of them are ONE stop of the Tab key; the arrows move between them.
        dress() {
            const all = this.values();
            this.stop = this.stop?.isConnected ? this.stop : all[0];
            for (const el of all) {
                const set = wide.matches ? { role: 'button', 'aria-haspopup': 'dialog', tabindex: el === this.stop ? 0 : -1, 'aria-expanded': this.cellOpen && el === this.stop } : {};
                for (const name of ['role', 'aria-haspopup', 'tabindex', 'aria-expanded']) name in set ? el.setAttribute(name, set[name]) : el.removeAttribute(name);
                el === this.stop && wide.matches ? el.setAttribute('aria-describedby', 'hc-l-val-hint') : el.removeAttribute('aria-describedby');
            }
        },
        keys(e) {
            const el = e.target;
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); this.openCell(el); return; }
            const row = el.closest('tr'); const side = getComputedStyle(row).direction === 'rtl' ? { ArrowLeft: 1, ArrowRight: -1 } : { ArrowLeft: -1, ArrowRight: 1 };
            const line = e.key in side ? [...row.querySelectorAll('.hc-l-val')] : this.values().filter((v) => v.dataset.field === el.dataset.field);
            const next = { ...side, ArrowUp: -1, ArrowDown: 1 }[e.key];
            if (!next) return;
            e.preventDefault();
            const to = line[line.indexOf(el) + next];
            if (to) { this.stop = to; this.dress(); to.focus(); }
        },
        openCell(el) {
            this.stop = el; el.setAttribute('tabindex', 0); el.focus({ preventScroll: true });
            this.cell = { field: el.dataset.field, value: el.dataset.value, name: el.dataset.name, hide: 'hide' in el.dataset, on: 'on' in el.dataset, column: el.closest('td').cellIndex };
            this.cellOpen = true;
            const place = () => { if (this.$refs.values.offsetWidth) stand(this.$refs.values, el); else if (this.cellOpen) requestAnimationFrame(place); };
            this.dress(); this.$nextTick(place);
        },
        async pickCell(how) {
            const { field, value, column } = this.cell;
            this.cellOpen = false;
            await this.$wire.pickCellValue(field, value, how);
            setTimeout(() => this.head(column), 60); // the value may have left the list
        },
        // The focus, when what held it is gone, goes to the name of a column.
        head(column) {
            this.gone = false;
            if (document.activeElement !== document.body) return;
            const cells = [...(this.$root.querySelector('table')?.tHead.rows[0].cells || [])];
            cells.slice(column).map((c) => c.querySelector('button')).find(Boolean)?.focus({ preventScroll: true });
        },
        // The head sticks to the page only while the table fits; a wider one scrolls inside its frame.
        fit() {
            const box = this.$refs.scroll;
            if (box) box.classList.toggle('is-wide', box.firstElementChild.offsetWidth > box.clientWidth + 1);
        },
        total() { this.tick; return Number(this.$root.dataset.total || 0); },
        shown() { this.tick; return [...this.$root.querySelectorAll('tr[data-row]')].map((row) => row.dataset.row); },
        n() { if (!picks) return 0; return this.$wire.pickedAll ? Math.max(0, this.total() - this.$wire.picked.length) : this.$wire.picked.length; },
        isOn(id) { return this.$wire.picked.includes(id) !== this.$wire.pickedAll; },
        put(ids, on) {
            const add = on !== this.$wire.pickedAll;
            const kept = this.$wire.picked.filter((id) => !ids.includes(id));
            const next = add ? [...kept, ...ids] : kept;
            this.full = next.length > max;
            if (this.full) return false;
            this.$wire.picked = next;
            this.count();
            return true;
        },
        flip(id, box) { if (!this.put([id], !this.isOn(id))) box.checked = this.isOn(id); },
        // 0: none of the rows shown, 1: some, 2: all
        shownState() {
            const rows = this.shown(); const on = rows.filter((id) => this.isOn(id)).length;
            return on === 0 ? 0 : on === rows.length ? 2 : 1;
        },
        flipShown() { this.put(this.shown(), this.shownState() !== 2); },
        pickAll() {
            this.full = false;
            if (rows) { this.$wire.pickAllRows().then(() => this.count()); return; }
            this.$wire.pickedAll = true; this.$wire.picked = []; this.count();
        },
        unpick() { this.full = false; this.selecting = false; this.figures = null; this.$wire.pickedAll = false; this.$wire.picked = []; },
        words(text) { return text.replace(':total', this.total().toLocaleString('en-US')).replace(':n', this.n().toLocaleString('en-US')); },
        // The totals of the picked rows come from the list's own query, a moment after the last tick.
        count() {
            clearTimeout(this.timer);
            if (this.n() === 0 || !sums) { this.figures = null; return; }
            if (rows) this.figures = null; // an action must not keep the number of the rows ticked before
            const timer = this.timer = setTimeout(async () => { const got = await this.$wire.pickedFigures(); if (this.n() > 0 && timer === this.timer) this.figures = got; }, 250);
        },
    }));

    // The menu stands on the page itself (position: fixed), so the frame of a wide table cannot cut it.
    window.Alpine.data('hcColumnMenu', () => ({
        open: false, find: '',
        toggle() { this.open = !this.open; if (this.open) this.$nextTick(() => this.place()); },
        close() { this.open = false; this.$nextTick(() => this.$refs.button.focus({ preventScroll: true })); },
        init() {
            this.move = () => { if (this.open) this.place(); };
            window.addEventListener('scroll', this.move, { passive: true, capture: true });
            window.addEventListener('resize', this.move, { passive: true });
        },
        destroy() { window.removeEventListener('scroll', this.move, { capture: true }); window.removeEventListener('resize', this.move); },
        place() {
            const menu = this.$refs.menu;
            if (menu.offsetWidth === 0) { if (this.open) requestAnimationFrame(() => this.place()); return; } // not drawn yet: its width decides where it stands
            stand(menu, this.$refs.button);
        },
    }));
});
