{{--
    The source of the search page as its title (X6.1; it was a row of tabs and a second list): the main sources and "All data" (X5.6)
    first, then "More details" (the search types) in their groups. $source is the current key ('all' for "All data"). "All data" is a page
    of its own, and there ($links) every choice is a link back to the search page: those options carry their address in data-href.
    Every source says in one line what one row is: as the option's title and, for the open source, under the switch. A source a main one
    now covers (DatasetRegistry::UNLISTED) is listed only while an old address opens it, with a pointer to the main source ($coveredBy).
--}}
@php
    $links = $links ?? false;
    $coveredBy = $coveredBy ?? null;
    $address = route('explore.index', ['locale' => app()->getLocale()]);
    $describe = fn (string $key) => \App\Support\Datasets\DatasetRegistry::find($key)?->description() ?? '';
    $current = $source === 'all' ? '' : $describe($source);
@endphp
<div class="hc-source">
    <select class="hc-source-select" data-sources wire:key="sources-{{ $source }}" aria-label="{{ __('explore.dataset') }}" x-data
            @if($current !== '') aria-describedby="hc-source-desc" @endif
            x-on:change="const to = $el.selectedOptions[0].dataset.href; if (to) window.location.assign(to); else $wire.setSource($el.value)">
        <optgroup label="{{ __('data.all.main') }}">
            @foreach($datasets as $key => $label)
                <option value="{{ $key }}" title="{{ $describe($key) }}" @selected($source === $key) @if($links) data-href="{{ $address }}?ds={{ $key }}" @endif>{{ $label }}</option>
            @endforeach
            @unless($summary ?? false){{-- X6.4: "All data" is a download of the data page, not something to count. --}}
            {{-- X5.6: any mix of the sources, or all of them, in one file. --}}
            <option value="all" title="{{ __('data.source_desc.all') }}" @selected($source === 'all') data-source="all" data-href="{{ $address }}?ds=all">{{ __('data.all.title') }}</option>
            @endunless
        </optgroup>
        @if(($pages ?? []) !== [])
            {{-- X17.2: the lists that are pages of their own (families, purchases). --}}
            <optgroup label="{{ __('lists.want_more') }}">
                @foreach($pages as $page)<option value="" data-href="{{ $page['href'] }}">{{ $page['label'] }}</option>@endforeach
            </optgroup>
        @endif
        @if($searchSources !== [])
            {{-- X4 W2b part 2: the desktop's search types as further sources, grouped as on the Search page. --}}
            <option value="" disabled>{{ __('data.more_sources') }}</option>
            @foreach($searchSources as $group => $items)
                <optgroup label="{{ __('data.source_groups.'.$group) }}">
                    @foreach($items as $key => $label)
                        <option value="{{ $key }}" title="{{ $describe($key) }}" @selected($source === $key) @if($links) data-href="{{ $address }}?ds={{ $key }}" @endif>{{ $label }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        @endif
    </select>
    @if($current !== '')
        <p class="hc-hint hc-source-desc" id="hc-source-desc" data-source-desc>{{ $current }}</p>
    @endif
    @if($coveredBy !== null)
        <p class="hc-hint hc-source-note" data-source-covered>
            {{ __('data.source_covered', ['source' => \App\Support\Datasets\DatasetRegistry::find($coveredBy)->label()]) }}
            <a href="{{ $address }}?ds={{ $coveredBy }}">{{ __('data.source_covered_link', ['source' => \App\Support\Datasets\DatasetRegistry::find($coveredBy)->label()]) }}</a>
        </p>
    @endif
</div>
