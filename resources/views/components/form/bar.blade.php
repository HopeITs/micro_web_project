{{--
    X17.5 the one save bar of a form, always in reach: it sticks to the bottom of the window (above the phone's bottom menu) and rests under the
    last field at the end of the page. Inside x-data="formPage()", which knows what was typed since the last save.
    `state` what the server knows (draft kept at…, saved) · `more` rare actions: beside the button on a wide screen, behind "More" on a phone ·
    the slot: the main button, the only red one of the page.
--}}
@props(['unsaved' => null])
<div {{ $attributes->class('fm-bar') }} data-form-bar>
    <p class="fm-state" role="status">
        <span class="is-open" x-show="touched" x-cloak><i></i>{{ $unsaved ?? __('forms.page.unsaved') }}</span>
        <span x-show="! touched">{{ $state ?? '' }}</span>
    </p>
    @isset($lead){{ $lead }}@endisset
    <div class="fm-acts">
        @isset($more)
        <div class="fm-more" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
            <button type="button" class="hc-btn hc-btn-secondary" @click="open = ! open" :aria-expanded="open" aria-expanded="false">{{ __('forms.page.more') }}</button>
            <div class="fm-more-list" :class="{ 'is-open': open }" @click="open = false">{{ $more }}</div>
        </div>
        @endisset
        {{ $slot }}
    </div>
</div>
