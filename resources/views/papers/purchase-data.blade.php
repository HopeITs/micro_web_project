@php
    $locale = app()->getLocale();
    $D = fn ($key) => __('purchase_data.'.$key);
    $suggestHint = ['request' => 'suggest_request', 'quote' => 'suggest_quote', 'return' => 'suggest_return'];
    $widths = ['material' => 34, 'item_name' => 30, 'item_kind' => 18, 'quantity' => 10, 'material_state' => 14, 'unit_price' => 16, 'brand' => 16, 'serial_number' => 16, 'technical_state' => 16, 'notes' => 22];
    $sent = old('_form');
    $first = $errors->any() && isset($specs[$sent]) ? $sent : array_key_first($specs);
    $steps = [];
    foreach ($specs as $form => $spec) {
        $head = count(array_filter($forms[$form]['head'], fn ($v) => (string) $v !== ''));
        $steps[] = ['key' => $form, 'anchor' => 'paper-'.$form, 'title' => $D($form), 'filled' => $head + (($forms[$form]['saved'] ?? false) ? 1 : 0), 'total' => count($spec['head']) + 1,
            'missing' => [], 'errors' => $sent === $form ? count($errors->all()) : 0];
    }
@endphp
<x-papers.entry :title="$D('title')" :project-id="$projectId" :steps="$steps" :note="$D('intro')" :read-only="$canManage ? null : $D('read_only')">
    <x-slot:before>
        {{-- "Is the step done?" stays one line until it is opened; nothing at all when there is none. --}}
        <x-form.fold class="fm-panel fm-ask" x-data x-on:project-progress.window="$el.open = true" :title="__('follow.ask.list')">
            <livewire:step-confirm :project-id="$projectId" :city-id="$cityId" />
        </x-form.fold>
    </x-slot:before>
    @foreach($specs as $form => $spec)
        @php
            $state = $forms[$form];
            // After a refused save only the form that was sent keeps what was typed.
            $typed = $sent === $form;
            $value = fn (string $key, string $stored) => $typed ? (string) old($key, '') : $stored;
            $ticks = $form === 'return' && collect($state['rows'])->contains(fn ($r) => ! empty($r['suggested']));
        @endphp
        <form method="POST" action="{{ route('applications.purchase-data.save', ['locale' => $locale, 'project' => $projectId, 'form' => $form]) }}#paper-{{ $form }}" class="fm-with-bar" id="form-{{ $form }}" data-with-section="paper-{{ $form }}" @if($form !== $first) data-closed @endif>
            @csrf
            <input type="hidden" name="_form" value="{{ $form }}">
            <x-form.section id="paper-{{ $form }}" :title="$D($form)" :first="$form === $first">
                @if($typed && $errors->any())
                    <x-hc.alert type="danger">
                        @foreach($errors->getMessages() as $key => $messages)
                            <span style="display:block">@if(preg_match('/^rows\.(\d+)\.(.+)$/', $key, $m)){{ __('purchase_data.row', ['n' => $m[1] + 1]) }} — {{ $D('f.'.$m[2]) }}: @elseif(isset($spec['head'][$key])){{ $D('f.'.$key) }}: @endif{{ $messages[0] }}</span>
                        @endforeach
                    </x-hc.alert>
                @endif
                @if($spec['head'] !== [])
                    <div class="fm-grid">
                        @foreach($spec['head'] as $f => $kind)
                            <x-form.field :label="$D('f.'.$f)" :for="$form.'-'.$f" :size="$kind === 'date' ? 's' : 'm'" :read="! $canManage" :value="$state['head'][$f]">
                                <input class="hc-input {{ $kind === 'date' ? 'num ltr' : '' }}" id="{{ $form }}-{{ $f }}" name="{{ $f }}" @if($kind === 'date') type="date" @endif value="{{ $value($f, $state['head'][$f]) }}">
                            </x-form.field>
                        @endforeach
                    </div>
                @endif
                @if($spec['items'] === null)
                    <p class="fm-note"><x-hc.icon name="info" :size="18"/> {{ $D('receipt_hint') }}</p>
                @else
                    @unless($state['saved'])<p class="fm-note"><x-hc.icon name="info" :size="18"/> {{ $D($suggestHint[$form]) }}</p>@endunless
                    <div class="hc-table-wrap">
                        <table class="hc-table stack pp-rows" data-smart="off">
                            <thead><tr>
                                @if($ticks)<th class="pp-tick">{{ $D('returned') }}</th>@endif
                                <th class="pp-n">#</th>
                                @foreach($spec['columns'] as $c => $kind)<th style="width:{{ round($widths[$c] * 100 / array_sum(array_intersect_key($widths, $spec['columns']))) }}%">{{ $D('f.'.$c) }}</th>@endforeach
                            </tr></thead>
                            <tbody>
                            @foreach($state['rows'] as $i => $row)
                                <tr>
                                    @if($ticks)
                                        <td class="full" data-label="{{ $D('returned') }}">
                                            @if(! empty($row['suggested']))
                                                @if($canManage)
                                                    <input type="hidden" name="rows[{{ $i }}][suggested]" value="1">
                                                    <label class="pp-check"><input type="checkbox" name="rows[{{ $i }}][include]" value="1" aria-label="{{ $D('returned') }} {{ $i + 1 }}" @checked($typed && old("rows.$i.include"))></label>
                                                @else
                                                    —
                                                @endif
                                            @endif
                                        </td>
                                    @endif
                                    <td class="num full pp-no">{{ $i + 1 }}</td>
                                    @foreach($spec['columns'] as $c => $kind)
                                        <td @class(['full' => $c === $spec['required']]) data-label="{{ $D('f.'.$c) }}">
                                            @php($current = $value("rows.$i.$c", $row[$c] ?? ''))
                                            @if(! $canManage)
                                                <span dir="auto">{{ $kind === 'state' && $current !== '' ? $D('state_'.$current) : ($current !== '' ? $current : '—') }}</span>
                                            @elseif($kind === 'state')
                                                <select class="hc-select" name="rows[{{ $i }}][{{ $c }}]" aria-label="{{ $D('f.'.$c) }} {{ $i + 1 }}">
                                                    <option value=""></option>
                                                    @foreach(\App\Services\Papers\PurchasePaper::STATES as $s)<option value="{{ $s }}" @selected($current === $s)>{{ $D('state_'.$s) }}</option>@endforeach
                                                </select>
                                            @else
                                                <input class="hc-input {{ in_array($kind, ['int', 'money'], true) ? 'num ltr' : '' }}" name="rows[{{ $i }}][{{ $c }}]" value="{{ $current }}" aria-label="{{ $D('f.'.$c) }} {{ $i + 1 }}" @if(in_array($kind, ['int', 'money'], true)) inputmode="decimal" @endif>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <p class="fm-inline"><a class="hc-pf-link pp-link" href="{{ route('applications.purchase-paper', ['locale' => $locale, 'project' => $projectId, 'paper' => $spec['paper']]) }}" target="_blank" rel="noopener">{{ $D('open_paper') }}</a></p>
            </x-form.section>
            @if($canManage)
                <x-form.bar>
                    <x-hc.button type="submit" icon="check">{{ $D('save') }}</x-hc.button>
                    <button type="submit" name="print" value="1" class="hc-btn hc-btn-secondary">{{ $D('save_print') }}</button>
                </x-form.bar>
            @endif
        </form>
    @endforeach
</x-papers.entry>
