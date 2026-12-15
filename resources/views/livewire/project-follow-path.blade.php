@php($roleName = fn (?string $role) => $role === null ? __('follow.anyone') : __('admin.bundles.'.$role))
<div id="follow-path">
@if($card !== null)
<x-hc.card :title="__('follow.title')">
    @if($notice !== '')<x-hc.alert type="success" style="margin-block-end:12px" role="status">{{ $notice }}</x-hc.alert>@endif
    <p class="muted" style="margin:0 0 8px">{{ __('follow.intro') }}</p>

    <div class="hc-follow-head">
        <div>
            <span class="muted">{{ __('follow.responsible') }}:</span>
            <strong data-follow-responsible>{{ $card['responsible'] ?? __('follow.no_responsible') }}</strong>
        </div>
        @if($card['canAssign'])
            <form wire:submit="assign" class="hc-follow-assign">
                <label class="visually-hidden" for="fp-responsible">{{ __('follow.choose') }}</label>
                <select class="hc-select" id="fp-responsible" wire:model="responsible">
                    <option value="">{{ __('follow.choose') }}</option>
                    @foreach($card['candidates'] as $c)<option value="{{ $c->id }}">{{ $c->username }}</option>@endforeach
                </select>
                <x-hc.button type="submit" size="sm" variant="secondary" wire:loading.attr="disabled" wire:target="assign">{{ __('follow.assign') }}</x-hc.button>
            </form>
            @error('responsible_id')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
        @endif
    </div>

    @if($card['total'] > 0)
        <p class="muted" style="margin:12px 0 6px" data-follow-progress>{{ __('follow.progress', ['done' => $card['done'], 'total' => $card['total']]) }}</p>
        <div class="hc-progress" style="margin-block-end:12px"><span style="width: {{ round($card['done'] / $card['total'] * 100) }}%"></span></div>
    @endif
    <p class="hc-follow-next" data-follow-next>
        @if($card['next'])<span class="muted">{{ __('follow.next') }}:</span> <strong>{{ $card['next']['name'] }}</strong>@else<strong>{{ __('follow.complete') }}</strong>@endif
    </p>

    @if($activities !== null)
        <section class="hc-follow-activities" data-project-activities>
            <div class="hc-follow-activities-head">
                <h3>{{ __('follow.activities.title') }}</h3>
                @if($activities['canAdd'])<x-hc.button size="sm" :href="route('agenda.index', ['locale' => app()->getLocale(), 'project' => $projectId])" data-add-activity>{{ __('follow.activities.add') }}</x-hc.button>@endif
            </div>
            @if($activities['open'] === [] && $activities['done'] === [])
                <p class="muted">{{ __('follow.activities.none') }}</p>
            @else
                <ul class="hc-follow-activity-list">
                    @foreach([...$activities['open'], ...$activities['done']] as $a)
                        <li data-project-activity="{{ $a['id'] }}" data-status="{{ $a['status'] }}">
                            <a href="{{ route('agenda.index', ['locale' => app()->getLocale(), 'tab' => 'team', 'day' => $a['on_date']]) }}">
                                <bdi class="num" dir="ltr">{{ $a['on_date'] }}@if($a['starts_at']) {{ $a['starts_at'] }}@endif</bdi>
                                <strong>{{ $a['kind'] }}</strong>
                            </a>
                            <x-hc.badge :tone="$a['status'] === 'done' ? 'ok' : ($a['status'] === 'delayed' ? 'warn' : 'info')">{{ __('agenda.status.'.$a['status']) }}</x-hc.badge>
                            <span class="muted">{{ implode('، ', array_column($a['team'], 'name')) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    <h3 class="hc-follow-guide-title">{{ __('follow.guide.title') }}</h3>
    @foreach(['study', 'accepted', 'financed'] as $phase)
        @php($rows = collect($guide)->where('phase', $phase))
        @if($rows->isNotEmpty())
        <h3 style="font-size:.9rem;margin:14px 0 6px">{{ __('follow.phase.'.$phase) }}</h3>
        <ol class="hc-follow-steps">
            @foreach($rows as $step)
                @php($isNext = $card['next'] && $card['next']['id'] === $step['id'])
                <li @class(['is-done' => $step['status'] === 'done', 'is-skipped' => $step['status'] === 'not_needed' || $step['applies'] === 'no', 'is-later' => $step['applies'] === 'later', 'is-next' => $isNext])
                    data-step="{{ $step['id'] }}" data-status="{{ $step['applies'] === 'yes' ? $step['status'] : $step['applies'] }}">
                    <span class="hc-follow-mark" aria-hidden="true">@if($step['status'] === 'done' && $step['applies'] === 'yes')✓@elseif($isNext)●@else○@endif</span>
                    <div class="hc-follow-body">
                        <strong>{{ $step['name'] }}</strong>
                        <span class="muted hc-follow-meta">
                            @if($step['applies'] === 'later'){{ __('follow.later') }}
                            @elseif($step['applies'] === 'no'){{ __('follow.not_applicable') }}
                            @else
                                {{ __('follow.status.'.$step['status']) }}@if($step['status'] !== 'open' && $step['source']) · {{ __('follow.source.'.$step['source']) }}@endif
                                @if($step['done_on']) · <bdi class="num" dir="ltr">{{ \Illuminate\Support\Str::limit((string) $step['done_on'], 10, '') }}</bdi>@endif
                                @if($step['status'] === 'open' && $step['proved']) · {{ __('follow.overruled') }}@endif
                                @if(isset($step['count']) && $step['count'] > 0) · {{ __('follow.guide.visits', ['n' => $step['count']]) }}@endif
                            @endif
                            @if(empty($step['extra'])) · {{ __('follow.role', ['role' => $roleName($step['role'])]) }}@endif
                        </span>
                        @if(in_array($step['proof'], ['responsible', 'decision'], true) && $step['applies'] === 'yes' && $step['status'] === 'open')
                            <span class="hc-hint">{{ __('follow.set_elsewhere.'.$step['proof']) }}</span>
                            @if($step['proof'] === 'decision')
                                <a class="hc-btn hc-btn-secondary hc-btn-sm" style="align-self:flex-start;margin-block-start:4px" href="#lifecycle" data-open-lifecycle
                                   onclick="const d = document.querySelector('#lifecycle details'); if (d) d.open = true;">{{ __('follow.open_decision') }}</a>
                            @endif
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
        @endif
    @endforeach
</x-hc.card>
@endif
</div>
