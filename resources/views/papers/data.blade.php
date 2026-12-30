@php
    $locale = app()->getLocale();
    $D = fn ($key) => __('papers.data.'.$key);
    $groups = [
        'disbursement' => ['title' => $D('disbursement'), 'paper' => 'disbursement-request', 'fields' => ['request_number' => 'text', 'requested_on' => 'date', 'hold_amount' => 'number', 'extra_amount' => 'number', 'extra_reason' => 'text', 'notes' => 'area']],
        'contract' => ['title' => $D('contract'), 'paper' => 'partnership-contract', 'fields' => ['purpose' => 'text', 'financed_equipment' => 'area', 'work_text' => 'text', 'duration_months' => 'number', 'starts_on' => 'date', 'ends_on' => 'date', 'profit_period' => 'text', 'signed_on' => 'date', 'notice_address' => 'text']],
    ];
    $count = fn ($g) => count(array_intersect_key($errors->getMessages(), $g['fields']));
    $first = collect($groups)->search(fn ($g) => $count($g) > 0) ?: 'disbursement';
    $steps = [];
    foreach ($groups as $form => $g) {
        $steps[] = ['key' => $form, 'anchor' => 'paper-'.$form, 'title' => $g['title'], 'filled' => count(array_filter($rows[$form], fn ($v) => $v !== '')), 'total' => count($g['fields']), 'missing' => [], 'errors' => $count($g)];
    }
    $sizes = ['purpose' => 'm', 'work_text' => 'm', 'extra_reason' => 'l', 'notice_address' => 'w', 'profit_period' => 's'];
@endphp
<x-papers.entry :title="$D('title')" :project-id="$projectId" :steps="$steps" :note="$D('intro')" :read-only="$canManage ? null : $D('read_only')">
    <x-slot:before>
        {{-- "Is the step done?" stays one line until it is opened; nothing at all when there is none. --}}
        <x-form.fold class="fm-panel fm-ask" x-data x-on:project-progress.window="$el.open = true" :title="__('follow.ask.list')">
            <livewire:step-confirm :project-id="$projectId" :city-id="$project->city_id" />
        </x-form.fold>
    </x-slot:before>
    @foreach($groups as $form => $g)
        <form method="POST" action="{{ route('applications.paper-data.save', ['locale' => $locale, 'project' => $projectId, 'form' => $form]) }}#paper-{{ $form }}" class="fm-with-bar" data-with-section="paper-{{ $form }}" @if($form !== $first) data-closed @endif>
            @csrf
            <x-form.section id="paper-{{ $form }}" :title="$g['title']" :first="$form === $first">
                <div class="fm-grid">
                    @foreach($g['fields'] as $f => $kind)
                        <x-form.field :label="$D('f.'.$f)" :for="$form.'-'.$f" :size="$sizes[$f] ?? ($kind === 'area' ? 'w' : 's')" :error="$errors->first($f)" :read="! $canManage" :value="$rows[$form][$f]">
                            @if($kind === 'area')
                                <textarea class="hc-textarea" id="{{ $form }}-{{ $f }}" name="{{ $f }}" rows="2" dir="auto">{{ old($f, $rows[$form][$f]) }}</textarea>
                            @else
                                <input class="hc-input {{ $kind !== 'text' ? 'num ltr' : '' }}" id="{{ $form }}-{{ $f }}" name="{{ $f }}" @if($kind === 'date') type="date" @elseif($kind === 'number') inputmode="decimal" @endif value="{{ old($f, $rows[$form][$f]) }}">
                            @endif
                        </x-form.field>
                    @endforeach
                </div>
                <p class="fm-inline"><a class="hc-pf-link pp-link" href="{{ route('applications.finance-paper', ['locale' => $locale, 'project' => $projectId, 'paper' => $g['paper']]) }}" target="_blank" rel="noopener">{{ $D('open_paper') }}</a></p>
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
