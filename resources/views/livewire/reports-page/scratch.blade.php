{{-- "Start from scratch": about what, a list or numbers, divided by what. In an open report the numbers become its next result. --}}
<form class="rpt-scratch" wire:submit="startScratch">
    <label class="rpt-f"><span>{{ __('reports_page.scratch_about') }}</span>
        <select class="hc-select" wire:model.live="scratchSource">
            @foreach($scratch['sources'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
        </select>
    </label>
    <fieldset class="rpt-f"><legend>{{ __('reports_page.scratch_show') }}</legend>
        <span class="rpt-two">
            @foreach(['list', 'numbers'] as $show)
                <label><input type="radio" name="rpt-show" value="{{ $show }}" wire:model.live="scratchShow"><span>{{ __('reports_page.scratch_'.$show) }}</span></label>
            @endforeach
        </span>
    </fieldset>
    @if($scratchShow === 'numbers' && $scratch['fields'] !== [])
        <label class="rpt-f" wire:key="by-{{ $scratchSource }}"><span>{{ __('reports_page.scratch_by') }}</span>
            <select class="hc-select" wire:model="scratchBy">
                @foreach($scratch['fields'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
        </label>
    @endif
    <button type="submit" class="hc-l-btn" wire:loading.attr="disabled" wire:target="startScratch,scratchSource">{{ $open && $scratchShow === 'numbers' ? __('reports_page.scratch_add') : __('reports_page.scratch_go') }}</button>
</form>
