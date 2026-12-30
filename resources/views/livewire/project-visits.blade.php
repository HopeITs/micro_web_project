{{-- M4.12 the visits of a project in the look of X17.5: the notes of the file, then the visits as lines with one action at the end. --}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $cards = $hub['cards'];
    $opening = $cards->firstWhere('phase', 'opening');
    $closing = $cards->firstWhere('phase', 'closing');
    $pid = $hub['project']->id;
    $card = function ($visit) use ($locale, $pid) { return route('visits.show', ['locale' => $locale, 'project' => $pid, 'kind' => $visit->kind]); };
    $names = fn ($visitors) => $visitors ? implode('، ', $visitors) : '—';
@endphp
<div class="fm-form">
    @if(! $hub['legacy'])<p class="fm-note"><x-hc.icon name="info" :size="17"/> {{ __('visits.archive_note') }}</p>@endif
    @if($hub['class']['rehab'])<p class="fm-note"><x-hc.icon name="info" :size="17"/> {{ __('visits.rehab_note') }}</p>
    @elseif($hub['class']['vehicle'])<p class="fm-note"><x-hc.icon name="info" :size="17"/> {{ __('visits.vehicle_note') }}</p>@endif
    @if(! $hub['funded'])<x-hc.alert type="warning">{{ __('visits.not_funded') }}</x-hc.alert>@endif

    @if($hub['canVisits'])
    <div class="hc-card fm-section">
        <ul class="fm-lines">
        @foreach(['opening' => $opening, 'closing' => $closing] as $phase => $visit)
            @continue($phase === 'opening' && $hub['class']['rehab'] && ! $visit)
            @php($kind = $visit ? null : collect($hub['addable'])->first(fn ($k) => \App\Services\Field\VisitKinds::phase($k) === $phase))
            <li wire:key="phase-{{ $phase }}">
                <div>
                    <strong>{{ $visit ? __('visits.kinds.'.$visit->kind) : __('visits.phases.'.$phase) }}</strong>
                    @if($visit)
                        <small>{{ __('visits.fields.date') }}: <span class="num">{{ $visit->date ?: '—' }}</span> · {{ __('visits.fields.visitors') }}: {{ $names($visit->visitors) }}@if($visit->kobo) · {{ __('visits.kobo') }}@endif</small>
                    @else
                        <small>{{ __('visits.none') }}</small>
                    @endif
                </div>
                <div class="fm-line-acts">
                    @if($visit)
                        @if(! $hub['legacy'])<span class="fm-ok"><x-hc.icon name="check" :size="16"/>{{ __('visits.done') }}</span>@endif
                        <a class="hc-btn hc-btn-secondary hc-btn-sm" href="{{ $card($visit) }}">{{ __('visits.open') }}</a>
                    @elseif($kind && $hub['legacy'])
                        <x-hc.button size="sm" icon="plus" variant="secondary" :href="route('visits.show', ['locale' => $locale, 'project' => $pid, 'kind' => $kind])">{{ __('visits.add.'.($kind === 'R-cl' ? 'rehab' : $phase)) }}</x-hc.button>
                    @endif
                </div>
            </li>
        @endforeach
        </ul>
    </div>
    @endif

    @if($hub['canMe'] && ! ($hub['class']['rehab'] && $hub['people']->every(fn ($p) => $p->visits->isEmpty())))
    <section class="hc-card fm-section" aria-labelledby="visits-me">
        <h2 id="visits-me">{{ __('visits.phases.me') }}</h2>
        @foreach($hub['people'] as $person)
            <div class="fm-visit-person" wire:key="person-{{ $person->id }}">
                <header>
                    <strong>{{ $person->name }} @if(! $person->beneficiary)<span class="muted">· {{ $person->role ?: __('visits.me.partner') }}</span>@endif</strong>
                    @if($hub['legacy'] && $hub['meCreatable'] && $person->linked)
                        <x-hc.button size="sm" variant="secondary" icon="plus" :href="route('visits.me.create', ['locale' => $locale, 'project' => $pid, 'person' => $person->id])">{{ __('visits.add.me') }} · M{{ $person->next }}</x-hc.button>
                    @endif
                </header>
                @if($person->visits->isEmpty())
                    <p class="muted">{{ __('visits.me.none') }}</p>
                @else
                <ul class="fm-lines">
                    @foreach($person->visits as $v)
                        <li wire:key="me-{{ $v->id }}">
                            <div>
                                <strong><span class="ltr">M{{ $v->number }}</span> · <span class="num">{{ $v->date ?: '—' }}</span></strong>
                                <small>{{ __('visits.me.result') }}: <span class="num">{{ $v->result ?? '—' }}</span> · {{ __('visits.me.evaluation') }}: {{ $v->evaluation ? ($en && $v->evaluation->name_en ? $v->evaluation->name_en : $v->evaluation->name_ar) : '—' }} · {{ __('visits.fields.visitors') }}: {{ $names($v->visitors) }}@if($v->kobo) · {{ __('visits.kobo') }}@endif</small>
                            </div>
                            <div class="fm-line-acts">
                                @if(! $hub['legacy'])<span class="fm-ok"><x-hc.icon name="check" :size="16"/>{{ __('visits.done') }}</span>@endif
                                <a class="hc-btn hc-btn-secondary hc-btn-sm" href="{{ route('visits.me.show', ['locale' => $locale, 'project' => $pid, 'visit' => $v->id]) }}">{{ __('visits.open') }}</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @endif
            </div>
        @endforeach
    </section>
    @endif
</div>
