{{-- X17.6: all the lists, one 44px line each under its group. --}}
@php($locale = app()->getLocale())
<x-layouts.hc :title="__('lookups.title')">
    <div class="hc-pf fm st-page">
        <x-form.head :title="__('lookups.title')"/>
        <section class="hc-card">
            @foreach($lists as $group => $items)
                <div class="st-group">
                    <h2>{{ __('lookups.groups.'.$group) }}</h2>
                    <ul class="st-lists">
                        @foreach($items as $item)
                            <li>
                                <a href="{{ route('lookups.show', ['locale' => $locale, 'list' => $item['key']]) }}">{{ __('lookups.names.'.$item['key']) }}</a>
                                <span class="st-scope">
                                    <span>{{ $item['city'] ? __('lookups.city_list') : __('lookups.shared_list') }}</span>
                                    @unless($item['editable'])<span><x-hc.icon name="lock" :size="16"/>{{ __('lookups.read_only') }}</span>@endunless
                                </span>
                                <span class="st-counts">{{ __('lookups.counts', ['active' => number_format($item['active']), 'hidden' => number_format($item['hidden'])]) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </section>
        <p class="hc-l-note">{{ __('lookups.intro') }}</p>
    </div>
</x-layouts.hc>
