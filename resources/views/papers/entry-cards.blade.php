{{-- One entry form per paper (deeds, sale contracts): $cards = [key, title, note, action, fields, links]; each field is [value, hint, kind]. --}}
@php
    $E = fn ($key, $with = []) => __('paper_entry.'.$key, $with);
    $inputTypes = ['date' => 'date', 'month' => 'month', 'time' => 'time'];
    $numbers = ['money', 'rate', 'months', 'year'];
    $sent = old('_form');
    $first = $errors->any() && collect($cards)->contains('key', $sent) ? $sent : ($cards[0]['key'] ?? '');
    // A suggested contract that was never saved has nothing stored yet.
    $steps = array_map(function ($card) use ($errors, $sent) {
        $filled = $card['note'] ? 0 : count(array_filter($card['fields'], fn ($f) => $f['value'] !== ''));

        return ['key' => $card['key'], 'anchor' => 'paper-'.$card['key'], 'title' => $card['title'], 'filled' => $filled, 'total' => count($card['fields']),
            'missing' => [], 'errors' => $sent === $card['key'] ? count($errors->all()) : 0];
    }, $cards);
@endphp
<x-papers.entry :title="$title" :project-id="$projectId" :steps="$steps" :note="$intro" :read-only="$canSave ? null : $readOnly">
    @foreach($cards as $card)
        @php
            $key = $card['key'];
            $typed = $sent === $key;
        @endphp
        <form method="POST" action="{{ $card['action'] }}#paper-{{ $key }}" class="fm-with-bar" id="form-{{ $key }}" data-with-section="paper-{{ $key }}" @if($key !== $first) data-closed @endif>
            @csrf
            <input type="hidden" name="_form" value="{{ $key }}">
            <x-form.section id="paper-{{ $key }}" :title="$card['title']" :first="$key === $first">
                @if($card['note'])<p class="fm-note"><x-hc.icon name="info" :size="18"/> {{ $card['note'] }}</p>@endif
                <div class="fm-grid">
                    @foreach($card['fields'] as $name => $field)
                        @php
                            $id = $key.'-'.$name;
                            $current = $typed ? (string) old($name, '') : $field['value'];
                            $kind = $field['kind'];
                            $long = is_int($kind) && $kind >= 500;
                            $size = $long ? 'w' : (is_int($kind) && $kind > 100 ? 'l' : (is_int($kind) && $kind > 40 ? 'm' : 's'));
                            $hint = $field['hint'] !== '' ? $E('if_empty', ['value' => $field['hint']]) : null;
                        @endphp
                        <x-form.field :label="$E('f.'.$name)" :for="$id" :size="$size" :error="$typed ? $errors->first($name) : ''" :hint="$hint" :read="! $canSave" :value="$field['value'] !== '' ? $field['value'] : $hint">
                            @if($long)
                                <textarea class="hc-textarea" id="{{ $id }}" name="{{ $name }}" rows="2" dir="auto">{{ $current }}</textarea>
                            @elseif($kind === 'currency')
                                <select class="hc-select" id="{{ $id }}" name="{{ $name }}">
                                    <option value=""></option>
                                    @foreach(\App\Services\Finance\FinanceService::CURRENCIES as $currency)<option value="{{ $currency }}" @selected($current === $currency)>{{ $currency }}</option>@endforeach
                                </select>
                            @else
                                <input class="hc-input {{ is_int($kind) ? '' : 'num ltr' }}" id="{{ $id }}" name="{{ $name }}" type="{{ $inputTypes[$kind] ?? 'text' }}" @if(in_array($kind, $numbers, true)) inputmode="decimal" @endif value="{{ $current }}">
                            @endif
                        </x-form.field>
                    @endforeach
                </div>
                <p class="fm-inline">
                    @foreach($card['links'] as [$label, $url])<a class="hc-pf-link pp-link" href="{{ $url }}" target="_blank" rel="noopener">{{ $label }}</a>@endforeach
                </p>
            </x-form.section>
            @if($canSave)
                <x-form.bar>
                    <x-hc.button type="submit" icon="check">{{ $E('save') }}</x-hc.button>
                    <button type="submit" name="print" value="1" class="hc-btn hc-btn-secondary">{{ $E('save_print') }}</button>
                </x-form.bar>
            @endif
        </form>
    @endforeach
</x-papers.entry>
