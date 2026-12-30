{{--
    M4.12 one M&E visit in the look of X17.5: its parts as a list with one open at a time and one save bar. Fields, order and rules are those
    of MonitoringVisitService. Without the capability every value is text.
--}}
@php
    $en = app()->getLocale() === 'en';
    $manage = $form['canManage'];
    $visit = $form['visit'];
    $kind = $form['kind'];
    $evaluation = fn ($e) => $e ? ($en && $e->name_en ? $e->name_en : $e->name_ar) : '—';
    $visitorName = fn ($id) => (string) (collect($form['visitorOptions'])->first(fn ($o) => (string) $o->id === (string) $id)?->name ?? '—');
    $visitorRows = max(\App\Services\Field\VisitKinds::MAX_ME_VISITORS, count($visitors));
    $count = fn (array $keys) => collect($errors->keys())->filter(fn ($e) => in_array($e, $keys, true))->count();
    $step = fn (string $key, string $title, int $filled, array $missing, int $bad) => ['key' => $key, 'anchor' => 'step-'.$key, 'title' => $title, 'filled' => $filled, 'total' => 0, 'missing' => $manage ? $missing : [], 'errors' => $bad];
    $blank = fn (array $labels) => array_values(array_filter($labels, fn ($k) => trim($this->{$k}) === '', ARRAY_FILTER_USE_KEY));
    $steps = [$step('visit', __('visits.parts.visit'), count(array_filter([$number, $date])), $blank(['number' => __('visits.me.number'), 'date' => __('visits.fields.date')]), $count(['number', 'date', 'person']))];
    foreach ($form['sections'] as $section) {
        $ids = $section->questions->pluck('id')->all();
        $filled = count(array_filter($ids, fn ($id) => ($a[$id] ?? '') !== ''));
        $missing = $section->questions->filter(fn ($question) => ($a[$question->id] ?? '') === '')->pluck('name')->all();
        $keys = array_map(fn ($id) => 'a.'.$id, $ids);
        if ($section->section === 1) {
            $keys[] = 'answer_1';
        }
        if ($section->section === 2) {
            $keys[] = 'profit';
            $filled += (int) ($profit !== '');
            $missing = [...$missing, ...($profit === '' ? [__('visits.me.profit')] : [])];
        }
        $steps[] = $step('s'.$section->section, __('visits.me.sections.'.$kind.'.'.$section->section), $filled, $missing, $count($keys));
    }
    $steps[] = $step('result', __('visits.parts.result'), count(array_filter([$indicators, $notes])), [], $count(['indicators', 'notes']));
    $steps[] = $step('visitors', __('visits.fields.visitors'), count(array_filter(array_column($visitors, 'account'))) ?: count($form['koboVisitors']), ($visitors[0]['account'] ?? '') === '' && ! $form['kobo'] ? [__('visits.fields.visitor', ['n' => 1])] : [], $count(['visitors']));
    $titles = array_column($steps, 'title', 'key');
@endphp
<div x-data="formPage()" class="fm-form">
    @error('version')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @error('visit')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @error('person')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @if($form['kobo'])<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('visits.kobo_read_only') }}</p>
    @elseif(! $manage)<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('visits.read_only') }}</p>@endif
    @if($visit)<p class="hc-hint">{{ __('visits.fields.created_by') }}: {{ $visit->created_by_name ?: '—' }} @if($visit->edited_by_name) · {{ __('visits.fields.edited_by') }}: {{ $visit->edited_by_name }}@endif</p>@endif

    <div class="fm-body">
    <x-form.steps :steps="$steps" :label="__('forms.page.sections')"/>
    <form wire:submit="save" class="fm-main">
        @if($errors->any())<x-form.errors :count="count($errors->all())"/>@endif

        <x-form.section id="step-visit" :title="$titles['visit']" first wire:key="step-visit">
            <div class="fm-grid">
                <x-form.field :label="__('visits.me.number')" for="me-number" size="s" :error="$errors->first('number')" :hint="$visit ? null : __('visits.me.number_hint', ['n' => $form['next']])" required :read="! $manage" :value="$number">
                    <input class="hc-input num ltr" id="me-number" inputmode="numeric" wire:model="number" maxlength="1">
                </x-form.field>
                <x-form.field :label="__('visits.fields.date')" for="me-date" size="s" :error="$errors->first('date')" required :read="! $manage" :value="$date">
                    <input class="hc-input num ltr" type="date" id="me-date" wire:model="date" max="{{ now()->toDateString() }}">
                </x-form.field>
            </div>
        </x-form.section>

        @foreach($form['sections'] as $section)
            <x-form.section :id="'step-s'.$section->section" :title="$titles['s'.$section->section]" wire:key="section-{{ $section->section }}">
                <div>
                @foreach($section->questions as $i => $question)
                    <div class="fm-q fm-ques" wire:key="q-{{ $question->id }}">
                        @if($manage)
                            <label class="fm-q-label" for="me-a-{{ $question->id }}">{{ $i + 1 }} – {{ $question->name }}<span class="req" aria-hidden="true">*</span></label>
                            <select class="hc-select" id="me-a-{{ $question->id }}" wire:model.live="a.{{ $question->id }}">
                                <option value="">—</option>
                                @foreach($question->answers as $answer)<option value="{{ $answer->id }}">{{ $answer->name }}</option>@endforeach
                            </select>
                            @error('a.'.$question->id)<p class="hc-error" role="alert">{{ $message }}</p>@enderror
                            <input class="hc-input" placeholder="{{ __('visits.fields.note') }}" aria-label="{{ __('visits.fields.note') }}" wire:model="n.{{ $question->id }}">
                        @else
                            <span class="fm-q-label">{{ $i + 1 }} – {{ $question->name }}</span>
                            <span class="fm-value">{{ $question->answers->firstWhere('id', (int) ($a[$question->id] ?? 0))?->name ?? '—' }}</span>
                            @if(trim($n[$question->id] ?? '') !== '')<span class="fm-value" dir="auto">{{ $n[$question->id] }}</span>@endif
                        @endif
                    </div>
                @endforeach
                </div>
                @if($section->section === 1)
                    <div class="fm-grid">
                        <x-form.field :label="__('visits.me.answer_1_'.$kind)" for="me-ans1" size="w" :error="$errors->first('answer_1')" :read="! $manage" :value="$answer_1">
                            <textarea class="hc-textarea" id="me-ans1" wire:model="answer_1" rows="2"></textarea>
                        </x-form.field>
                    </div>
                @endif
                @if($section->section === 2)
                    <h3>{{ __('visits.me.profit_section') }}</h3>
                    <div class="fm-grid">
                        <x-form.field :label="__('visits.me.profit')" for="me-profit" size="m" :error="$errors->first('profit')" required :read="! $manage" :value="$profit">
                            <input class="hc-input num ltr" id="me-profit" inputmode="decimal" wire:model.blur="profit" autocomplete="off">
                        </x-form.field>
                    </div>
                @endif
            </x-form.section>
        @endforeach

        <x-form.section id="step-result" :title="$titles['result']" wire:key="step-result">
            <dl class="fm-figures">
                <div><dt>{{ __('visits.me.result') }}</dt><dd class="num">{{ $preview ?? ($visit && $visit->result !== null ? $visit->result : '—') }}</dd><dt class="fm-of">{{ __('visits.me.result_hint') }}</dt></div>
                <div><dt>{{ __('visits.me.evaluation') }}</dt><dd>{{ $evaluation($preview !== null ? $previewEvaluation : $form['evaluation']) }}</dd></div>
            </dl>
            <div class="fm-grid">
                <x-form.field :label="__('visits.fields.indicators')" for="me-ind" size="w" :error="$errors->first('indicators')" :read="! $manage" :value="$indicators">
                    <textarea class="hc-textarea" id="me-ind" wire:model="indicators" rows="2"></textarea>
                </x-form.field>
                <x-form.field :label="__('visits.me.notes')" for="me-notes" size="w" :error="$errors->first('notes')" :read="! $manage" :value="$notes">
                    <textarea class="hc-textarea" id="me-notes" wire:model="notes" rows="2"></textarea>
                </x-form.field>
            </div>
        </x-form.section>

        <x-form.section id="step-visitors" :title="$titles['visitors']" wire:key="step-visitors">
            @error('visitors')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
            @if($form['kobo'] && $form['koboVisitors'] !== [] && $form['visitors'] === [])
                <p>{{ implode('، ', $form['koboVisitors']) }}</p>
            @else
            <div class="fm-sets">
                @foreach(range(0, $visitorRows - 1) as $i)
                <div class="fm-grid">
                    <x-form.field :label="__('visits.fields.visitor', ['n' => $i + 1])" :for="'me-visitor-'.$i" size="m" :required="$i === 0" :read="! $manage" :value="($visitors[$i]['account'] ?? '') === '' ? '' : $visitorName($visitors[$i]['account'])">
                        <select class="hc-select" id="me-visitor-{{ $i }}" wire:model="visitors.{{ $i }}.account">
                            <option value="">—</option>
                            @foreach($form['visitorOptions'] as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach
                        </select>
                    </x-form.field>
                    <x-form.field :label="__('visits.me.mark')" :for="'me-mark-'.$i" size="s" :read="! $manage" :value="$visitors[$i]['mark'] ?? ''">
                        <select class="hc-select" id="me-mark-{{ $i }}" wire:model="visitors.{{ $i }}.mark">
                            <option value="">—</option>
                            @foreach(array_unique([...\App\Services\Field\VisitKinds::MARKS, ...array_filter([$visitors[$i]['mark'] ?? ''])]) as $mark)<option value="{{ $mark }}">{{ $mark }}</option>@endforeach
                        </select>
                    </x-form.field>
                </div>
                @endforeach
            </div>
            @endif
        </x-form.section>
        <x-form.pager/>

        @if($manage)
            @if($form['canDelete'])<p class="hc-hint">{{ __('visits.delete_hint') }}</p>@endif
            <x-form.bar>
                <x-slot:state>@if($notice !== '')<x-hc.icon name="check" :size="16"/>{{ $notice }}@elseif($visit){{ __('forms.page.saved') }}@endif</x-slot:state>
                @if($form['canDelete'])
                    <x-slot:more>
                        <x-hc.button variant="ghost" class="fm-danger" wire:click="delete" wire:confirm="{{ __('visits.delete_confirm') }}" wire:loading.attr="disabled" wire:target="delete">{{ __('visits.delete') }}</x-hc.button>
                    </x-slot:more>
                @endif
                <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="save">{{ __('visits.save') }}</x-hc.button>
            </x-form.bar>
        @endif
    </form>
    </div>
</div>
