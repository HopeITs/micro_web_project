{{--
    The source of the search page as its title (X6.1; it was a row of tabs and a second list): the main sources and "All data" (X5.6)
    first, then the search types in their groups. $source is the current key ('all' for "All data"). "All data" is a page of its own, and
    there ($links) every choice is a link back to the search page: those options carry their address in data-href.
--}}
@php
    $links = $links ?? false;
    $address = route('explore.index', ['locale' => app()->getLocale()]);
@endphp
<div class="hc-source">
    <select class="hc-source-select" data-sources wire:key="sources-{{ $source }}" aria-label="{{ __('explore.dataset') }}" x-data
            x-on:change="const to = $el.selectedOptions[0].dataset.href; if (to) window.location.assign(to); else $wire.set('source', $el.value)">
        <optgroup label="{{ __('data.all.main') }}">
            @foreach($datasets as $key => $label)
                <option value="{{ $key }}" @selected($source === $key) @if($links) data-href="{{ $address }}?ds={{ $key }}" @endif>{{ $label }}</option>
            @endforeach
            {{-- X5.6: any mix of the sources, or all of them, in one file. --}}
            <option value="all" @selected($source === 'all') data-source="all" data-href="{{ $address }}?ds=all">{{ __('data.all.title') }}</option>
        </optgroup>
        @if($searchSources !== [])
            {{-- X4 W2b part 2: the desktop's search types as further sources, grouped as on the Search page. --}}
            <option value="" disabled>{{ __('data.more_sources') }}</option>
            @foreach($searchSources as $group => $items)
                <optgroup label="{{ __('search.groups.'.$group) }}">
                    @foreach($items as $key => $label)
                        <option value="{{ $key }}" @selected($source === $key) @if($links) data-href="{{ $address }}?ds={{ $key }}" @endif>{{ $label }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        @endif
    </select>
</div>
