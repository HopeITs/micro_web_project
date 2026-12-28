// X17.1: the frame of every page. The sidebar's pinned items, the "add" window opened from the "New" menu, and the two-line limit of list tables.

// The table density setting is gone (one row height for every list): drop what it left in this browser.
try { localStorage.removeItem('hc-density'); } catch (_) {}

/* ---- sidebar: pinned items, kept in this browser only and per account. The items are read from the menu the server drew, so a pin
 * of an item the account may no longer open has no row to point at and is ignored. */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('hcSidebar', (account) => ({
        pins: [],
        items: {},
        menu: null,
        init() {
            this.menu = this.$root; // a button inside a group has the group as its own $root
            this.menu.querySelectorAll('[data-nav-key]').forEach((row) => {
                const link = row.querySelector('.hc-nav-link');
                this.items[row.dataset.navKey] = {
                    key: row.dataset.navKey, url: link.getAttribute('href'), current: link.hasAttribute('aria-current'), unpin: row.dataset.unpin,
                    label: row.querySelector('.hc-nav-label').textContent, note: row.querySelector('.hc-nav-ro')?.textContent ?? '', icon: link.querySelector('svg').outerHTML,
                };
            });
            try { const saved = JSON.parse(localStorage.getItem('hc.pins.' + account) || '[]'); this.pins = Array.isArray(saved) ? saved.map(String) : []; } catch (_) {}
        },
        isPinned(key) { return this.pins.includes(key); },
        pinned() { return this.pins.map((key) => this.items[key]).filter(Boolean); },
        groupHasItems(group) { return [...group.querySelectorAll('[data-nav-key]')].some((row) => !this.isPinned(row.dataset.navKey)); },
        toggle(key) {
            const adding = !this.isPinned(key);
            this.pins = adding ? [...this.pins, key] : this.pins.filter((k) => k !== key);
            try { localStorage.setItem('hc.pins.' + account, JSON.stringify(this.pins)); } catch (_) {}
            // The pressed button left with its row: the keyboard goes on from the item's new place.
            setTimeout(() => {
                const row = adding ? [...this.menu.querySelectorAll('.hc-nav-pins .hc-nav-row')].at(-1) : this.menu.querySelector(`[data-nav-key="${key}"]`);
                row?.querySelector('.hc-nav-link')?.focus({ preventScroll: true });
            }, 60);
        },
    }));
});

/* ---- "#new" (App\Support\NewMenu): the list page opens the window of its own "add" button. The hash is removed, so a reload does not open it again. */
const openAdd = () => {
    if (location.hash !== '#new') return;
    history.replaceState(history.state, '', location.pathname + location.search);
    document.querySelector('[data-complaint-add], .hc-main .hc-page-head .hc-cmdk-root > .hc-btn')?.click();
};
document.addEventListener('livewire:initialized', () => setTimeout(openAdd, 60));
window.addEventListener('hashchange', () => setTimeout(openAdd, 60));

/* ---- list tables: a cell of running text takes two lines at most; the whole text stays in the page and in the cell's title.
 * Cells built of blocks or holding a control are left as they are, and so are tables whose rows are filled in. */
const FIELD = 'input:not([type="checkbox"]):not([type="hidden"]), select, textarea';
const wide = window.matchMedia('(min-width: 721px)');
const unclamp = (root) => root.querySelectorAll('.hc-two-lines').forEach((box) => { if (box.dataset.titled) box.parentElement?.removeAttribute('title'); box.replaceWith(...box.childNodes); });

const clamp = (root = document) => {
    if (!wide.matches) return;
    const long = [];
    root.querySelectorAll('.hc-table-wrap > .hc-table').forEach((table) => {
        if (!table.tBodies.length || [...table.tBodies].some((body) => body.querySelector(FIELD))) return;
        [...table.tBodies].forEach((body) => [...body.rows].forEach((row) => [...row.cells].forEach((cell) => {
            if (cell.offsetHeight < 60 || cell.colSpan > 1 || cell.querySelector('.hc-two-lines, button, details, [x-data], img')) return;
            if ([...cell.querySelectorAll('*')].some((child) => !(child instanceof SVGElement) && getComputedStyle(child).display !== 'inline')) return;
            const range = document.createRange();
            range.selectNodeContents(cell);
            if (range.getBoundingClientRect().height > parseFloat(getComputedStyle(cell).lineHeight) * 2.4) long.push(cell);
        })));
    });
    long.forEach((cell) => {
        const box = document.createElement('div');
        box.className = 'hc-two-lines';
        if (!cell.title) { cell.title = cell.textContent.trim().replace(/\s+/g, ' '); box.dataset.titled = '1'; }
        box.append(...cell.childNodes);
        cell.append(box);
    });
};

const later = () => requestAnimationFrame(() => clamp());
if (document.readyState === 'complete') later(); else window.addEventListener('load', later);
document.fonts?.ready.then(later);
wide.addEventListener('change', () => { unclamp(document); later(); });
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('morph', ({ el }) => unclamp(el));
    window.Livewire.hook('morphed', later);
});
