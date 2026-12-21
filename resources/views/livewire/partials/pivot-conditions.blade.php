{{--
    W1 «تحليل»: conditions with AND / OR under the filters (the engine's "where"). Groups of conditions; inside a group "all" or "any" of its
    conditions must hold, and the groups are joined the same way. A condition tests one field with every operator the field allows (one of /
    not one of, between, more than, less than, recorded, not recorded) or whether a record has related records ("has a loan"). A condition
    still waiting for its value is shown but not applied. $conditions, $conditionFields (label, type, ops), $conditionRelations, $fieldOptions.
--}}
@php
    $subjectMenu = function () use ($conditionFields, $conditionRelations) {
        $out = '<option value="">'.e(__('pivot.condition_pick')).'</option><optgroup label="'.e(__('pivot.condition_fields')).'">';
        foreach ($conditionFields as $key => $f) {
            $out .= '<option value="'.e($key).'">'.e($f['label']).'</option>';
        }
        $out .= '</optgroup>';
        if ($conditionRelations !== []) {
            $out .= '<optgroup label="'.e(__('pivot.condition_related')).'">';
            foreach ($conditionRelations as $key => $label) {
                $out .= '<option value="@'.e($key).'">'.e($label).'</option>';
            }
            $out .= '</optgroup>';
        }

        return $out;
    };
    $groups = $conditions['groups'] ?? [];
@endphp
<div class="hc-pivot-conds" data-conditions>
    <p class="hc-pivot-conds-title"><strong>{{ __('pivot.conditions') }}</strong> <span class="hc-hint">{{ __('pivot.conditions_hint') }}</span></p>
    @if(count($groups) > 1)
        <label class="hc-pivot-inline">
            <span>{{ __('pivot.groups_join') }}</span>
            <select class="hc-select hc-pivot-mini" x-data x-on:change="$wire.setConditionJoin(-1, $el.value)">
                <option value="and" @selected($conditions['join'] === 'and')>{{ __('pivot.join_and') }}</option>
                <option value="or" @selected($conditions['join'] === 'or')>{{ __('pivot.join_or') }}</option>
            </select>
        </label>
    @endif
    @foreach($groups as $g => $group)
        <fieldset class="hc-pivot-cgroup" wire:key="pv-cg-{{ $g }}">
            <legend>
                @if(count($group['items']) > 1)
                    <select class="hc-select hc-pivot-mini" aria-label="{{ __('pivot.group_join', ['n' => $g + 1]) }}" x-data x-on:change="$wire.setConditionJoin({{ $g }}, $el.value)">
                        <option value="and" @selected($group['join'] === 'and')>{{ __('pivot.items_and') }}</option>
                        <option value="or" @selected($group['join'] === 'or')>{{ __('pivot.items_or') }}</option>
                    </select>
                @else
                    {{ __('pivot.group_n', ['n' => $g + 1]) }}
                @endif
            </legend>
            @foreach($group['items'] as $i => $item)
                @php
                    $relation = str_starts_with($item['subject'], '@');
                    $label = $relation ? ($conditionRelations[substr($item['subject'], 1)] ?? $item['subject']) : ($conditionFields[$item['subject']]['label'] ?? $item['subject']);
                    $ops = $relation ? \App\Support\Datasets\Conditions::RELATION_OPS : ($conditionFields[$item['subject']]['ops'] ?? []);
                    $type = $relation ? null : ($conditionFields[$item['subject']]['type'] ?? null);
                    $options = $fieldOptions[$item['subject']] ?? [];
                @endphp
                <div class="hc-pivot-cond" wire:key="pv-c-{{ $g }}-{{ $i }}-{{ $item['subject'] }}">
                    <div class="hc-pivot-inline">
                        <strong class="hc-pivot-name">{{ $label }}</strong>
                        <select class="hc-select hc-pivot-mini" aria-label="{{ __('pivot.condition_op', ['field' => $label]) }}" x-data x-on:change="$wire.setConditionOp({{ $g }}, {{ $i }}, $el.value)">
                            @foreach($ops as $op)<option value="{{ $op }}" @selected($item['op'] === $op)>{{ __('pivot.op_'.$op) }}</option>@endforeach
                        </select>
                        <button type="button" class="hc-pivot-x" wire:click="removeCondition({{ $g }}, {{ $i }})" aria-label="{{ __('pivot.remove', ['field' => $label]) }}" title="{{ __('pivot.remove', ['field' => $label]) }}"><x-hc.icon name="x" :size="14"/></button>
                    </div>
                    @if(in_array($item['op'], ['in', 'not_in'], true) && $options !== [])
                        <div class="hc-pivot-checks" role="group" aria-label="{{ $label }}">
                            @foreach($options as $value => $text)
                                <label wire:key="pv-cv-{{ $g }}-{{ $i }}-{{ $value }}"><input type="checkbox" @checked(in_array((string) $value, $item['values'], true)) wire:click="toggleConditionValue({{ $g }}, {{ $i }}, {{ \Illuminate\Support\Js::from((string) $value) }})"> {{ $text }}</label>
                            @endforeach
                        </div>
                    @elseif(in_array($item['op'], ['between', 'gt', 'lt'], true))
                        @php $input = $type === 'date' ? 'date' : 'number'; @endphp
                        <div class="hc-pivot-inline" x-data x-on:change="$wire.setConditionRange({{ $g }}, {{ $i }}, $refs.from.value, $refs.to ? $refs.to.value : '')">
                            <input type="{{ $input }}" class="hc-input hc-pivot-mini" x-ref="from" value="{{ $item['from'] }}" step="any" aria-label="{{ $item['op'] === 'between' ? __('pivot.from') : $label }}" placeholder="{{ $item['op'] === 'between' ? __('pivot.from') : '' }}">
                            @if($item['op'] === 'between')
                                <input type="{{ $input }}" class="hc-input hc-pivot-mini" x-ref="to" value="{{ $item['to'] }}" step="any" aria-label="{{ __('pivot.to') }}" placeholder="{{ __('pivot.to') }}">
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
            @if(count($group['items']) < \App\Support\Datasets\Conditions::MAX_ITEMS)
                <select class="hc-select hc-pivot-mini" aria-label="{{ __('pivot.condition_add') }}" x-data x-on:change="if ($el.value) { $wire.addCondition({{ $g }}, $el.value); $el.value = ''; }">{!! $subjectMenu() !!}</select>
            @endif
        </fieldset>
    @endforeach
    @if(count($groups) < \App\Support\Datasets\Conditions::MAX_GROUPS)
        <label class="hc-pivot-inline">
            <span class="hc-label">{{ $groups === [] ? __('pivot.condition_first') : __('pivot.condition_group_add') }}</span>
            <select class="hc-select hc-pivot-mini" x-data x-on:change="if ($el.value) { $wire.addConditionGroup($el.value); $el.value = ''; }" data-condition-group>{!! $subjectMenu() !!}</select>
        </label>
    @endif
</div>
