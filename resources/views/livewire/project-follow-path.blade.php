{{-- x-on, not the @ short form: Blade reads "@show" as its own directive. --}}
@php
    $roleName = fn (?string $role) => $role === null ? __('follow.anyone') : __('admin.bundles.'.$role);
    $markText = ['done' => '✓', 'ask' => app()->isLocale('ar') ? '؟' : '?', 'later' => '·', 'skip' => '–'];
@endphp
<div @class(['hc-pf-stack' => $card !== null]) id="follow-path">
@if($card !== null)
<section class="hc-card hc-pf-card" aria-labelledby="pf-steps-title" wire:key="steps-{{ $shown }}" x-data="{ phase: '{{ $shown }}', all: false }" x-on:show-phase.window="phase = $event.detail.phase; all = false">
    <h2 id="pf-steps-title">
        @foreach($phases as $key => $phase)<span class="hc-pf-phase-title" x-show="!all && phase === '{{ $key }}'" @if($key !== $shown) x-cloak @endif>{{ __('project_file.steps.title.'.$key) }}</span>@endforeach
        <span class="hc-pf-all-title" x-show="all" x-cloak>{{ __('project_file.steps.all') }}</span>
    </h2>
    @if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif
    @if($errors->isNotEmpty() && ! $errors->has('responsible_id') && $proofWindow === null)<x-hc.alert type="danger">{{ $errors->first() }}</x-hc.alert>@endif

    <div class="hc-pf-responsible">
        <p><span class="muted">{{ __('follow.responsible') }}:</span> <strong data-follow-responsible>{{ $card['responsible'] ?? __('follow.no_responsible') }}</strong></p>
        @if($card['canAssign'])
            <form wire:submit="assign">
                <label class="sr-only" for="fp-responsible">{{ __('follow.choose') }}</label>
                <select class="hc-select" id="fp-responsible" wire:model="responsible">
                    <option value="">{{ __('follow.choose') }}</option>
                    @foreach($card['candidates'] as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach
                </select>
                <x-hc.button type="submit" size="sm" variant="secondary" wire:loading.attr="disabled" wire:target="assign">{{ __('follow.assign') }}</x-hc.button>
            </form>
            @error('responsible_id')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
        @endif
    </div>

    @foreach($steps as $key => $rows)
    <div class="hc-pf-phase" x-show="all || phase === '{{ $key }}'" @if($key !== $shown) x-cloak @endif data-steps-of="{{ $key }}">
        <h3 x-show="all" x-cloak>{{ __('follow.phase.'.$key) }}</h3>
        <ol class="hc-pf-steps">
            @foreach($rows as $step)
                @php
                    $does = $step['go']['do'] ?? false;
                    $mark = $step['next'] && $step['mark'] === 'open' ? 'next' : $step['mark'];
                    // Said only when there is something to say: what the record misses, why the step waits, or the day it was done.
                    $more = array_filter(match ($step['mark']) {
                        'later' => [__('follow.later')],
                        'skip' => [$step['applies'] === 'yes' ? __('follow.status.not_needed') : __('follow.not_applicable')],
                        default => [
                            $step['hint'],
                            $step['done_on'] ? "\u{2066}".substr((string) $step['done_on'], 0, 10)."\u{2069}" : null,
                            $step['status'] !== 'open' && $step['source'] ? __('follow.source.'.$step['source']) : null,
                            ($step['count'] ?? 0) > 0 ? __('follow.guide.visits', ['n' => $step['count']]) : null,
                        ],
                    });
                @endphp
                <li wire:key="step-{{ $step['id'] }}" @class(['is-now' => $step['next'], 'is-off' => in_array($step['mark'], ['later', 'skip'], true)])
                    data-step="{{ $step['id'] }}" data-status="{{ $step['applies'] === 'yes' ? $step['status'] : $step['applies'] }}" @if($step['record']) data-record="{{ $step['record'] }}" @endif>
                    <span class="hc-pf-mark is-{{ $mark }}" aria-hidden="true"><i>{{ $markText[$step['mark']] ?? '' }}</i></span>
                    <div>
                        @if($step['go'] === null)<span class="hc-pf-step">{{ $step['name'] }}</span>
                        @elseif($step['go']['href'] === null)<button type="button" class="hc-pf-step" wire:click="openStep({{ $step['id'] }})" wire:loading.attr="disabled" title="{{ $step['work'] }}">{{ $step['name'] }}</button>
                        @else<a class="hc-pf-step" href="{{ $step['go']['href'] }}" title="{{ $does ? $step['work'] : __('project_file.steps.open_record') }}">{{ $step['name'] }}</a>@endif
                        <span class="sr-only">({{ __('follow.board.marks.'.$mark) }})</span>
                        @if($more !== [])<small>{{ implode(' · ', $more) }}</small>@endif
                    </div>
                    <span class="hc-pf-role">{{ $roleName($step['role']) }}</span>
                </li>
            @endforeach
        </ol>
    </div>
    @endforeach
    <button type="button" class="hc-pf-link hc-pf-toggle" @click="all = !all" x-text="all ? $el.dataset.phase : $el.dataset.all"
        data-all="{{ __('project_file.steps.show_all') }}" data-phase="{{ __('project_file.steps.show_phase') }}">{{ __('project_file.steps.show_all') }}</button>
</section>

<section class="hc-card hc-pf-card" aria-labelledby="pf-activities-title" data-project-activities>
    <div class="hc-pf-card-head">
        <h2 id="pf-activities-title">{{ __('follow.activities.title') }}</h2>
        @if($activities['canAdd'])<x-hc.button size="sm" variant="secondary" :href="route('agenda.index', ['locale' => app()->getLocale(), 'project' => $projectId])" data-add-activity>{{ __('follow.activities.add') }}</x-hc.button>@endif
    </div>
    @if($activities['open'] === [] && $activities['done'] === [])
        <p class="muted">{{ __('follow.activities.none') }}</p>
    @else
        <ul class="hc-pf-activities">
            @foreach([...$activities['open'], ...$activities['done']] as $a)
                <li data-project-activity="{{ $a['id'] }}" data-status="{{ $a['status'] }}">
                    <a href="{{ route('agenda.index', ['locale' => app()->getLocale(), 'tab' => 'team', 'day' => $a['on_date']]) }}">
                        <strong>{{ $a['kind'] }}</strong>
                        <bdi class="num" dir="ltr">{{ $a['on_date'] }}@if($a['starts_at']) {{ $a['starts_at'] }}@endif</bdi>
                    </a>
                    <x-hc.badge :tone="$a['status'] === 'done' ? 'ok' : ($a['status'] === 'delayed' ? 'warn' : 'info')">{{ __('agenda.status.'.$a['status']) }}</x-hc.badge>
                    <span class="muted">{{ implode(app()->isLocale('ar') ? '، ' : ', ', array_column($a['team'], 'name')) }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</section>

@if($proofWindow)@include('partials.proof-window', ['texts' => 'follow.proof'])@endif
@endif
</div>
