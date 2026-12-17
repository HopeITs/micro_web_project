import $ from 'jquery';
import installSelect2 from 'select2';
import 'select2/dist/css/select2.css';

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
                placeholder: field.dataset.placeholder,
                language: { noResults: () => field.dataset.noResults },
            });
            this.select.on('select2:select.meeting', ({ params }) => {
                this.select.val('').trigger('change.select2');
                this.$wire.toggleCareer(Number(params.data.id));
            });
        },
        destroy() {
            this.select?.off('.meeting').select2('destroy');
        },
    }));
});
