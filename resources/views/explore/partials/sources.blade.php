{{--
    The source switch of the search page: the main sources, the search types in one grouped picker, and "All data" (X5.6), which is a
    page of its own. $source is the current key ('all' for "All data"); there ($links) every choice is a link back to the search page.
--}}
@php
    $links = $links ?? false;
    $address = route('explore.index', ['locale' => app()->getLocale()]);
    $icons = ['projects' => 'folder', 'people' => 'users', 'installments' => 'coins', 'family_members' => 'home-heart'];
@endphp
<div class="hc-ws-sources" role="radiogroup" aria-label="{{ __('explore.dataset') }}">
    @foreach($datasets as $key => $label)
        @if($links)
            <a role="radio" class="hc-ws-source" aria-checked="false" href="{{ $address }}?ds={{ $key }}" wire:key="src-{{ $key }}">
                <x-hc.icon :name="$icons[$key] ?? 'table'" :size="17"/>{{ $label }}
            </a>
        @else
            <button type="button" role="radio" class="hc-ws-source" aria-checked="{{ $source === $key ? 'true' : 'false' }}" wire:click="$set('source', '{{ $key }}')" wire:key="src-{{ $key }}">
                <x-hc.icon :name="$icons[$key] ?? 'table'" :size="17"/>{{ $label }}
            </button>
        @endif
    @endforeach
    @if($searchSources !== [])
        {{-- X4 W2b part 2: the desktop's search types as further sources, grouped as on the Search page. --}}
        <label @class(['hc-ws-more', 'is-current' => $inSearch])>
            <x-hc.icon name="layers" :size="17"/>
            <select @if($links) x-data x-on:change="window.location.assign(@js($address) + '?ds=' + encodeURIComponent($event.target.value))" @else wire:change="$set('source', $event.target.value)" @endif aria-label="{{ __('data.more_sources') }}">
                <option value="" @selected(! $inSearch) disabled>{{ __('data.more_sources') }}</option>
                @foreach($searchSources as $group => $items)
                    <optgroup label="{{ __('search.groups.'.$group) }}">
                        @foreach($items as $key => $label)
                            <option value="{{ $key }}" @selected($source === $key)>{{ $label }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </label>
    @endif
    {{-- X5.6: any mix of the sources, or all of them, in one file. --}}
    <a role="radio" class="hc-ws-source" aria-checked="{{ $source === 'all' ? 'true' : 'false' }}" href="{{ $address }}?ds=all" wire:key="src-all" data-source="all">
        <x-hc.icon name="download" :size="17"/>{{ __('data.all.title') }}
    </a>
</div>
