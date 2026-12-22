{{-- X5.7: a condition tree of the editor (ReportItemEditor::treeDraft()): groups joined by AND / OR, conditions inside a group joined by AND / OR.
     $path: where the tree sits in the draft; $tree: the tree; $opts: the choices of its source (conditionFields, relations). --}}
@php($fields = $opts['conditionFields'] ?? [])
@php($relations = $opts['relations'] ?? [])
@php($groups = $tree['groups'] ?? [])
@php($id = 'rp-c-'.str_replace('.', '-', $path))
<div class="rp-conds" role="group" aria-label="{{ __('reports_page.conditions') }}">
    @if(count($groups) > 1)
        <label class="rp-inline" for="{{ $id }}-join">
            <span>{{ __('reports_page.groups_join') }}</span>
            <select id="{{ $id }}-join" class="hc-select" wire:model.live="draft.{{ $path }}.join">
                <option value="and">{{ __('reports_page.join_all_groups') }}</option>
                <option value="or">{{ __('reports_page.join_any_groups') }}</option>
            </select>
        </label>
    @endif
    @foreach($groups as $g => $group)
        @if($g > 0)<p class="rp-joinword">{{ ($tree['join'] ?? 'and') === 'or' ? __('reports_page.or') : __('reports_page.and') }}</p>@endif
        <div class="rp-cgroup" wire:key="{{ $id }}-g{{ $g }}">
            @if(count($group['items']) > 1)
                <label class="sr-only" for="{{ $id }}-g{{ $g }}-join">{{ __('reports_page.group_join') }}</label>
                <select id="{{ $id }}-g{{ $g }}-join" class="hc-select" wire:model.live="draft.{{ $path }}.groups.{{ $g }}.join">
                    <option value="and">{{ __('reports_page.join_all') }}</option>
                    <option value="or">{{ __('reports_page.join_any') }}</option>
                </select>
            @endif
            @foreach($group['items'] as $i => $c)
                @php($base = "draft.{$path}.groups.{$g}.items.{$i}")
                @php($cid = "{$id}-g{$g}-i{$i}")
                @php($isRelation = str_starts_with((string) $c['subject'], '@'))
                @php($field = $isRelation ? null : ($fields[$c['subject']] ?? null))
                @if($i > 0)<p class="rp-joinword">{{ ($group['join'] ?? 'and') === 'or' ? __('reports_page.or') : __('reports_page.and') }}</p>@endif
                <div class="rp-cond" wire:key="{{ $cid }}">
                    <div class="rp-cond-head">
                        <label class="sr-only" for="{{ $cid }}-s">{{ __('reports_page.condition_subject') }}</label>
                        <select id="{{ $cid }}-s" class="hc-select" wire:model.live="{{ $base }}.subject">
                            <option value="">{{ __('reports_page.condition_choose') }}</option>
                            <optgroup label="{{ __('reports_page.condition_fields') }}">
                                @foreach($fields as $key => $f)<option value="{{ $key }}">{{ $f['label'] }}</option>@endforeach
                            </optgroup>
                            @if($relations !== [])
                                <optgroup label="{{ __('reports_page.condition_relations') }}">
                                    @foreach($relations as $key => $label)<option value="{{ '@'.$key }}">{{ __('reports_page.relation_option', ['relation' => $label]) }}</option>@endforeach
                                </optgroup>
                            @endif
                        </select>
                        <button type="button" class="rp-mini" wire:click="removeCondition('{{ $path }}', {{ $g }}, {{ $i }})" aria-label="{{ __('reports_page.remove_condition') }}" title="{{ __('reports_page.remove_condition') }}">✕</button>
                    </div>
                    @if($isRelation)
                        @php($relation = $relations[substr($c['subject'], 1)] ?? substr($c['subject'], 1))
                        <label class="sr-only" for="{{ $cid }}-o">{{ __('reports_page.condition_op') }}</label>
                        <select id="{{ $cid }}-o" class="hc-select" wire:model.live="{{ $base }}.op">
                            <option value="has">{{ __('reports_page.op_has', ['relation' => $relation]) }}</option>
                            <option value="has_not">{{ __('reports_page.op_has_not', ['relation' => $relation]) }}</option>
                        </select>
                        @php($choices = isset($relations[substr($c['subject'], 1)]) ? $opts['relationChoices'](substr($c['subject'], 1)) : ['type' => null, 'who' => false, 'required' => false])
                        @if($choices['who'])
                            <label class="sr-only" for="{{ $cid }}-w">{{ __('pivot.who', ['field' => $relation]) }}</label>
                            <select id="{{ $cid }}-w" class="hc-select" wire:model.live="{{ $base }}.who">
                                <option value="">{{ __('pivot.who_applicant') }}</option>
                                <option value="family">{{ __('pivot.who_family') }}</option>
                            </select>
                        @endif
                        @if($choices['type'] === 'options')
                            @if(! $choices['required'])<p class="hc-hint">{{ __('pivot.values_optional') }}</p>@endif
                            <div class="rp-values" role="group" aria-label="{{ __('reports_page.condition_values') }}">
                                @foreach($choices['options'] as $value => $label)
                                    <label class="rp-check" wire:key="{{ $cid }}-v{{ $loop->index }}"><input type="checkbox" class="hc-check" value="{{ $value }}" wire:model="{{ $base }}.values">{{ $label }}</label>
                                @endforeach
                            </div>
                        @elseif($choices['type'] === 'number')
                            <div class="rp-range">
                                <input type="text" class="hc-input" dir="ltr" inputmode="decimal" maxlength="20" wire:model="{{ $base }}.from" aria-label="{{ __('reports_page.condition_from') }}" placeholder="{{ __('reports_page.condition_from') }}">
                                <input type="text" class="hc-input" dir="ltr" inputmode="decimal" maxlength="20" wire:model="{{ $base }}.to" aria-label="{{ __('reports_page.condition_to') }}" placeholder="{{ __('reports_page.condition_to') }}">
                            </div>
                        @endif
                    @elseif($field !== null)
                        @php($ops = in_array($c['op'], $field['ops'], true) || $c['op'] === '' ? $field['ops'] : [...$field['ops'], $c['op']])
                        <label class="sr-only" for="{{ $cid }}-o">{{ __('reports_page.condition_op') }}</label>
                        <select id="{{ $cid }}-o" class="hc-select" wire:model.live="{{ $base }}.op">
                            @foreach($ops as $op)<option value="{{ $op }}">{{ __('reports_page.op_'.$op) }}</option>@endforeach
                        </select>
                        @if(in_array($c['op'], ['in', 'not_in'], true))
                            @if($field['options'] !== [])
                                <div class="rp-values" role="group" aria-label="{{ __('reports_page.condition_values') }}">
                                    @foreach($field['options'] as $value => $label)
                                        <label class="rp-check" wire:key="{{ $cid }}-v{{ $loop->index }}"><input type="checkbox" class="hc-check" value="{{ $value }}" wire:model="{{ $base }}.values">{{ $label }}</label>
                                    @endforeach
                                </div>
                            @else
                                <p class="hc-hint">{{ implode(', ', $c['values']) }}</p>
                            @endif
                        @elseif(in_array($c['op'], ['between', 'gt', 'lt'], true))
                            @php($date = $field['type'] === 'date')
                            <div class="rp-range">
                                <label class="sr-only" for="{{ $cid }}-f">{{ $c['op'] === 'between' ? __('reports_page.condition_from') : __('reports_page.condition_value') }}</label>
                                <input id="{{ $cid }}-f" type="text" class="hc-input" dir="ltr" inputmode="{{ $date ? 'text' : 'decimal' }}" maxlength="20" wire:model="{{ $base }}.from"
                                    placeholder="{{ $c['op'] === 'between' ? __('reports_page.condition_from') : __('reports_page.condition_value') }}">
                                @if($c['op'] === 'between')
                                    <label class="sr-only" for="{{ $cid }}-t">{{ __('reports_page.condition_to') }}</label>
                                    <input id="{{ $cid }}-t" type="text" class="hc-input" dir="ltr" inputmode="{{ $date ? 'text' : 'decimal' }}" maxlength="20" wire:model="{{ $base }}.to" placeholder="{{ __('reports_page.condition_to') }}">
                                @endif
                            </div>
                            @if($date)<p class="hc-hint">{{ __('reports_page.condition_date_hint') }}</p>@endif
                        @endif
                    @endif
                </div>
            @endforeach
            <div><x-hc.button variant="ghost" size="sm" icon="plus" wire:click="addCondition('{{ $path }}', {{ $g }})">{{ __('reports_page.add_condition') }}</x-hc.button></div>
        </div>
    @endforeach
    <div><x-hc.button variant="ghost" size="sm" icon="plus" wire:click="addCondition('{{ $path }}')">{{ $groups === [] ? __('reports_page.add_condition') : __('reports_page.add_condition_group') }}</x-hc.button></div>
</div>
