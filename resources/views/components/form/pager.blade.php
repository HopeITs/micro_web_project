{{-- X17.5 the previous and the next section, under the one that is open; nothing when all sections are shown. Inside x-data="formPage()". --}}
<div class="fm-pager" x-show="! all && sections.length > 1">
    <button type="button" class="hc-btn hc-btn-ghost" x-show="beside(-1)" @click="step(-1)"><x-hc.icon name="arrow" :size="16" class="hc-back-icon"/><span x-text="beside(-1)?.title"></span></button>
    <button type="button" class="hc-btn hc-btn-secondary" x-show="beside(1)" @click="step(1)"><span><span class="fm-next">{{ __('forms.page.next') }}</span> <span x-text="beside(1)?.title"></span></span><x-hc.icon name="arrow" :size="16"/></button>
</div>
