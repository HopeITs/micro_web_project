@php
    $locale = app()->getLocale();
    $markText = ['done' => '✓', 'ask' => app()->isLocale('ar') ? '؟' : '?', 'partial' => '◐', 'next' => '●', 'open' => '○', 'later' => '·', 'skip' => '–'];
    $say = fn (string $key, int $n) => trans_choice('follow.board.'.$key, $n, ['count' => number_format($n)]);
    $file = fn (array $row, string $anchor = '#progress') => route('projects.show', ['locale' => $locale, 'project' => $row['id']]).$anchor;
    // The volunteer and the decision are set on the project page.
    $setOn = ['responsible' => '#follow-path', 'decision' => '#lifecycle'];
    $isMine = $tab === 'mine';
    $comma = app()->isLocale('ar') ? '، ' : ', ';
@endphp
<div class="hc-fw" data-follow-board data-view="{{ $isMine ? 'mine' : 'files' }}" data-file-order="{{ $fileOrder }}">
    @if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif
    @if($errors->isNotEmpty() && $proofWindow === null)<x-hc.alert type="danger">{{ $errors->first() }}</x-hc.alert>@endif

    <div class="hc-fw-head">
        <h1>{{ __('follow.board.title') }}</h1>
        @if($canAct)
            <div class="hc-fw-switch" role="group" aria-label="{{ __('follow.board.show') }}">
                @foreach(['mine', 'team'] as $key)
                    <button type="button" wire:click="selectTab('{{ $key }}')" aria-pressed="{{ $isMine === ($key === 'mine') ? 'true' : 'false' }}" data-tab="{{ $key }}">{{ $tabs[$key]['label'] }} <span class="num">{{ number_format($tabs[$key]['count']) }}</span></button>
                @endforeach
            </div>
        @endif
    </div>

    <div class="hc-fw-bar">
        <p class="hc-fw-say" aria-live="polite">
            @if($isMine)
                @if($longest !== null){{ __('follow.board.longest', ['since' => $say('since_days', $longest)]) }}@endif
            @elseif($tab === 'team' && $step === '' && ! $others)
                @if($stuck > 0)<button type="button" class="hc-fw-link" wire:click="selectTab('stuck')" data-tab="stuck">{{ $say('stuck_link', $stuck) }}</button>@endif
                @if($stuck > 0 && $rejected > 0)<span aria-hidden="true">·</span>@endif
                @if($rejected > 0)<button type="button" class="hc-fw-link" wire:click="selectTab('rejected')" data-tab="rejected">{{ $say('rejected_link', $rejected) }}</button>@endif
            @else
                {{ $say('files', $step === '' && ! $others ? array_sum($phases) : $total) }}
            @endif
        </p>

        <form class="hc-fw-search" role="search" wire:submit="askSearch">
            <label class="sr-only" for="fw-q">{{ __('hc.search') }}</label>
            <x-hc.icon name="search" :size="18"/>
            <input id="fw-q" class="hc-input" type="search" wire:model.live.debounce.300ms="q" placeholder="{{ __('follow.board.search') }}" autocomplete="off">
            @if($canAsk)<button type="submit" class="hc-fw-ask" title="{{ __('hc.list_bar.ask_hint') }}" aria-label="{{ __('hc.list_bar.ask') }}" data-ask="search"><x-hc.icon name="spark" :size="18"/></button>@endif
        </form>

        <div class="hc-fw-filter" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="if (open) { open = false; $refs.filter.focus() }">
            <button type="button" class="hc-btn hc-btn-secondary" x-ref="filter" x-on:click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-expanded="false" aria-controls="fw-filter" data-open="filters">
                <x-hc.icon name="filter" :size="16"/>{{ __('follow.board.filter') }}@if($chosen > 0) ({{ $chosen }})@endif
            </button>
            <div id="fw-filter" class="hc-dropdown hc-fw-pop" x-show="open" x-cloak role="group" aria-label="{{ __('follow.board.filter') }}">
                @if(count($cityChoices) > 1)
                    <fieldset><legend>{{ __('hc.cities') }}</legend>
                        @foreach($cityChoices as $id => $label)
                            <label class="hc-city-check" wire:key="fw-city-{{ $id }}"><input type="checkbox" @checked(in_array($id, array_map('intval', $cities), true)) wire:click="toggleCity({{ (int) $id }})" x-effect="$el.checked = Object.values($wire.cities).map(Number).includes({{ (int) $id }})"> <span>{{ $label }}</span></label>
                        @endforeach
                    </fieldset>
                @endif
                {{-- x-effect: a box ticked by hand keeps its tick when a chip removes the choice, unless it is told. --}}
                <fieldset><legend>{{ __('follow.responsible') }}</legend>
                    @foreach($volunteers as $v)
                        <label class="hc-city-check" wire:key="fw-vol-{{ $v['id'] }}" data-volunteer="{{ $v['id'] }}"><input type="checkbox" @checked($v['on']) wire:click="togglePick('responsible', '{{ $v['id'] }}')" x-effect="$el.checked = Object.values($wire.responsible).map(String).includes('{{ $v['id'] }}')">
                            <span>{{ $v['name'] }}</span> <span class="hc-fw-count"><b class="num">{{ number_format($v['files']) }}</b>@if($v['stuck'] > 0) · <span class="hc-fw-late">{{ __('follow.board.stuck_n', ['n' => number_format($v['stuck'])]) }}</span>@endif</span></label>
                    @endforeach
                </fieldset>
                <fieldset><legend>{{ $states['label'] }}</legend>
                    @foreach($states['options'] as $value => $label)
                        <label class="hc-city-check" wire:key="fw-state-{{ $value }}"><input type="checkbox" @checked(in_array($value, $state, true)) wire:click="togglePick('state', '{{ $value }}')" x-effect="$el.checked = Object.values($wire.state).includes('{{ $value }}')"> <span>{{ $label }}</span></label>
                    @endforeach
                </fieldset>
            </div>
        </div>
        {{-- Excel is the last button of the bar, as on every list. --}}
        @if($exportCount)<button type="button" class="hc-btn hc-btn-secondary hc-fw-excel" wire:click="exportTable('xlsx')" title="{{ __('follow.board.export_hint') }}" data-export="list"><x-hc.icon name="download" :size="16"/>{{ __('lists.excel') }}</button>@endif
    </div>

    @if($askNote !== '')<p class="hc-hint hc-fw-note" role="status">{{ $askNote }}</p>@endif
    @if($chips !== [])
        <div class="hc-fw-chips" role="group" aria-label="{{ __('hc.filters') }}">
            @foreach($chips as $chip)
                <button type="button" class="hc-fw-chip" wire:key="fw-chip-{{ $chip['key'] }}" wire:click="{{ $chip['call'] }}" data-chip="{{ $chip['key'] }}" aria-label="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}" title="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}">
                    <span>@if($chip['field']){{ $chip['field'] }}: @endif{{ $chip['label'] }}</span><x-hc.icon name="x" :size="14"/></button>
            @endforeach
            @if($chosen > 1)<button type="button" class="hc-fw-link" wire:click="clearFilters">{{ __('hc.clear') }}</button>@endif
        </div>
    @endif

    <div wire:loading.class="opacity-60" wire:target="selectTab, selectPhase, pickStep, showOthers, toggleCity, togglePick, clearFilters, q, askSearch, previousPage, nextPage">
    @if($isMine && $groups === [])
        <x-hc.card :flush="true">
            <x-hc.empty :title="__('follow.board.empty.mine')" icon="task">{{ __('follow.board.empty.'.($chosen > 0 || trim($q) !== '' ? 'filtered' : 'mine_hint')) }}
                <x-slot:action><x-hc.button variant="secondary" wire:click="selectTab('team')">{{ __('follow.board.empty.show_all') }}</x-hc.button></x-slot:action>
            </x-hc.empty>
        </x-hc.card>
    @elseif($isMine)
        {{-- What waits for me, by step; each button opens the window of the step's record, or the page where it is set. --}}
        <x-hc.card :flush="true">
            @foreach($groups as $g)
                <section class="hc-fw-group" wire:key="fw-group-{{ $g['id'] }}" data-group="{{ $g['id'] }}" aria-labelledby="fw-g-{{ $g['id'] }}">
                    <h2 id="fw-g-{{ $g['id'] }}">{{ $g['name'] }} <span>{{ $say('files', $g['total']) }}</span></h2>
                    <div>
                        <ul>
                            @foreach($g['rows'] as $row)
                                <li wire:key="fw-my-{{ $row['id'] }}" data-file="{{ $row['id'] }}">
                                    <div>
                                        <a class="hc-fw-file" href="{{ $file($row) }}" @if($row['state']) title="{{ $row['state'] }}" @endif>@if($row['name'])<b>{{ $row['name'] }}</b> @endif<x-hc.project-number :code="$row['code']" :number="$row['number']"/></a>
                                        <span class="hc-fw-meta">{{ $row['city'] }} · @if($row['responsible']){{ $row['responsible'] }}@else<span class="hc-fw-late">{{ __('follow.board.nobody') }}</span>@endif</span>
                                        @if($row['urgent'])<span class="hc-fw-meta hc-fw-late">{{ __('follow.board.told_tag') }}</span>@endif
                                        @if($row['at']['record'] === 'partial' && $row['at']['hint'])<span class="hc-fw-meta" data-missing>{{ $row['at']['hint'] }}</span>@endif
                                    </div>
                                    <span @class(['hc-fw-wait', 'hc-fw-late' => $row['stuck']]) title="{{ $row['since'] }}">{{ $row['days'] === null ? '—' : $say('since_days', $row['days']) }}</span>
                                    @php $name = $row['action']['label'].': '.$g['name'].$comma.($row['name'] ?? $row['code'].'-'.$row['number']); @endphp
                                    @if(isset($setOn[$row['at']['proof']]))
                                        <x-hc.button variant="secondary" :href="$file($row, $setOn[$row['at']['proof']])" data-act="{{ $row['action']['key'] }}" aria-label="{{ $name }}">{{ $row['action']['label'] }}</x-hc.button>
                                    @else
                                        <x-hc.button variant="secondary" wire:click="toggle({{ $row['id'] }}, {{ $row['at']['id'] }}, false)" wire:loading.attr="disabled" wire:target="toggle" data-act="{{ $row['action']['key'] }}" aria-label="{{ $name }}">{{ $row['action']['label'] }}</x-hc.button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if($g['total'] > count($g['rows']))<button type="button" class="hc-fw-link hc-fw-more" wire:click="openGroup({{ $g['id'] }})">{{ __('follow.board.rest', ['n' => number_format($g['total'] - count($g['rows']))]) }}</button>@endif
                    </div>
                </section>
            @endforeach
        </x-hc.card>
    @else
        <x-hc.card :flush="true">
            <div class="hc-fw-phases" role="group" aria-label="{{ __('follow.board.phases') }}">
                @foreach($phases as $p => $n)
                    <button type="button" wire:click="selectPhase('{{ $p }}')" aria-pressed="{{ $phase === $p ? 'true' : 'false' }}" data-phase="{{ $p }}">{{ $loop->iteration }}. {{ __('follow.phase.'.$p) }} <span class="num">{{ number_format($n) }}</span></button>
                @endforeach
            </div>

            {{-- Wide screens: a column per step, under the band of the role that carries it out; the table scrolls inside this frame. --}}
            <div class="hc-fw-scroll" tabindex="0" role="region" aria-label="{{ __('follow.phase.'.$phase) }}">
                <table class="hc-fw-table">
                    <thead>
                        <tr class="hc-fw-bands">
                            <th scope="col" rowspan="2" class="hc-fw-first">{{ __('follow.board.file') }}</th>
                            <th scope="col" rowspan="2" class="hc-fw-now">{{ __('follow.board.now') }}</th>
                            <th scope="col" rowspan="2" class="hc-fw-since">{{ __('follow.board.since_col') }}</th>
                            @foreach($bands as $b)
                                @if($b['role'] === null)<td colspan="{{ $b['span'] }}" class="is-edge"></td>
                                @else<th scope="colgroup" colspan="{{ $b['span'] }}" @class(['is-edge', 'is-own' => $b['own']])><span>{{ __('admin.bundles.'.$b['role']) }}</span></th>@endif
                            @endforeach
                        </tr>
                        <tr>
                            @foreach($columns as $c)
                                <th scope="col" wire:key="fw-col-{{ $c->id }}" @class(['is-edge' => $c->first, 'is-own' => $c->own])>
                                    @if($c->here > 0 || $step === (string) $c->id)
                                        <button type="button" wire:click="pickStep({{ $c->id }})" aria-pressed="{{ $step === (string) $c->id ? 'true' : 'false' }}" title="{{ __('follow.board.here_hint') }}" data-here="{{ $c->here }}" data-column="{{ $c->id }}"><b>{{ $c->label }}</b><em>{{ __('follow.board.here', ['n' => number_format($c->here)]) }}</em></button>
                                    @else<b>{{ $c->label }}</b>@endif
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($rows as $row)
                        <tr wire:key="fb-{{ $row['id'] }}" data-file="{{ $row['id'] }}">
                            <th scope="row" class="hc-fw-first">
                                <a class="hc-fw-file" href="{{ $file($row) }}" @if($row['state']) title="{{ $row['state'] }}" @endif>@if($row['name'])<b>{{ $row['name'] }}</b> @endif<x-hc.project-number :code="$row['code']" :number="$row['number']"/></a>
                                <span class="hc-fw-meta">{{ $row['city'] }} · @if($row['responsible']){{ $row['responsible'] }}@else<span class="hc-fw-late">{{ __('follow.board.nobody') }}</span>@endif</span>
                                @if($row['urgent'])<span class="hc-fw-meta hc-fw-late">{{ __('follow.board.told_tag') }}</span>@endif
                            </th>
                            <td class="hc-fw-now" data-now="{{ $row['at']['id'] }}"><b>{{ $row['at']['name'] }}</b>@if($row['at']['role'])<span class="hc-fw-meta">{{ __('follow.board.with', ['role' => __('admin.bundles.'.$row['at']['role'])]) }}</span>@endif</td>
                            <td @class(['hc-fw-since', 'hc-fw-late' => $row['stuck']]) title="{{ $row['since'] }}" data-since="{{ $row['days'] }}"><span>@if($row['stuck'])<x-hc.icon name="warning" :size="16"/>@endif{{ $row['days'] === null ? '—' : $say('waiting', $row['days']) }}</span></td>
                            @foreach($row['cells'] as $i => $cell)
                                @php
                                    $pressed = $cell['mark'] === 'done';
                                    $text = $markText[$cell['mark']];
                                    $words = ($columns[$i]->label ?? '').': '.($cell['hint'] ?? __('follow.board.marks.'.$cell['mark'])).($cell['next'] && $cell['mark'] !== 'next' ? $comma.__('follow.board.now') : '');
                                    $class = \Illuminate\Support\Arr::toCssClasses(['hc-fw-mark', 'is-'.$cell['mark']]);
                                @endphp
                                <td @class(['is-edge' => $columns[$i]->first ?? false, 'is-own' => $columns[$i]->own ?? false]) data-step="{{ $cell['id'] }}" data-mark="{{ $cell['mark'] }}">
                                    @if($cell['can'])
                                        <button type="button" class="{{ $class }}" wire:click="toggle({{ $row['id'] }}, {{ $cell['id'] }}, {{ $pressed ? 'true' : 'false' }})" @if($pressed && $cell['no_record']) wire:confirm="{{ __('follow.board.untick_no_record') }}" @endif wire:loading.attr="disabled" wire:target="toggle"
                                            title="{{ $words }}. {{ __('follow.board.'.($pressed ? 'untick' : ($cell['mark'] === 'ask' ? 'confirm' : ($cell['no_record'] ? 'record' : 'tick')))) }}"><i aria-hidden="true">{{ $text }}</i><span class="sr-only">{{ $words }}. {{ __('follow.board.'.($pressed ? 'untick' : ($cell['mark'] === 'ask' ? 'confirm' : ($cell['no_record'] ? 'record' : 'tick')))) }}</span></button>
                                    @elseif($cell['set'])
                                        <a class="{{ $class }}" href="{{ $file($row, $setOn[$cell['set']]) }}" title="{{ $words }}. {{ __('follow.board.act.'.($cell['set'] === 'decision' ? 'decide' : 'choose')) }}"><i aria-hidden="true">{{ $text }}</i><span class="sr-only">{{ $words }}. {{ __('follow.board.act.'.($cell['set'] === 'decision' ? 'decide' : 'choose')) }}</span></a>
                                    @else
                                        <span class="{{ $class }}" title="{{ $words }}"><i aria-hidden="true">{{ $text }}</i><span class="sr-only">{{ $words }}</span></span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Phone: one card per file; its steps open on the project page. --}}
            <ul class="hc-fw-cards">
                @foreach($rows as $row)
                    @php
                        $needed = array_filter($row['cells'], fn ($c) => $c['mark'] !== 'skip');
                        $ready = count(array_filter($needed, fn ($c) => $c['mark'] === 'done'));
                    @endphp
                    <li wire:key="fc-{{ $row['id'] }}" data-card="{{ $row['id'] }}">
                        <a href="{{ $file($row) }}">
                            <span class="hc-fw-card-head"><span><b>{{ $row['name'] ?? '' }}</b> <x-hc.project-number :code="$row['code']" :number="$row['number']"/> <span class="hc-fw-meta">{{ $row['city'] }}</span></span>
                                <span @class(['hc-fw-wait', 'hc-fw-late' => $row['stuck']])>{{ $row['days'] === null ? '' : $say('waiting', $row['days']) }}</span></span>
                            <span>{{ $row['urgent'] ? __('follow.board.told_tag') : $row['at']['name'] }}@if($row['at']['role']) <span class="hc-fw-meta">({{ __('admin.bundles.'.$row['at']['role']) }})</span>@endif</span>
                            @if($row['at']['hint'])<span class="hc-fw-meta">{{ $row['at']['hint'] }}</span>@endif
                            <span class="hc-progress" aria-hidden="true"><span style="width: {{ $needed === [] ? 0 : round($ready / count($needed) * 100) }}%"></span></span>
                            <span class="hc-fw-meta">{{ __('follow.board.in_phase', ['done' => $ready, 'total' => count($needed), 'phase' => __('follow.phase.'.$phase)]) }} · {{ $row['responsible'] ?? __('follow.board.nobody') }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>

            @if($rows === [])<x-hc.empty :title="__('follow.board.empty.files')" icon="task">{{ __('follow.board.empty.'.($step === '' ? 'phase' : 'step')) }}</x-hc.empty>@endif
            @if($elsewhere > 0)<p class="hc-fw-elsewhere"><button type="button" class="hc-fw-link" wire:click="showOthers(true)" data-others="{{ $elsewhere }}">{{ __('follow.board.others', ['n' => number_format($elsewhere)]) }}</button></p>@endif

            @if($pages > 1)
                <div class="hc-pagination">
                    <span>{{ __('hc.page', ['page' => $page, 'pages' => $pages]) }}</span>
                    <div class="hc-fw-pages">
                        @if($page > 1)<x-hc.button variant="secondary" wire:click="previousPage">{{ __('hc.previous') }}</x-hc.button>@endif
                        @if($page < $pages)<x-hc.button variant="secondary" wire:click="nextPage">{{ __('hc.next') }}</x-hc.button>@endif
                    </div>
                </div>
            @endif
        </x-hc.card>
    @endif

    @if(! $isMine)
        <div class="hc-fw-foot">
            @if(! $isMine)
                <details wire:ignore.self><summary>{{ __('follow.board.legend.title') }}</summary>
                    <p>{{ __('follow.board.intro') }}</p>
                    <ul>
                        <li><span class="hc-fw-mark is-next" aria-hidden="true"><i>{{ $markText['next'] }}</i></span> {{ __('follow.board.legend.next') }}</li>
                        <li><span class="hc-fw-mark is-done" aria-hidden="true"><i>{{ $markText['done'] }}</i></span> {{ __('follow.status.done') }}</li>
                        <li><span class="hc-fw-mark is-open" aria-hidden="true"><i>{{ $markText['open'] }}</i></span> {{ __('follow.status.open') }}</li>
                        <li><span class="hc-fw-mark is-partial" aria-hidden="true"><i>{{ $markText['partial'] }}</i></span> {{ __('follow.board.legend.partial') }}</li>
                        <li><span class="hc-fw-mark is-ask" aria-hidden="true"><i>{{ $markText['ask'] }}</i></span> {{ __('follow.board.legend.ask') }}</li>
                        <li><span class="hc-fw-mark is-later" aria-hidden="true"><i>{{ $markText['later'] }}</i></span> {{ __('follow.board.legend.later') }}</li>
                        <li><span class="hc-fw-mark is-skip" aria-hidden="true"><i>{{ $markText['skip'] }}</i></span> {{ __('follow.board.legend.skip') }}</li>
                    </ul>
                </details>
            @endif
        </div>
    @endif
    </div>

    @if($proofWindow)@include('partials.proof-window', ['texts' => 'follow.proof'])@endif
</div>
