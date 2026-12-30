{{--
    X17.5 the sections of a long form as a list to jump through; inside x-data="formPage()" (resources/js/modules/forms.js), beside the
    x-form.section elements it names. Beside the form on a wide screen; one line that opens the list on a phone or a tablet.
    :steps list of [key, anchor, title, filled, total, missing (labels), errors, read?, count? (shown after the title)]. The sign says: a tick = started and nothing required is
    missing, a circle = still empty, a half circle = something required is missing, "!" = an error. The slot stands under the list.
--}}
@props(['steps', 'label'])
<nav class="fm-steps" aria-label="{{ $label }}">
    <button type="button" class="fm-steps-now" @click="list = ! list" :aria-expanded="list" aria-expanded="false" aria-controls="fm-steps-list">
        <span class="fm-steps-n num" x-text="place()"></span><strong x-text="title()">{{ $label }}</strong><x-hc.icon name="chevron" :size="18"/>
    </button>
    <div class="fm-steps-list" id="fm-steps-list" :class="{ 'is-open': list }">
        <ol>
        @foreach($steps as $i => $s)
            @php($sign = $s['errors'] ? 'has-error' : ($s['missing'] ? 'is-missing' : (($s['read'] ?? false) ? 'is-read' : ($s['filled'] ? 'is-done' : 'is-empty'))))
            @php($said = ['has-error' => trans_choice('applications.guide.errors', $s['errors'], ['count' => $s['errors']]), 'is-missing' => __('forms.page.missing', ['count' => count($s['missing'])]), 'is-read' => __('forms.page.read'), 'is-done' => __('forms.page.started'), 'is-empty' => __('forms.page.empty')][$sign])
            <li><a href="#{{ $s['anchor'] }}" class="fm-step {{ $sign }}" data-step="{{ $s['key'] }}" title="{{ $said }}" x-bind:aria-current="current === '{{ $s['anchor'] }}' ? 'step' : null">
                <span class="fm-sign" aria-hidden="true"><i>{!! ['has-error' => '!', 'is-done' => '✓'][$sign] ?? '' !!}</i></span>
                <span class="t"><span class="num">{{ $i + 1 }}.</span> {{ $s['title'] }}@isset($s['count']) <bdi class="num">{{ $s['count'] }}</bdi>@endisset @if(in_array($sign, ['has-error', 'is-missing'], true)) <small>{{ $said }}</small>@else<span class="sr-only"> · {{ $said }}</span>@endif</span></a></li>
        @endforeach
        </ol>
        <button type="button" class="hc-pf-link fm-all" @click="showAll(! all)" x-text="all ? @js(__('forms.page.one')) : @js(__('forms.page.all'))">{{ __('forms.page.all') }}</button>
        {{ $slot }}
    </div>
</nav>
