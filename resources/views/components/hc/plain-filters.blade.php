{{-- X7 T10b: the drawer content of a list without a dataset: one multi-choice group per filter (HasPlainListBar::plainFilterSections()). --}}
@props(['filters'])
<div class="hc-plain-filters">
    @php($group = null)
    @foreach($filters as $filter)
        @if(($filter['group'] ?? null) !== null && $filter['group'] !== $group)
            @php($group = $filter['group'])
            <h3 class="hc-label" style="margin-block:16px 4px">{{ $group }}</h3>
        @endif
        <fieldset class="hc-filter-editor" style="border:0;margin-block-end:12px" wire:key="pf-{{ $filter['key'] }}" x-data="{ q: '' }">
            <legend class="hc-label">{{ $filter['label'] }}</legend>
            @if(count($filter['options']) > 8)
                <input type="search" class="hc-input" x-model="q" placeholder="{{ __('hc.filter_find_value') }}" aria-label="{{ __('hc.filter_find_value') }}" autocomplete="off">
            @endif
            <div class="hc-filter-options">
                @foreach($filter['options'] as $option)
                    <label class="hc-filter-option" wire:key="pf-{{ $filter['key'] }}-{{ $option['value'] }}" data-label="{{ mb_strtolower($option['label']) }}" x-show="q === '' || $el.dataset.label.includes(q.toLowerCase())">
                        <input type="checkbox" @checked($option['selected']) wire:click="togglePick({{ \Illuminate\Support\Js::from($filter['key']) }}, {{ \Illuminate\Support\Js::from($option['value']) }})">
                        <span>{{ $option['label'] }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endforeach
</div>
