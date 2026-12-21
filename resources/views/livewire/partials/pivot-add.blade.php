{{--
    M1 «تحليل»: the "+" of one box of the field panel, a searchable list of what the box may take. $box: rows | columns | values | filters;
    $items: key => label (values: "type:<count>" or "field:<field>": a number is summed, any other field counts its recorded rows; filters: a field whose editor opens in the filters drawer).
--}}
<div class="hc-filter-add hc-pivot-add" x-data="{ open: false, q: '' }" @click.outside="open = false" @keydown.escape.stop="open = false">
    <button type="button" class="hc-chip" @click="open = ! open; if (open) $nextTick(() => $refs.find?.focus())" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="menu"
            aria-label="{{ __('pivot.add_to', ['box' => __('pivot.'.$box)]) }}" title="{{ __('pivot.add_to', ['box' => __('pivot.'.$box)]) }}" data-add="{{ $box }}">
        <x-hc.icon name="plus" :size="14"/>{{ __('pivot.add') }}
    </button>
    <div class="hc-dropdown hc-filter-menu hc-pivot-menu" x-show="open" x-cloak role="menu" aria-label="{{ __('pivot.add_to', ['box' => __('pivot.'.$box)]) }}">
        @if(count($items) > 6)
            <input type="search" class="hc-input" x-ref="find" x-model="q" placeholder="{{ __('pivot.find_field') }}" aria-label="{{ __('pivot.find_field') }}" autocomplete="off">
        @endif
        @forelse($items as $key => $label)
            @php
                $key = (string) $key;
                $js = \Illuminate\Support\Js::from($key);
                $action = match (true) {
                    $box === 'filters' => "window.dispatchEvent(new CustomEvent('hc-open-filters')); \$wire.openFilter({$js})",
                    $box === 'values' && str_starts_with($key, 'type:') => '$wire.addValue('.\Illuminate\Support\Js::from(substr($key, 5)).')',
                    $box === 'values' => "\$wire.addValue('', ".\Illuminate\Support\Js::from(substr($key, 6)).')',
                    default => '$wire.addField('.\Illuminate\Support\Js::from($box).", {$js})",
                };
            @endphp
            <button type="button" role="menuitem" wire:key="pv-add-{{ $box }}-{{ $key }}" data-label="{{ mb_strtolower($label) }}" x-show="q === '' || $el.dataset.label.includes(q.toLowerCase())"
                    @click="open = false; {{ $action }}">{{ $label }}</button>
        @empty
            <p class="hc-hint">{{ __('pivot.nothing_to_add') }}</p>
        @endforelse
    </div>
</div>
