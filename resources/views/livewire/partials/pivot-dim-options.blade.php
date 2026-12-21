{{--
    W1 «تحليل»: how one row or the column field groups its values, under its chip. $box: rows | columns; $index; $dim: the panel's item
    (field, grain, groups?, bands?, empty?); $meta: the field's entry of dims (date, bands, options); $options: value => label of an option field.
      - a number or money field: its ranges, typed as their limits ("18, 30, 60" = under 18, 18 to under 30, 30 to under 60, 60 and over);
      - an option field: named groups of its values ("New" = new + approved); values in no group stay as they are;
      - every field: whether the rows where it is not recorded are shown.
--}}
@php
    $uid = $box.'-'.$index.'-'.$dim['field'];
    $grouped = \App\Services\Reports\Builder\ReportItemEditor::groupOf($dim['groups'] ?? []);
    $summary = match (true) {
        isset($dim['bands']) => __('pivot.ranges_summary', ['count' => count($dim['bands'])]),
        ! empty($dim['groups']) => __('pivot.groups_summary', ['count' => count($dim['groups'])]),
        default => __('pivot.grouping'),
    };
@endphp
<details class="hc-pivot-opts" wire:key="pv-opts-{{ $uid }}" @if(isset($dim['bands'])) open @endif>
    <summary>{{ $summary }}@if(($dim['empty'] ?? null) === 'exclude') · {{ __('pivot.empty_hidden') }}@endif</summary>
    @if(isset($dim['bands']))
        <label class="hc-field">
            <span class="hc-label">{{ __('pivot.ranges') }}</span>
            <input type="text" class="hc-input" inputmode="decimal" dir="ltr" value="{{ implode(', ', \App\Livewire\PivotWorkbench::bandBreaks($dim['bands'])) }}"
                   x-data x-on:change="$wire.setBands({{ \Illuminate\Support\Js::from($box) }}, {{ $index }}, $el.value)" data-bands="{{ $dim['field'] }}"
                   aria-describedby="pv-bands-hint-{{ $uid }}">
            <span class="hc-hint" id="pv-bands-hint-{{ $uid }}">{{ __('pivot.ranges_hint') }}</span>
        </label>
    @elseif($meta['options'] && $options !== [])
        @if(! empty($dim['groups']))
            <ul class="hc-pivot-groups">
                @foreach($dim['groups'] as $g => $group)
                    <li wire:key="pv-group-{{ $uid }}-{{ $g }}">
                        <span><strong>{{ $group['label'] }}</strong>: {{ implode('، ', array_map(fn ($v) => $options[(string) $v] ?? $v, $group['values'])) }}</span>
                        <button type="button" class="hc-pivot-x" wire:click="removeGroup({{ \Illuminate\Support\Js::from($box) }}, {{ $index }}, {{ $g }})"
                                aria-label="{{ __('pivot.remove', ['field' => $group['label']]) }}" title="{{ __('pivot.remove', ['field' => $group['label']]) }}"><x-hc.icon name="x" :size="14"/></button>
                    </li>
                @endforeach
            </ul>
        @endif
        <div class="hc-pivot-newgroup" x-data="{ label: '', picked: [] }">
            <span class="hc-label">{{ __('pivot.new_group') }}</span>
            <div class="hc-pivot-checks" role="group" aria-label="{{ __('pivot.group_values') }}">
                @foreach($options as $value => $text)
                    <label><input type="checkbox" value="{{ $value }}" x-model="picked"> {{ $text }}@if(isset($grouped[(string) $value])) <small class="hc-hint">({{ $dim['groups'][$grouped[(string) $value]]['label'] }})</small>@endif</label>
                @endforeach
            </div>
            <div class="hc-pivot-inline">
                <input type="text" class="hc-input" x-model="label" maxlength="{{ \App\Support\Datasets\ReportSpec::MAX_LABEL }}" placeholder="{{ __('pivot.group_name') }}" aria-label="{{ __('pivot.group_name') }}">
                <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" :disabled="label.trim() === '' || picked.length === 0"
                        x-on:click="$wire.addGroup({{ \Illuminate\Support\Js::from($box) }}, {{ $index }}, label, picked); label = ''; picked = []">{{ __('pivot.add_group') }}</button>
            </div>
        </div>
    @endif
    <label class="hc-pivot-check"><input type="checkbox" @checked(($dim['empty'] ?? null) === 'exclude') wire:click="toggleEmpty({{ \Illuminate\Support\Js::from($box) }}, {{ $index }})"> {{ __('pivot.hide_empty') }}</label>
</details>
