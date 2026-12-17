import $ from 'jquery';
import installSelect2 from 'select2';
import 'select2/dist/css/select2.css';
import '../../css/modules/meeting-select.css';

if (!$.fn.select2) installSelect2(window, $);

document.addEventListener('alpine:init', () => {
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
