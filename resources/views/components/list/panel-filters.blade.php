{{--
    X17.3.3 the filters of a list on HasVisitListBar in the conditions panel of <x-list.plain> (its `filters` slot): one group per filter, the choices
    ticked with toggleFilterValue (an exclusive filter: one of them), a date range set with setFilterRange. $filters: HasVisitListBar::panelFilters().
--}}
@props(['filters'])
<div class="hc-plain-filters">
    @foreach($filters as $f)
        <fieldset class="hc-filter-editor hc-l-group" wire:key="lf-{{ $f['key'] }}" x-data="{ q: '' }" data-filter="{{ $f['key'] }}">
            <legend class="hc-label">{{ $f['label'] }}</legend>
            @if($f['type'] === 'date')
                <form class="hc-l-range" wire:key="lf-{{ $f['key'] }}-{{ $f['from'] }}-{{ $f['to'] }}" x-on:submit.prevent="$wire.setFilterRange({{ \Illuminate\Support\Js::from($f['key']) }}, $refs.from.value, $refs.to.value)">
                    <label><span>{{ __('lists.from') }}</span><input type="date" class="hc-input" x-ref="from" value="{{ $f['from'] }}"></label>
                    <label><span>{{ __('lists.to') }}</span><input type="date" class="hc-input" x-ref="to" value="{{ $f['to'] }}"></label>
                    <button type="submit" class="hc-l-btn">{{ __('lists.apply') }}</button>
                </form>
            @else
                @if(count($f['options']) > 8)
                    <input type="search" class="hc-input" x-model="q" placeholder="{{ __('hc.filter_find_value') }}" aria-label="{{ __('hc.filter_find_value') }}" autocomplete="off">
                @endif
                <div class="hc-filter-options">
                    @foreach($f['options'] as $o)
                        <label class="hc-filter-option" wire:key="lf-{{ $f['key'] }}-{{ $o['value'] }}-{{ $f['exclusive'] ? (int) $o['selected'] : '' }}" data-label="{{ mb_strtolower($o['label']) }}" x-show="q === '' || $el.dataset.label.includes(q.toLowerCase())">
                            <input type="{{ $f['exclusive'] ? 'radio' : 'checkbox' }}" @if($f['exclusive']) name="lf-{{ $f['key'] }}" @endif @checked($o['selected']) wire:click="toggleFilterValue({{ \Illuminate\Support\Js::from($f['key']) }}, {{ \Illuminate\Support\Js::from($o['value']) }})">
                            <span>{{ $o['label'] }}</span>
                        </label>
                    @endforeach
                </div>
            @endif
        </fieldset>
    @endforeach
</div>
