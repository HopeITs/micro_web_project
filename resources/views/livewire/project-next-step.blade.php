{{-- The next step with the one red button of the page, over the three phases (App\Services\Lifecycle\NextStep, MySteps::phases). --}}
<section class="hc-card hc-pf-next" aria-labelledby="pf-next-title">
    @if($step)
    <div class="hc-pf-next-main" data-next-step>
        <div>
            <p class="hc-pf-next-label">{{ __('hc.next_step') }}</p>
            <h2 id="pf-next-title">{{ $step['title'] }}</h2>
            @if($step['lead'])<p>{{ $step['lead'] }}</p>@endif
            @if($step['waiting'] || $step['since'])<p>{{ trim(($step['waiting'] ? __('follow.board.with', ['role' => $step['waiting']]) : '').' '.$step['since']) }}</p>@endif
        </div>
        @if($asked){{-- asked in the card under this one --}}
        @elseif($step['action'] && $step['href'])<x-hc.button :href="$step['href']" data-next-do>{{ $step['action'] }}</x-hc.button>
        @elseif($step['action'])<x-hc.button type="button" x-data @click="$dispatch('open-step', { step: {{ (int) $step['step']['id'] }} })" data-next-do>{{ $step['action'] }}</x-hc.button>
        @elseif($phases)<a class="hc-pf-link" href="#follow-path">{{ __('project_file.see_steps') }}</a>@endif
    </div>
    @else
    <p class="hc-pf-next-ended" id="pf-next-title" data-next-ended>{{ $ended }}</p>
    @endif

    @if($phases)
    <ol class="hc-pf-phases" aria-label="{{ __('project_file.phases.label') }}">
        @foreach($phases as $key => $phase)
            @php($complete = $phase['total'] > 0 && $phase['done'] === $phase['total'])
            @php($mark = $complete ? 'done' : ($phase['now'] ? 'next' : 'open'))
            <li>
                <button type="button" x-data @click="$dispatch('show-phase', { phase: '{{ $key }}' })" title="{{ __('project_file.phases.show') }}"
                    @class(['is-done' => $complete, 'is-now' => $phase['now']]) data-phase="{{ $key }}" data-done="{{ $phase['done'] }}" data-total="{{ $phase['total'] }}" @if($phase['now']) aria-current="step" @endif>
                    <span class="hc-pf-mark is-{{ $mark }}" aria-hidden="true"><i>@if($complete)✓@endif</i></span>
                    <span>{{ $loop->iteration }}. {{ __('follow.phase.'.$key) }} {{ $phase['total'] === 0 ? __('project_file.phases.none') : __('project_file.phases.count', ['done' => $phase['done'], 'total' => $phase['total']]) }}</span>
                    @if($phase['total'] > 0)<span class="sr-only">({{ __('project_file.phases.'.($complete ? 'done' : ($phase['now'] ? 'now' : 'open'))) }})</span>@endif
                </button>
            </li>
        @endforeach
    </ol>
    @endif
</section>
