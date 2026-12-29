{{--
    W1 «تحليل», and the records (X16): the one builder of conditions with AND / OR (App\Livewire\Concerns\HasConditions; the engine's "where").
    Groups of conditions; inside a group "all" or "any" of its conditions must hold, and the groups are joined the same way. A condition tests
    one field, or related records ("has a loss", of which kinds) and, on a project, whose they are: the applicant or a partner, or a member of
    their family. A condition still waiting for its value is shown but not applied. $builder: conditionBuilder().
--}}
@php
    $conditions = $builder['draft'];
    $subjectMenu = '<option value="">'.e(__('pivot.condition_pick')).'</option>';
    foreach ($builder['menu'] as $menuGroup => $items) {
        $subjectMenu .= '<optgroup label="'.e(__('pivot.condition_group_'.$menuGroup)).'">';
        foreach ($items as $key => $label) {
            $subjectMenu .= '<option value="'.e($key).'">'.e($label).'</option>';
        }
        $subjectMenu .= '</optgroup>';
    }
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
                    $subject = $builder['subjects'][$item['subject']] ?? ['label' => $item['subject'], 'type' => null, 'ops' => [], 'options' => [], 'who' => false, 'optional' => false];
                    $label = $subject['label'];
                    $relation = str_starts_with($item['subject'], '@');
                    $range = $relation ? $subject['type'] === 'number' : in_array($item['op'], ['between', 'gt', 'lt'], true);
                    $two = $relation || $item['op'] === 'between';
                @endphp
                <div class="hc-pivot-cond" wire:key="pv-c-{{ $g }}-{{ $i }}-{{ $item['subject'] }}">
                    <div class="hc-pivot-inline">
                        <strong class="hc-pivot-name">{{ $label }}</strong>
                        <button type="button" class="hc-pivot-x" wire:click="removeCondition({{ $g }}, {{ $i }})" aria-label="{{ __('pivot.remove', ['field' => $label]) }}" title="{{ __('pivot.remove', ['field' => $label]) }}"><x-hc.icon name="x" :size="14"/></button>
                        <select class="hc-select hc-pivot-mini" aria-label="{{ __('pivot.condition_op', ['field' => $label]) }}" x-data x-on:change="$wire.setConditionOp({{ $g }}, {{ $i }}, $el.value)">
                            @foreach($subject['ops'] as $op => $text)<option value="{{ $op }}" @selected($item['op'] === $op)>{{ $text }}</option>@endforeach
                        </select>
                    </div>
                    @if($subject['who'])
                        <select class="hc-select hc-pivot-mini" aria-label="{{ __('pivot.who', ['field' => $label]) }}" x-data x-on:change="$wire.setConditionWho({{ $g }}, {{ $i }}, $el.value)" data-condition-who>
                            @foreach(\App\Support\Datasets\Conditions::WHO as $who)<option value="{{ $who }}" @selected(($item['who'] ?? 'applicant') === $who)>{{ __('pivot.who_'.$who) }}</option>@endforeach
                        </select>
                    @endif
                    @if($range)
                        @php $input = $subject['type'] === 'date' ? 'date' : 'number'; @endphp
                        <div class="hc-pivot-inline" x-data x-on:change="$wire.setConditionRange({{ $g }}, {{ $i }}, $refs.from.value, $refs.to ? $refs.to.value : '')">
                            <input type="{{ $input }}" class="hc-input hc-pivot-mini" x-ref="from" value="{{ $item['from'] }}" step="any" aria-label="{{ $two ? __('pivot.from') : $label }}" placeholder="{{ $two ? __('pivot.from') : '' }}">
                            @if($two)
                                <input type="{{ $input }}" class="hc-input hc-pivot-mini" x-ref="to" value="{{ $item['to'] }}" step="any" aria-label="{{ __('pivot.to') }}" placeholder="{{ __('pivot.to') }}">
                            @endif
                        </div>
                        @if($two && $input === 'date')
                            <div class="hc-pivot-inline hc-pivot-periods" role="group" aria-label="{{ __('hc.filter_presets') }}">
                                @foreach(\App\Support\Datasets\QuerySpec::DATE_PRESETS as $period)
                                    @php([$first, $last] = \App\Support\Datasets\QuerySpec::presetRange($period))
                                    <button type="button" class="hc-chip" wire:click="setConditionRange({{ $g }}, {{ $i }}, '{{ $first }}', '{{ $last }}')" aria-pressed="{{ $item['from'] === $first && $item['to'] === $last ? 'true' : 'false' }}" data-period="{{ $period }}">{{ __('hc.filter_preset_'.$period) }}</button>
                                @endforeach
                            </div>
                        @endif
                    @elseif($subject['options'] !== [] && ($relation || in_array($item['op'], ['in', 'not_in'], true)))
                        @if($subject['optional'])<p class="hc-hint">{{ __('pivot.values_optional') }}</p>@endif
                        <div class="hc-pivot-checks" role="group" aria-label="{{ $label }}">
                            @foreach($subject['options'] as $value => $text)
                                <label wire:key="pv-cv-{{ $g }}-{{ $i }}-{{ $value }}"><input type="checkbox" @checked(in_array((string) $value, $item['values'], true)) wire:click="toggleConditionValue({{ $g }}, {{ $i }}, {{ \Illuminate\Support\Js::from((string) $value) }})"> {{ $text }}</label>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
            @if(count($group['items']) < \App\Support\Datasets\Conditions::MAX_ITEMS)
                <select class="hc-select hc-pivot-mini" aria-label="{{ __('pivot.condition_add') }}" x-data x-on:change="if ($el.value) { $wire.addCondition({{ $g }}, $el.value); $el.value = ''; }">{!! $subjectMenu !!}</select>
            @endif
        </fieldset>
    @endforeach
    @if(count($groups) < \App\Support\Datasets\Conditions::MAX_GROUPS)
        <label class="hc-pivot-inline">
            <span class="hc-label">{{ $groups === [] ? __('pivot.condition_first') : __('pivot.condition_group_add') }}</span>
            <select class="hc-select hc-pivot-mini" x-data x-on:change="if ($el.value) { $wire.addConditionGroup($el.value); $el.value = ''; }" data-condition-group>{!! $subjectMenu !!}</select>
        </label>
    @endif
</div>
