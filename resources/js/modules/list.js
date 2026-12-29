// X17.2 the list screen (resources/views/components/list/frame.blade.php): which rows are picked, their totals, and the menus of the column names.
// The ticks are the Livewire properties `picked` and `pickedAll` (App\Livewire\Concerns\PicksRows): changed here without a request, sent with the next
// one. With pickedAll the list `picked` holds the rows taken OUT of the whole list.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('hcList', ({ max, picks = true, rows = false }) => ({
        max, // rows: an action on several rows (ActsOnRows): every tick is a row of its own, so "select all" asks for the rows
        panelOpen: false, moreOpen: false, downloadOpen: false, saveOpen: false, savedOpen: false,
        selecting: false, // the phone shows the tick boxes only after "select rows"
        full: false, figures: null, tick: 0, timer: null, off: null, watcher: null,
        init() {
            const id = this.$wire.$id;
            this.off = window.Livewire.hook('commit', ({ component, succeed }) => {
                if (component.id === id) succeed(() => queueMicrotask(() => { this.tick++; if (this.n() === 0) this.figures = null; this.fit(); }));
            });
            this.watcher = new ResizeObserver(() => this.fit());
            this.$nextTick(() => { if (this.$refs.scroll) this.watcher.observe(this.$refs.scroll); this.fit(); });
            this.$watch('n() > 0 || selecting', (on) => document.body.classList.toggle('has-list-pick', on));
            if (this.n() > 0) this.count();
        },
        destroy() { this.off?.(); this.watcher?.disconnect(); document.body.classList.remove('has-list-pick'); },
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
            if (this.n() === 0) { this.figures = null; return; }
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
            const at = this.$refs.button.getBoundingClientRect(); const rtl = getComputedStyle(menu).direction === 'rtl';
            const left = rtl ? at.right - menu.offsetWidth : at.left;
            menu.style.left = Math.max(8, Math.min(left, document.documentElement.clientWidth - menu.offsetWidth - 8)) + 'px';
            menu.style.top = Math.max(8, Math.min(at.bottom + 4, window.innerHeight - menu.offsetHeight - 8)) + 'px';
        },
    }));
});
