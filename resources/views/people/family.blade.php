@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $named = collect($homes)->filter(fn ($h) => $h['head_name'] !== null)->values();
    $title = $named->count() === 1 ? __('families.family_of', ['name' => $named[0]['head_name']]) : __('families.book', ['number' => $family->family_number]);
@endphp
<x-layouts.hc :title="$title">
    <div class="hc-pf fm fm-family">
    <x-hc.back :to="route('families.index', ['locale' => $locale])" :label="__('families.back')"/>
    <x-form.head :title="$title">
        <x-slot:facts>
            <li>{{ $en ? $city->name_en : $city->name_ar }}</li>
            <li class="fam-book">
                @if($named->count() === 1)<span>{{ __('people.family_number') }}: <strong class="ltr num">{{ $family->family_number }}</strong></span>
                @else<span>{{ __('families.household_count', ['count' => count($homes)]) }}</span>@endif
                @include('people._copy', ['text' => $family->family_number])
            </li>
        </x-slot:facts>
    </x-form.head>

    @if(count($homes) > 1)
        <x-hc.alert type="warning" :title="__('families.several_title', ['count' => count($homes)])">
            {{ __('families.several_text') }}
            <span class="fam-jump">@foreach($homes as $home)<a class="hc-pf-link" href="#h-{{ $home['head_id'] }}">{{ $home['head_name'] ?? __('families.no_head') }} ({{ $home['totals']['members'] }})</a>@endforeach</span>
        </x-hc.alert>
    @endif
    @if($elsewhere->isNotEmpty())
        <x-hc.alert type="warning" :title="__('families.elsewhere_title')">
            @foreach($elsewhere as $other)
                <a class="hc-link" href="{{ route('families.show', ['locale' => $locale, 'family' => $other->family_id]) }}#h-{{ $other->head_id }}">{{ $other->head_name ?? __('families.no_head') }}</a>@if(! $loop->last)، @endif
            @endforeach
        </x-hc.alert>
    @endif

    <div class="fm-main">
        @forelse($homes as $home)
            <livewire:family-panel :family-id="(int) $family->id" :head-id="$home['head_id']" :compact="false" :key="'h-'.$family->id.'-'.$home['head_id']" />
        @empty
            <section class="hc-card fm-section"><x-hc.empty :title="__('people.no_family')" icon="users">{{ __('families.empty_hint') }}</x-hc.empty></section>
        @endforelse
    </div>
    </div>
</x-layouts.hc>
