import $ from 'jquery';
import installSelect2 from 'select2';
import 'select2/dist/css/select2.css';
import '../../css/modules/meeting-select.css';

if (!$.fn.select2) installSelect2(window, $);

// Arabic-friendly matching that keeps every character in place (so the matched part can be highlighted):
// hamza forms of alef, taa marbuta and alef maqsura are folded, case is ignored.
const foldForSearch = (text) => text.toLocaleLowerCase()
    .replace(/[أإآٱ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي');

document.addEventListener('alpine:init', () => {
    // A specialization box with suggestions from the stored values (#meeting-specialities, filled by the form).
    // With a source (an option id), the texts already written for that option (#meeting-option-texts) instead.
    window.Alpine.data('meetingSuggest', (path, source = null) => ({
        open: false,
        active: -1,
        items: [],
        limit: 8,
        all() {
            try {
                if (source !== null) {
                    return JSON.parse(document.getElementById('meeting-option-texts')?.textContent || '{}')[source] || [];
                }
                return JSON.parse(document.getElementById('meeting-specialities')?.textContent || '[]');
            } catch {
                return [];
            }
        },
        refresh() {
            const typed = this.$refs.input.value.trim();
            const query = foldForSearch(typed);
            const scored = [];
            for (const value of this.all()) {
                const folded = foldForSearch(value);
                const at = query === '' ? -1 : folded.indexOf(query);
                if (query !== '' && (at < 0 || value === typed)) continue;
                scored.push({ value, at, starts: at === 0 || (at > 0 && folded[at - 1] === ' ') });
                if (query === '' && scored.length >= this.limit) break;
            }
            // Matches at the start of the value or of a word first; the server order (most used) otherwise.
            scored.sort((a, b) => Number(b.starts) - Number(a.starts));
            this.items = scored.slice(0, this.limit).map(({ value, at }) => at < 0
                ? { value, before: value, match: '', after: '' }
                : { value, before: value.slice(0, at), match: value.slice(at, at + query.length), after: value.slice(at + query.length) });
            this.active = -1;
            this.open = !this.$refs.input.disabled && this.items.length > 0;
            this.open && this.$nextTick(() => requestAnimationFrame(() => this.place()));
        },
        // The list is wider than a narrow box: open it towards the side that has room.
        place() {
            const list = this.$refs.list;
            list.classList.remove('is-flipped');
            const box = list.getBoundingClientRect();
            if (box.left < 8 || box.right > window.innerWidth - 8) list.classList.add('is-flipped');
        },
        step(direction) {
            if (!this.open) {
                this.refresh();
                if (!this.open) return;
            }
            const count = this.items.length;
            this.active = this.active < 0 && direction < 0 ? count - 1 : (this.active + direction + count) % count;
            this.$nextTick(() => this.$refs.list.children[this.active + 1]?.scrollIntoView({ block: 'nearest' }));
        },
        choose(value) {
            this.$refs.input.value = value;
            this.$wire.$set('state.' + path, value, this.$wire.validateAsFinal !== null);
            this.close();
        },
        close() {
            this.open = false;
            this.active = -1;
        },
    }));

    window.Alpine.data('meetingProfessionSelect', () => ({
        select: null,
        init() {
            const field = this.$refs.profession;
            this.select = $(field);
            this.select.select2({
                width: '100%',
                dir: document.documentElement.dir,
                selectionCssClass: 'hc-select hc-meeting-select',
                dropdownCssClass: 'hc-meeting-select-menu',
                placeholder: field.dataset.placeholder,
                language: { noResults: () => field.dataset.noResults },
                matcher: ({ term = '' }, option) => {
                    const query = term.trim().toLocaleLowerCase();
                    const searchable = option.element?.dataset.search ?? option.text;
                    return !query || searchable.toLocaleLowerCase().includes(query) ? option : null;
                },
            });
            this.select.on('select2:select.meeting', ({ params }) => {
                if (field.hasAttribute('data-paper-registrar-picker')) {
                    this.$wire.$set('state.paperRegistrar', params.data.id === 'none' ? '' : String(params.data.id), this.$wire.validateAsFinal !== null);
                    return;
                }
                if (field.hasAttribute('data-category-picker')) {
                    this.$wire.$set('professionCategory', String(params.data.id));
                    return;
                }
                this.select.val('').trigger('change.select2');
                this.$wire.toggleCareer(Number(params.data.id));
            });
        },
        destroy() {
            this.select?.off('.meeting').select2('destroy');
        },
    }));
});
