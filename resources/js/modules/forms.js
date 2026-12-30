// Module script: X17.5 entry forms and record pages (resources/views/components/form). Imported by ../app.js; Alpine is provided by Livewire.

// "Show all sections" is a habit of the person, kept in this browser.
const ALL_KEY = 'mp.form.all-sections';
const stored = () => { try { return window.localStorage.getItem(ALL_KEY) === '1'; } catch { return false; } };

document.addEventListener('alpine:init', () => {
    // One form: which of its sections is open, what was typed since the last save, and the way to the first error. A form without sections
    // uses only the last two. `draft`: the server keeps a draft and says itself what is not in it yet, so every answer of it clears "touched".
    // Without a draft the browser asks before the page is left with something typed and not saved. `guard: false`: the page asks by itself.
    // `scoped`: a page with several forms, each its own component; "saved" and "errors" of one do not reach the others.
    window.Alpine.data('formPage', ({ draft = false, guard = ! draft, scoped = false } = {}) => ({
        sections: [], current: '', all: stored(), list: false, touched: false, pending: '', wait: null, off: [], dirty: new Set(),
        init() {
            const listen = (target, name, call, options) => { target.addEventListener(name, call, options); this.off.push(() => target.removeEventListener(name, call, options)); };
            const typed = (event) => {
                if (event.target.closest('[data-form-skip], [data-ts-ui], .fm-bar')) return;
                this.touched = true;
                if (event.target.form) this.dirty.add(event.target.form);
            };
            listen(this.$el, 'input', typed);
            listen(this.$el, 'change', typed);
            listen(this.$el, 'click', (event) => {
                if (event.target.closest('[data-changes]')) this.touched = true;
                const link = event.target.closest('a[href^="#"]');
                if (link && this.go(link.getAttribute('href').slice(1), true)) event.preventDefault();
            });
            // The browser's own check (a date before 1900) must not stop on a field that is out of sight.
            listen(this.$el, 'invalid', (event) => {
                const field = event.target;
                if (field.checkVisibility()) return;
                event.preventDefault();
                if (this.wait) return;
                this.wait = setTimeout(() => { this.wait = null; this.show(field); field.reportValidity(); }, 30);
            }, true);
            listen(window, 'hashchange', () => this.go(window.location.hash.slice(1)));
            const root = this.$el;
            // The events of a Livewire answer start on the component's own element.
            const mine = ({ target }) => !scoped || !(target instanceof Element) || target.contains(root) || root.contains(target);
            listen(window, 'form-saved', (event) => { if (mine(event)) { this.touched = false; this.dirty.clear(); } });
            listen(window, 'form-errors', (event) => { if (mine(event)) setTimeout(() => this.firstError(), 60); });
            if (guard) {
                listen(window, 'beforeunload', (event) => { if (this.touched) { event.preventDefault(); event.returnValue = ''; } });
                // Not when it is this form that leaves: a plain form that is sent, or a save that ends on another page.
                // Of a page with several forms, what was typed into another one would still be lost: the browser then asks.
                listen(root, 'submit', (event) => { if (event.defaultPrevented) return; this.dirty.delete(event.target); this.touched = this.dirty.size > 0; });
                this.off.push(window.Livewire.interceptRequest(({ request, onRedirect }) => onRedirect(() => {
                    if ([...request.messages].some(({ component }) => component.el.contains(root) || root.contains(component.el))) this.touched = false;
                })));
            }
            this.off.push(window.Livewire.hook('morphed', ({ el }) => {
                if (!el.contains(root) && !root.contains(el)) return;
                if (draft) this.touched = false;
                this.sync();
                // The answer of a button that writes over the form (the completeness check) is brought to the eye.
                if (this.pending) { const id = this.pending; this.pending = ''; this.reveal(id); }
            }));
            this.sync();
            const hash = window.location.hash.slice(1);
            if (hash) this.$nextTick(() => this.go(hash));
        },
        destroy() { this.off.forEach((stop) => stop?.()); },
        // The sections of the page as they stand now (a full application has two more than a preliminary one).
        sync() {
            const found = [...this.$root.querySelectorAll('[data-form-section]')];
            this.sections = found.map((section) => ({ id: section.id, title: section.dataset.title }));
            if (found.length && !this.sections.some((section) => section.id === this.current)) this.current = this.sections[0].id;
            this.apply();
        },
        apply() {
            this.$root.querySelectorAll('[data-form-section]').forEach((section) => section.toggleAttribute('data-closed', !this.all && section.id !== this.current));
            this.$root.querySelectorAll('[data-with-section]').forEach((part) => part.toggleAttribute('data-closed', !this.all && part.dataset.withSection !== this.current));
        },
        at() { return this.sections.findIndex((section) => section.id === this.current); },
        beside(way) { return this.sections[this.at() + way] ?? null; },
        title() { return this.sections[this.at()]?.title ?? ''; },
        place() { return `${this.at() + 1} / ${this.sections.length}`; },
        showAll(all) {
            this.all = all;
            try { window.localStorage.setItem(ALL_KEY, all ? '1' : '0'); } catch { /* private window */ }
            this.apply();
            this.$nextTick(() => document.getElementById(this.current)?.scrollIntoView({ block: 'start' }));
        },
        step(way) { const next = this.beside(way); if (next) this.go(next.id, true); },
        // Opens the section with this id, or the one that holds the element with this id. False when it is not of this form.
        go(id, focus = false) {
            const target = id ? document.getElementById(id) : null;
            const section = target && this.$root.contains(target) ? target.closest('[data-form-section]') : null;
            if (!section) return false;
            const moved = section.id !== this.current;
            this.current = section.id;
            this.list = false;
            this.apply();
            window.history.replaceState(window.history.state, '', `#${id}`);
            this.$nextTick(() => {
                if (target !== section) { this.show(target); return; }
                (this.all ? section : this.$root.querySelector('.fm-body') ?? section).scrollIntoView({ block: 'start' });
                if (focus) section.querySelector('h2')?.focus({ preventScroll: true });
            });
            // The signs of the list follow what was typed in the section just left.
            if (moved && this.touched) this.$wire?.$refresh();
            return true;
        },
        // Brings a field to the eye: its section, its folds, then the middle of the window.
        show(field) {
            const section = field.closest('[data-form-section]');
            if (section) { this.current = section.id; this.apply(); }
            for (let fold = field.closest('details'); fold; fold = fold.parentElement.closest('details')) fold.open = true;
            const row = field.closest('[data-row]');
            if (row) window.Alpine.$data(row).edit = true;
            field.scrollIntoView({ block: 'center' });
        },
        firstError() {
            const error = [...this.$root.querySelectorAll('.hc-error')].find((el) => el.textContent.trim() !== '');
            if (!error) { this.$root.querySelector('.hc-alert-danger')?.scrollIntoView({ block: 'center' }); return; }
            this.show(error);
            // After the row or fold it stands in has opened.
            this.$nextTick(() => error.closest('.hc-field, td, .fm-q')?.querySelector('input:not([type="hidden"]), select, textarea')?.focus({ preventScroll: true }));
        },
        reveal(id) { setTimeout(() => document.getElementById(id)?.scrollIntoView({ block: 'center' }), 60); },
    }));
});
