@php
    $locale = app()->getLocale();
    $markText = ['done' => '✓', 'ask' => app()->isLocale('ar') ? '؟' : '?', 'partial' => '◐', 'next' => '●', 'open' => '○', 'later' => '·', 'skip' => '–'];
@endphp
<div data-follow-board>
    @include('partials.filters-style')
    @if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif

    @if($errors->isNotEmpty() && $proofWindow === null)<x-hc.alert type="danger">{{ $errors->first() }}</x-hc.alert>@endif

    @if($team !== [])
        {{-- The manager's strip: one tile per volunteer; pressing a tile shows only that volunteer's files. --}}
        <section class="hc-follow-team" aria-label="{{ __('follow.board.team') }}">
            <h2 class="hc-follow-team-title">{{ __('follow.board.team') }}</h2>
            <div class="hc-agenda-people hc-follow-people">
                @foreach($team as $t)
                    @php($on = $responsible === [$t['id']])
                    @php($nobody = $t['id'] === '0')
                    <button type="button" wire:key="vol-{{ $t['id'] }}" wire:click="pickVolunteer('{{ $t['id'] }}')" data-volunteer="{{ $t['id'] }}"
                        @class(['hc-person', 'is-on' => $on, 'is-nobody' => $nobody, 'is-stuck' => ! $nobody && $t['stuck']]) aria-pressed="{{ $on ? 'true' : 'false' }}">
                        <span class="hc-person-avatar" aria-hidden="true">{{ $nobody ? '?' : mb_strtoupper(mb_substr((string) $t['name'], 0, 1)) }}</span>
                        <span class="hc-person-text">
                            <span class="hc-person-name">{{ $t['name'] ?? __('follow.no_responsible') }}</span>
                            <span class="hc-person-role"><b class="num">{{ $t['files'] }}</b> {{ __('follow.board.files_n') }}@if($t['stuck']) · <span class="hc-follow-late">{{ __('follow.board.stuck_n', ['n' => $t['stuck']]) }}</span>@endif</span>
                        </span>
                        @if($on)<x-hc.icon name="check" class="hc-person-check"/>@endif
                    </button>
                @endforeach
            </div>
        </section>
    @endif

    <x-hc.card :flush="true">
        <x-hc.list-bar :bar="$listBar" search-model="q" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-follow-phases" role="group" aria-label="{{ __('follow.board.phases') }}">
            @foreach(\App\Services\FollowUp\FollowBoard::PHASES as $p)
                <x-hc.button size="sm" :variant="$phase === $p ? 'secondary' : 'ghost'" wire:click="selectPhase('{{ $p }}')" aria-pressed="{{ $phase === $p ? 'true' : 'false' }}" data-phase="{{ $p }}">{{ __('follow.phase.'.$p) }}</x-hc.button>
            @endforeach
            <span class="muted hc-follow-legend">✓ {{ __('follow.status.done') }} · {{ $markText['ask'] }} {{ __('follow.board.marks.ask') }} · ◐ {{ __('follow.board.marks.partial') }} · ● {{ __('follow.next') }} · ○ {{ __('follow.status.open') }} · – {{ __('follow.board.not_needed') }}</span>
        </div>

        <div wire:loading.class="opacity-60">
        @if($rows === [])
            <x-hc.empty :title="__('follow.board.empty.'.$tab)" icon="task"/>
        @else
            {{-- Desktop and tablet: the grid, like the old task board. --}}
            <div class="hc-table-wrap hc-follow-grid">
                <table class="hc-table" data-smart="off">
                    <thead><tr>
                        <th>{{ __('follow.desk.project') }}</th>
                        <th>{{ __('follow.desk.next') }}</th>
                        <th>{{ __('follow.responsible') }}</th>
                        <th class="num">{{ __('follow.board.days') }}</th>
                        @foreach($columns as $c)<th class="hc-follow-col" wire:key="col-{{ $c->id }}">{{ $c->label }}</th>@endforeach
                    </tr></thead>
                    <tbody>
                    @foreach($rows as $row)
                        <tr wire:key="fb-{{ $row['id'] }}" data-file="{{ $row['id'] }}" @class(['hc-files-urgent' => $row['urgent']])>
                            <td><a class="row-link" href="{{ route('projects.show', ['locale' => $locale, 'project' => $row['id']]) }}#progress"><x-hc.project-number :code="$row['code']" :number="$row['number']"/></a>
                                @if($row['name'])<div class="muted" style="font-size:.85rem">{{ $row['name'] }}</div>@endif
                                <div class="muted" style="font-size:.8rem">{{ $row['state'] ?? __('hc.not_set') }}</div></td>
                            <td class="hc-files-next">{{ $row['urgent'] ? __('follow.desk.urgent') : $row['next']['name'] }}
                                @if(! $row['urgent'] && $row['next']['hint'])<div class="muted" style="font-size:.8rem">{{ $row['next']['hint'] }}</div>@endif
                                <div class="muted num" style="font-size:.8rem">{{ __('follow.progress', ['done' => $row['done'], 'total' => $row['total']]) }}</div></td>
                            <td>{{ $row['responsible'] ?? __('follow.no_responsible') }}</td>
                            <td class="num @if($row['stuck']) hc-follow-late @endif" title="{{ $row['since'] }}">{{ $row['days'] ?? '—' }}</td>
                            @foreach($row['cells'] as $cell)
                                <td @class(['hc-follow-cell', 'is-'.$cell['mark'], 'is-next' => $cell['next']]) data-step="{{ $cell['id'] }}" data-mark="{{ $cell['mark'] }}">
                                    @if($cell['can'])
                                        @php($pressed = $cell['mark'] === 'done')
                                        <button type="button" class="hc-follow-tick" wire:click="toggle({{ $row['id'] }}, {{ $cell['id'] }}, {{ $pressed ? 'true' : 'false' }})" @if($pressed && $cell['no_record']) wire:confirm="{{ __('follow.board.untick_no_record') }}" @endif wire:loading.attr="disabled" wire:target="toggle"
                                            aria-pressed="{{ $pressed ? 'true' : 'false' }}" title="{{ __('follow.board.'.($pressed ? 'untick' : ($cell['mark'] === 'ask' ? 'confirm' : ($cell['no_record'] ? 'record' : 'tick')))) }}{{ $cell['hint'] ? ' — '.$cell['hint'] : '' }}">{{ $markText[$cell['mark']] }}</button>
                                    @else
                                        <span aria-hidden="true" @if($cell['hint']) title="{{ $cell['hint'] }}" @endif>{{ $markText[$cell['mark']] }}</span>
                                    @endif
                                    <span class="sr-only">{{ $cell['hint'] ?? __('follow.board.marks.'.$cell['mark']) }}</span>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Phone: one card per file with its next step and progress; the steps open on the project page. --}}
            <ul class="hc-follow-cards">
                @foreach($rows as $row)
                    <li wire:key="fc-{{ $row['id'] }}" @class(['is-urgent' => $row['urgent']])>
                        <a href="{{ route('projects.show', ['locale' => $locale, 'project' => $row['id']]) }}#progress">
                            <span class="hc-follow-card-head"><x-hc.project-number :code="$row['code']" :number="$row['number']"/>@if($row['stuck'])<span class="hc-follow-late">{{ __('follow.board.days_n', ['n' => $row['days']]) }}</span>@endif</span>
                            @if($row['name'])<span class="muted">{{ $row['name'] }}</span>@endif
                            <strong>{{ $row['urgent'] ? __('follow.desk.urgent') : $row['next']['name'] }}</strong>
                            @if(! $row['urgent'] && $row['next']['hint'])<span class="muted" style="font-size:.85rem">{{ $row['next']['hint'] }}</span>@endif
                            <span class="hc-progress"><span style="width: {{ $row['total'] ? round($row['done'] / $row['total'] * 100) : 0 }}%"></span></span>
                            <span class="muted" style="font-size:.8rem">{{ __('follow.progress', ['done' => $row['done'], 'total' => $row['total']]) }} · {{ $row['responsible'] ?? __('follow.no_responsible') }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
        </div>

        @if($pages > 1)
        <div class="hc-pagination">
            <span>{{ __('hc.page', ['page' => $page, 'pages' => $pages]) }}</span>
            <div style="display:flex;gap:8px">
                @if($page > 1)<x-hc.button variant="secondary" size="sm" wire:click="previousPage">{{ __('hc.previous') }}</x-hc.button>@endif
                @if($page < $pages)<x-hc.button variant="secondary" size="sm" wire:click="nextPage">{{ __('hc.next') }}</x-hc.button>@endif
            </div>
        </div>
        @endif
    </x-hc.card>

    @if($proofWindow)@include('partials.proof-window', ['texts' => 'follow.proof'])@endif
</div>
