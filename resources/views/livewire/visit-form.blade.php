{{--
    M4.12 the opening, closing or rehabilitation closing questionnaire in the look of X17.5: its parts as a list with one open at a time and
    one save bar. Fields, order and rules are those of VisitService. Without the capability every value is text.
--}}
@php
    use App\Services\Field\VisitKinds;
    $en = app()->getLocale() === 'en';
    $def = $form['definition'];
    $rehab = $kind === VisitKinds::REHAB;
    $manage = $form['canManage'];
    $visit = $form['visit'];
    $closing = ($def['phase'] ?? '') === 'closing';
    $rehabSlots = [1 => [1, 2, 3, 4], 2 => [5, 6, 7, 8, 9, 10, 11, 12], 3 => [13], 4 => [14], 5 => [15]];
    $streetName = fn ($s) => $en && $s->name_en ? $s->name_en : $s->name_ar;
    $visitorName = fn ($id) => (string) (collect($form['visitorOptions'])->first(fn ($o) => (string) $o->id === (string) $id)?->name ?? '—');
    // The list of the parts: what is answered, what is required and missing, and the errors.
    $answered = fn (array $rows) => count(array_filter($rows, fn ($r) => trim(($r['value'] ?? '').($r['text'] ?? '')) !== ''));
    $count = fn (array $prefixes) => collect($errors->keys())->filter(fn ($e) => collect($prefixes)->contains(fn ($p) => $e === $p || str_starts_with($e, $p.'.')))->count();
    $step = fn (string $key, string $title, int $filled, array $missing, int $bad) => ['key' => $key, 'anchor' => 'step-'.$key, 'title' => $title, 'filled' => $filled, 'total' => 0, 'missing' => $manage ? $missing : [], 'errors' => $bad];
    $basic = array_filter(['date' => __('visits.fields.date')] + (($def['vehicle'] ?? false) ? ['vehicle' => __('visits.fields.vehicle')] : []), fn ($k) => trim($this->{$k}) === '', ARRAY_FILTER_USE_KEY);
    $steps = [$step('visit', __('visits.parts.visit'), count(array_filter([$date, $vehicle, $street_id, $place_note])), array_values($basic), $count(['date', 'vehicle', 'street_id', 'place_note']))];
    if ($rehab) {
        foreach ($rehabSlots as $section => $slots) {
            $steps[] = $step('r'.$section, __('visits.rehab.section.'.$section), $answered(array_intersect_key($q, array_flip($slots))), [], collect($slots)->sum(fn ($slot) => $count(['q.'.$slot])));
        }
    } else {
        $steps[] = $step('questions', __('visits.parts.questions'), $answered($q) + ($closing ? $answered($office) + (int) (trim($indicators) !== '') : 0), [], $count($closing ? ['q', 'office', 'indicators'] : ['q']));
        if (! $closing) {
            $steps[] = $step('office', __('visits.office.title_opening'), $answered($office) + count(array_filter([$office_comments, $indicators], fn ($t) => trim($t) !== '')), [], $count(['office', 'office_comments', 'indicators']));
        }
    }
    $steps[] = $step('visitors', __('visits.fields.visitors'), count(array_filter($visitors)) ?: count($form['koboVisitors']), $visitors[0] === '' && ! $form['kobo'] ? [__('visits.fields.visitor', ['n' => 1])] : [], $count(['visitors']));
    $titles = array_column($steps, 'title', 'key');
@endphp
<div x-data="formPage()" class="fm-form">
    @error('version')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @error('visit')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @error('answers')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @if($form['kobo'])<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('visits.kobo_read_only') }}</p>
    @elseif(! $manage)<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('visits.read_only') }}</p>@endif
    @if($form['header']['amount'] === null)<p class="fm-note"><x-hc.icon name="info" :size="17"/> {{ __('visits.header.no_loan') }}</p>@endif
    @if($visit)<p class="hc-hint">{{ __('visits.fields.created_by') }}: {{ $visit->created_by_name ?: '—' }} @if($visit->edited_by_name) · {{ __('visits.fields.edited_by') }}: {{ $visit->edited_by_name }}@endif</p>@endif

    <div class="fm-body">
    <x-form.steps :steps="$steps" :label="__('forms.page.sections')"/>
    <form wire:submit="save" class="fm-main">
        @if($errors->any())<x-form.errors :count="count($errors->all())"/>@endif

        <x-form.section id="step-visit" :title="$titles['visit']" first wire:key="step-visit">
            <div class="fm-grid">
                <x-form.field :label="__('visits.fields.date')" for="v-date" size="s" :error="$errors->first('date')" required :read="! $manage" :value="$date">
                    <input class="hc-input num ltr" type="date" id="v-date" wire:model="date" max="{{ now()->toDateString() }}">
                </x-form.field>
                @if($def['vehicle'] ?? false)
                    <x-form.field :label="__('visits.fields.vehicle')" for="v-plate" size="s" :error="$errors->first('vehicle')" required :read="! $manage" :value="$vehicle">
                        <input class="hc-input ltr" id="v-plate" wire:model="vehicle" maxlength="30" autocomplete="off">
                    </x-form.field>
                @endif
                @if($def['place'] ?? false)
                    <x-form.field :label="__('visits.fields.street')" for="v-street" size="m" :error="$errors->first('street_id')" :read="! $manage" :value="($s = collect($form['streets'])->first(fn ($s) => (string) $s->id === $street_id)) ? $streetName($s) : ''">
                        <select class="hc-select" id="v-street" wire:model="street_id">
                            <option value="">—</option>
                            @foreach($form['streets'] as $s)<option value="{{ $s->id }}">{{ $streetName($s) }}</option>@endforeach
                        </select>
                    </x-form.field>
                    <x-form.field :label="__('visits.fields.place_note')" for="v-place" size="m" :error="$errors->first('place_note')" :read="! $manage" :value="$place_note">
                        <input class="hc-input" id="v-place" wire:model="place_note" maxlength="255">
                    </x-form.field>
                @endif
            </div>
        </x-form.section>

        @if($rehab)
            @foreach($rehabSlots as $section => $slots)
                <x-form.section :id="'step-r'.$section" :title="$titles['r'.$section]" wire:key="step-r{{ $section }}">
                    <div>
                    @foreach($slots as $slot)
                        @include('livewire.partials.visit-question', ['label' => count($slots) > 1 ? __('visits.rehab.q.'.$slot) : null, 'slot' => $slot, 'model' => 'q', 'domain' => VisitKinds::REHAB_QUESTIONS[$slot], 'manage' => $manage])
                    @endforeach
                    </div>
                </x-form.section>
            @endforeach
        @else
            <x-form.section id="step-questions" :title="$titles['questions']" wire:key="step-questions">
                <div>
                @foreach($def['questions'] as $slot => $domain)
                    @include('livewire.partials.visit-question', ['label' => VisitKinds::questionNumber($kind, $slot).') '.$form['questions'][$slot], 'slot' => $slot, 'model' => 'q', 'domain' => $domain, 'manage' => $manage])
                    @if($closing && $slot === 5)
                        {{-- Question 6: the four office ratings (slot 6 of the visit holds question 7). --}}
                        <div class="fm-between">
                            <h3>{{ __('visits.office.title_closing') }}</h3>
                            @foreach(range(1, $def['office']) as $o)
                                @include('livewire.partials.visit-question', ['label' => __('visits.office.closing.'.$o), 'slot' => $o, 'model' => 'office', 'domain' => VisitKinds::RATING, 'manage' => $manage])
                            @endforeach
                        </div>
                    @endif
                @endforeach
                </div>
                @if($closing)
                    <div class="fm-grid">
                        <x-form.field :label="$form['questions']['indicators']" for="v-indicators" size="w" :error="$errors->first('indicators')" :read="! $manage" :value="$indicators">
                            <textarea class="hc-textarea" id="v-indicators" wire:model="indicators" rows="3"></textarea>
                        </x-form.field>
                    </div>
                @endif
            </x-form.section>
            @if(! $closing)
                <x-form.section id="step-office" :title="$titles['office']" wire:key="step-office">
                    <div>
                    @foreach(range(1, $def['office']) as $o)
                        @include('livewire.partials.visit-question', ['label' => __('visits.office.'.$def['office_labels'].'.'.$o), 'slot' => $o, 'model' => 'office', 'domain' => VisitKinds::RATING, 'manage' => $manage])
                    @endforeach
                    </div>
                    <div class="fm-grid">
                        <x-form.field :label="__('visits.fields.office_comments')" for="v-comments" size="w" :error="$errors->first('office_comments')" :read="! $manage" :value="$office_comments">
                            <textarea class="hc-textarea" id="v-comments" wire:model="office_comments" rows="2"></textarea>
                        </x-form.field>
                        <x-form.field :label="__('visits.fields.indicators')" for="v-indicators" size="w" :error="$errors->first('indicators')" :read="! $manage" :value="$indicators">
                            <textarea class="hc-textarea" id="v-indicators" wire:model="indicators" rows="2"></textarea>
                        </x-form.field>
                    </div>
                </x-form.section>
            @endif
        @endif

        <x-form.section id="step-visitors" :title="$titles['visitors']" wire:key="step-visitors">
            @error('visitors')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
            @if($form['kobo'] && $form['koboVisitors'] !== [] && $visitors === ['', '', '', ''])
                <p>{{ implode('، ', $form['koboVisitors']) }}</p>
            @else
            <div class="fm-grid">
                @foreach(range(0, VisitKinds::MAX_VISITORS - 1) as $i)
                    <x-form.field :label="__('visits.fields.visitor', ['n' => $i + 1])" :for="'v-visitor-'.$i" size="m" :required="$i === 0" :read="! $manage" :value="$visitors[$i] === '' ? '' : $visitorName($visitors[$i])">
                        <select class="hc-select" id="v-visitor-{{ $i }}" wire:model="visitors.{{ $i }}">
                            <option value="">—</option>
                            @foreach($form['visitorOptions'] as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach
                        </select>
                    </x-form.field>
                @endforeach
            </div>
            @endif
        </x-form.section>
        <x-form.pager/>

        @if($manage)
            @if(! $visit && $form['phase'] === 'closing')<p class="hc-hint">{{ __('visits.closing_effect') }}</p>@endif
            @if($form['canDelete'])<p class="hc-hint">{{ __('visits.delete_hint') }} @if($form['phase'] === 'closing'){{ __('visits.finished_warning') }}@endif</p>@endif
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
