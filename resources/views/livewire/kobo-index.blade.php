{{--
    X17.3.3: the visit forms in the new list look (<x-list.plain>). Four parts as tabs: the forms (the arrow, or a press on a phone card, opens the
    answers under the row), the results, the forms to review and the visitor names (these last two are read, so they have no search and no conditions).
--}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $label = fn (string $group, ?string $value) => $value === null ? '' : (trans()->has('kobo.'.$group.'.'.$value) ? __('kobo.'.$group.'.'.$value) : $value);
    $look = ['imported' => ['icon' => 'check', 'tone' => null], 'error' => ['icon' => 'warning', 'tone' => 'danger'], 'deleted' => ['icon' => 'x', 'tone' => null], 'reviewed' => ['icon' => 'copy', 'tone' => null]];
    $state = fn (string $s) => ['text' => $label('states', $s), 'tone' => in_array($s, ['resolved', 'confirmed'], true) ? 'ok' : null, 'icon' => in_array($s, ['resolved', 'confirmed'], true) ? 'check' : 'clock'];
    $forms = $tab === 'submissions';
    $answers = $tab === 'results' && $mode === 'answers';
    $data = in_array($tab, ['submissions', 'results'], true);
    $columns = [];
    if ($forms) {
        $columns = ['beneficiary' => ['label' => __('hc.beneficiary'), 'kind' => 'text'], 'number' => ['label' => __('hc.number'), 'kind' => 'text'], 'form' => ['label' => __('kobo.form'), 'kind' => 'text', 'filter' => $menus['form']],
            'stage' => ['label' => __('kobo.stage'), 'kind' => 'text'], 'date' => ['label' => __('kobo.date'), 'kind' => 'date', 'filter' => $menus['date']], 'visitors' => ['label' => __('kobo.visitors'), 'kind' => 'text'],
            'status' => ['label' => __('kobo.status'), 'kind' => 'text', 'filter' => $menus['status']]];
    } elseif ($answers) {
        foreach (['person', 'number', 'subcategory', 'career', 'stage', 'date'] as $c) {
            $columns[$c] = ['label' => __('kobo.context.'.$c), 'kind' => $c === 'date' ? 'date' : 'text', 'filter' => $c === 'date' ? $menus['date'] : null];
        }
        foreach (array_values($results['columns']) as $i => $title) {
            $columns['a'.$i] = ['label' => \Illuminate\Support\Str::limit($title, 60), 'kind' => 'text'];
        }
    }
    $total = $listBar['total'];
    $count = fn (string $part) => trans_choice('kobo.counts.'.$part, $total, ['count' => number_format($total)]);
    $analyzeUrl = \App\Support\SmartSearch::analyzeUrl(auth()->user(), 'search_kobo');
    $offline = route('offline.visits', ['locale' => $locale]);
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :data-file-order="$fileOrder" :bar="$listBar" :all="__('kobo.all_titles.'.$tab)" :noun="__('kobo.nouns.'.$tab)" :tab-in-title="false" :count="$count($tab === 'results' ? 'submissions' : $tab)"
    :rows="$forms ? $submissions : null" :total="$total" :columns="$columns" :sort="$sortKey" :dir="$sortDir" toggle="toggleFilterValue" :search-model="$data ? 'search' : ''" :hint="$listBar['placeholder']"
    :table="$forms ? 'mon-table mon-forms' : 'mon-table mon-answers'" class="mon-kobo" :tabs-label="__('kobo.title')" :empty-title="__('kobo.none')" :empty-text="__('kobo.none_hint')" empty-icon="clipboard">
    <x-slot:actions>
        {{-- A new visit starts with its project, found by its number or the beneficiary's name. --}}
        @if($canAdd)<livewire:project-picker target="kobo.visit.create" capability="visits.manage" :label="__('kobo.new_visit')" key="kobo-new-visit"/>@endif
    </x-slot:actions>
    <x-slot:own>
        @include('smart-search.analyze-button', ['ds' => 'search_kobo'])
        <a class="hc-l-btn" href="{{ $offline }}" data-offline-link><x-hc.icon name="globe" :size="18"/>{{ __('offline.page.link') }}</a>
    </x-slot:own>
    <x-slot:menu>
        @if($analyzeUrl !== null)<a role="menuitem" href="{{ $analyzeUrl }}"><x-hc.icon name="chart" :size="18"/>{{ __('smart.analyze') }}</a>@endif
        <a role="menuitem" href="{{ $offline }}"><x-hc.icon name="globe" :size="18"/>{{ __('offline.page.link') }}</a>
    </x-slot:menu>
    @if($tab === 'results')
        <x-slot:views>
            <div class="hc-ss-modes" role="group" aria-label="{{ __('visits.results.view') }}">
                <button type="button" class="hc-chip" wire:click="$set('mode', 'counts')" aria-pressed="{{ $mode === 'counts' ? 'true' : 'false' }}">{{ __('kobo.mode_counts') }}</button>
                <button type="button" class="hc-chip" wire:click="$set('mode', 'answers')" aria-pressed="{{ $answers ? 'true' : 'false' }}">{{ __('kobo.mode_answers') }}</button>
            </div>
        </x-slot:views>
    @endif
    @if($data)
        <x-slot:filters><x-list.panel-filters :filters="$this->panelFilters()"/></x-slot:filters>
    @endif
    <x-slot:notes>
        @if($answers)<p class="hc-l-note">{{ __('kobo.rows', ['count' => number_format(count($results['rows'])), 'columns' => count($results['columns'])]) }}@if(count($results['rows']) > 300) · {{ __('kobo.first_rows') }}@endif</p>
        @elseif($tab === 'results')<p class="hc-l-note">{{ __('kobo.confirmed', ['count' => number_format($results['submissions'])]) }}</p>@endif
    </x-slot:notes>

    @if($forms)
        <x-slot:lead><th scope="col" class="mon-toggle"><span class="sr-only">{{ __('kobo.answers') }}</span></th></x-slot:lead>
        @if($manageCities !== [])
            <x-slot:last><th scope="col" class="mon-end"><span class="sr-only">{{ __('queues.actions') }}</span></th></x-slot:last>
        @endif
        @foreach($submissions as $s)
            @php
                $on = $open === (int) $s->id;
                $who = $s->person ?: ($s->form_name ?: '—'); // a form without a known person is called by its own name
                $visit = $s->project_id && $s->local_table ? route('kobo.visit.show', ['locale' => $locale, 'submission' => $s->id]) : null;
                $stage = $s->visit_number ?: ($s->visit_kind ? __('kobo.types.opening') : '');
                $kind = implode(' · ', array_filter([$s->visit_type ? __('kobo.types.'.$s->visit_type) : '', $label('categories', $s->visit_category)]));
                $visitors = $s->visitors ? implode($en ? ', ' : '، ', $s->visitors) : '—';
            @endphp
            <tbody wire:key="ks-{{ $s->id }}" @class(['mon-group', 'is-open' => $on])>
                <tr class="mon-row">
                    <td class="mon-toggle"><button type="button" class="hc-icon-btn" wire:click="show({{ $s->id }})" aria-expanded="{{ $on ? 'true' : 'false' }}" aria-label="{{ $on ? __('kobo.hide') : __('kobo.answers') }}: {{ $who }}" data-answers="{{ $s->id }}"><x-hc.icon name="chevron" class="mon-chev"/></button></td>
                    <td class="is-title">
                        @if($visit)<a class="row-link" href="{{ $visit }}"><span>{{ $who }}</span></a>@else<span class="hc-l-text mon-name">{{ $who }}</span>@endif
                        <button type="button" class="hc-l-sub hc-l-all" wire:click="show({{ $s->id }})" aria-expanded="{{ $on ? 'true' : 'false' }}"><span class="sr-only">{{ __('kobo.answers') }}: {{ $who }} </span>@foreach(array_values(array_filter([$s->project_id ? $s->number : '', $stage, $s->day])) as $i => $w)@if($i > 0) • @endif<bdi>{{ $w }}</bdi>@endforeach</button>
                    </td>
                    <td data-label="{{ __('hc.number') }}">@if($s->project_id)<a class="row-link ltr" href="{{ route('projects.show', ['locale' => $locale, 'project' => $s->project_id]) }}">{{ $s->number }}</a>@else<span class="hc-l-none">—</span>@endif</td>
                    <td class="mon-long" data-label="{{ __('kobo.form') }}"><span class="hc-l-text" title="{{ $s->form_name }}{{ $kind === '' ? '' : ' · '.$kind }}">{{ $s->form_name }}@if($kind !== '') <span class="hc-l-none">· {{ $kind }}</span>@endif</span></td>
                    <td class="mon-nowrap" data-label="{{ __('kobo.stage') }}">{{ $stage ?: '—' }}</td>
                    <td class="mon-nowrap" data-label="{{ __('kobo.date') }}"><span class="num">{{ $s->day ?? '—' }}</span></td>
                    <td data-label="{{ __('kobo.visitors') }}"><span class="hc-l-text" title="{{ $visitors }}">{{ $visitors }}</span></td>
                    <td class="is-state"><x-list.row-state :cell="['text' => __('kobo.statuses.'.$s->status)] + ($look[$s->status] ?? ['tone' => null])"/></td>
                    @if($manageCities !== [])
                        <td class="mon-end">@if($visit && in_array((int) $s->city_id, $manageCities, true))<a class="hc-l-btn" href="{{ $visit }}" data-row-action="edit">{{ __('kobo.edit') }}</a>@endif</td>
                    @endif
                </tr>
                @if($on && $detail)
                    <tr class="mon-detail"><td colspan="{{ count($columns) + 1 + ($manageCities !== [] ? 1 : 0) }}">
                        {{-- What a phone card leaves out. --}}
                        <p class="hc-l-phone mon-facts">{{ $s->form_name }}@if($kind !== '') · {{ $kind }}@endif · {{ __('kobo.visitors') }}: {{ $visitors }}@if($s->project_id) · <a class="ltr" href="{{ route('projects.show', ['locale' => $locale, 'project' => $s->project_id]) }}">{{ $s->number }}</a>@endif</p>
                        @if($detail->error_message)<x-hc.alert type="danger" :title="__('kobo.error')">{{ $detail->error_message }}</x-hc.alert>@endif
                        <p class="hc-l-note">{{ __('kobo.submitted', ['by' => $detail->submitted_by ?: '—', 'at' => substr((string) $detail->submitted_at, 0, 16)]) }}</p>
                        @unless($detail->known_form)<p class="hc-l-note">{{ __('kobo.unknown_form') }}</p>@endunless
                        <div class="mon-sections">
                            @foreach($detail->answers as $section)
                                <div><h3>{{ $section['section'] }}</h3>
                                    <dl>@foreach($section['items'] as $item)<div><dt>{{ $item['label'] }}</dt><dd>{{ $item['value'] }}</dd></div>@endforeach</dl></div>
                            @endforeach
                        </div>
                        @if($visit)<a class="hc-l-btn" href="{{ $visit }}">{{ in_array((int) $s->city_id, $manageCities, true) ? __('kobo.edit') : __('kobo.open') }}</a>@endif
                    </td></tr>
                @endif
            </tbody>
        @endforeach
    @elseif($answers)
        <tbody>
        @foreach(array_slice($results['rows'], 0, 300) as $r)
            <tr wire:key="ka-{{ $r['id'] }}" x-data="{ all: false }" data-row="{{ $r['id'] }}" :class="{ 'is-all': all, 'is-picked': isOn('{{ $r['id'] }}') }">
                @if($picks)<x-list.tick :id="$r['id']" :name="$r['context']['person'] ?? ''"/>@endif
                <td class="is-title"><span class="hc-l-text mon-name">{{ $r['context']['person'] ?? '—' }}</span><x-list.phone-all :words="[$r['context']['number'], $r['context']['date'] ?? '']" :name="$r['context']['person'] ?? ''"/></td>
                <td class="is-rest" data-label="{{ __('kobo.context.number') }}"><a class="row-link ltr" href="{{ route('projects.show', ['locale' => $locale, 'project' => $r['project_id']]) }}">{{ $r['context']['number'] }}</a></td>
                @foreach(['subcategory', 'career'] as $c)<td class="is-rest mon-words" data-label="{{ __('kobo.context.'.$c) }}">{{ $r['context'][$c] ?? '—' }}</td>@endforeach
                <td class="is-state">{{ $r['context']['stage'] ?? '—' }}</td>
                <td class="is-rest mon-nowrap" data-label="{{ __('kobo.context.date') }}">{{ $r['context']['date'] ?? '—' }}</td>
                @foreach($results['columns'] as $key => $title)<td class="is-rest mon-wide" data-label="{{ $title }}"><span class="hc-l-text" title="{{ $r['answers'][$key] ?? '' }}">{{ $r['answers'][$key] ?? '' }}</span></td>@endforeach
            </tr>
        @endforeach
        </tbody>
    @endif

    @unless($forms || $answers)
        <x-slot:body>
            <div class="mon-body" wire:loading.class="is-busy">
            @if($tab === 'results')
                @forelse($results['questions'] as $qi => $q)
                    @php $max = max(1, ...array_column($q['options'], 'count')); @endphp
                    <section class="mon-part" wire:key="kq-{{ $qi }}">
                        <h2>{{ $q['title'] }}</h2>
                        <p class="hc-l-note">{{ ($q['multiple'] ? __('kobo.multiple').' · ' : '').__('kobo.answered', ['answered' => $q['answered'], 'blank' => $q['blank']]) }}</p>
                        <ul class="mon-bars">
                            @foreach($q['options'] as $o)
                                <li @class(['is-most' => $o['count'] === $max])><span>{{ $o['label'] }}</span><span class="mon-bar" aria-hidden="true"><i style="width: {{ round($o['count'] / $max * 100) }}%"></i></span><b class="num">{{ number_format($o['count']) }}</b></li>
                            @endforeach
                        </ul>
                    </section>
                @empty
                    <x-hc.empty :title="__('kobo.none')" icon="clipboard">{{ __('kobo.none_hint') }}</x-hc.empty>
                @endforelse
            @elseif($tab === 'reviews')
                <section class="mon-part">
                    <h2>{{ __('kobo.conflicts', ['count' => $conflicts->count()]) }}</h2>
                    <p class="hc-l-note">{{ __('kobo.conflicts_hint') }}</p>
                    @forelse($conflicts as $k)
                        <details class="mon-case" wire:key="kc-{{ $k->id }}" @if($k->state !== 'resolved') open @endif>
                            <summary>
                                <x-list.row-state :cell="$state((string) $k->state)"/>
                                @if($k->decision)<span>{{ $label('decisions', $k->decision) }}</span>@endif
                                <strong>{{ $k->form_name }}</strong>
                                @if($k->project_id)<a class="ltr" href="{{ route('projects.show', ['locale' => $locale, 'project' => $k->project_id]) }}">{{ $k->number }}</a>@endif
                                <span class="hc-l-none">{{ __('kobo.differences', ['count' => count($k->differences)]) }}</span>
                            </summary>
                            @if($k->reason)<p><b>{{ __('kobo.reason') }}:</b> {{ $k->reason }} <span class="hc-l-none">— {{ $k->decided_by_name }} {{ substr((string) $k->decided_at, 0, 16) }}</span></p>@endif
                            @if($k->differences)
                                <div class="mon-scroll"><table class="hc-table stack mon-plain" data-smart="off">
                                    <thead><tr><th scope="col">{{ __('kobo.question') }}</th><th scope="col">{{ __('kobo.incoming') }}</th><th scope="col">{{ __('kobo.existing') }}</th></tr></thead>
                                    <tbody>@foreach($k->differences as $d)<tr><td data-label="{{ __('kobo.question') }}">{{ $d['label'] }}</td><td data-label="{{ __('kobo.incoming') }}">{{ $d['incoming'] ?? __('kobo.missing') }}</td><td data-label="{{ __('kobo.existing') }}">{{ $d['existing'] ?? __('kobo.missing') }}</td></tr>@endforeach</tbody>
                                </table></div>
                            @endif
                            @if($k->history->isNotEmpty())
                                <ul class="hc-l-none">@foreach($k->history as $h)<li>{{ substr((string) $h->recorded_at, 0, 16) }} · {{ $h->actor_name ?: '—' }} · {{ $label('events', $h->event) }}@if($h->decision) · {{ $label('decisions', $h->decision) }}@endif @if($h->reason) — {{ $h->reason }}@endif</li>@endforeach</ul>
                            @endif
                        </details>
                    @empty
                        <p class="hc-l-note">{{ __('kobo.no_conflicts') }}</p>
                    @endforelse
                </section>
                <section class="mon-part">
                    <h2>{{ __('kobo.person_reviews', ['count' => $reviews->count()]) }}</h2>
                    <p class="hc-l-note">{{ __('kobo.person_reviews_hint') }}</p>
                    @forelse($reviews as $r)
                        <div class="mon-case" wire:key="kr-{{ $r->id }}">
                            <div class="mon-case-head">
                                <x-list.row-state :cell="$state((string) $r->state)"/>
                                <strong>{{ __('kobo.kobo_name') }}: {{ $r->kobo_name ?: '—' }}</strong>
                                @if($r->project_id)<a class="ltr" href="{{ route('projects.show', ['locale' => $locale, 'project' => $r->project_id]) }}">{{ $r->number }}</a>@endif
                                <span class="hc-l-none">{{ $r->form_name }} · {{ substr((string) $r->submitted_at, 0, 10) }}</span>
                            </div>
                            <p><b>{{ __('kobo.chosen') }}:</b> {{ $r->chosen ?? __('kobo.not_chosen') }}</p>
                            @if($r->candidates->isNotEmpty())<p class="hc-l-none">{{ __('kobo.candidates') }}: {{ $r->candidates->map(fn ($c) => $c->name.($c->role ? ' ('.$c->role.')' : ''))->implode($en ? ', ' : '، ') }}</p>@endif
                            @foreach($r->history as $h)<p class="hc-l-none">{{ substr((string) $h->recorded_at, 0, 16) }} · {{ $h->actor_name ?: '—' }} · {{ $h->decision }}@if($h->reason) — {{ $h->reason }}@endif</p>@endforeach
                        </div>
                    @empty
                        <p class="hc-l-note">{{ __('kobo.no_reviews') }}</p>
                    @endforelse
                </section>
            @else
                <section class="mon-part">
                    <h2>{{ __('kobo.mappings', ['count' => $visitors['mappings']->count()]) }}</h2>
                    <p class="hc-l-note">{{ __('kobo.mappings_hint') }}</p>
                    <div class="mon-scroll"><table class="hc-table stack mon-plain">
                        <thead><tr><th scope="col">{{ __('kobo.kobo_name') }}</th><th scope="col">{{ __('kobo.display_name') }}</th><th scope="col">{{ __('kobo.account') }}</th><th scope="col">{{ __('kobo.form') }}</th></tr></thead>
                        <tbody>@forelse($visitors['mappings'] as $m)
                            <tr @class(['is-off' => ! $m->is_active])><td data-label="{{ __('kobo.kobo_name') }}"><bdi>{{ $m->kobo_name }}</bdi> <span class="hc-l-none">{{ $m->city_code }}</span></td>
                                <td data-label="{{ __('kobo.display_name') }}">@if($m->is_ignored)<x-list.row-state :cell="['text' => __('kobo.ignored'), 'tone' => null, 'icon' => 'eye-off']"/>@else{{ $m->display_name ?: '—' }}@endif</td>
                                <td data-label="{{ __('kobo.account') }}"><bdi>{{ $m->username ?? '—' }}</bdi></td>
                                <td data-label="{{ __('kobo.form') }}">{{ $m->form_uid ? ($m->form_name ?? $m->form_uid) : __('kobo.all_forms') }}</td></tr>
                        @empty<tr><td colspan="4">{{ __('kobo.none') }}</td></tr>@endforelse</tbody>
                    </table></div>
                </section>
                <section class="mon-part">
                    <h2>{{ __('kobo.unlinked', ['count' => $visitors['unlinked']->count()]) }}</h2>
                    <p class="hc-l-note">{{ __('kobo.unlinked_hint') }}</p>
                    <div class="mon-scroll"><table class="hc-table stack mon-plain">
                        <thead><tr><th scope="col">{{ __('kobo.display_name') }}</th><th scope="col">{{ __('hc.city') }}</th><th scope="col" class="num">{{ __('kobo.visits') }}</th></tr></thead>
                        <tbody>@forelse($visitors['unlinked'] as $u)<tr><td data-label="{{ __('kobo.display_name') }}">{{ $u->display_name ?: '—' }}</td><td data-label="{{ __('hc.city') }}">{{ $u->city_code }}</td><td data-label="{{ __('kobo.visits') }}" class="num">{{ $u->visits }}</td></tr>
                        @empty<tr><td colspan="3">{{ __('kobo.none') }}</td></tr>@endforelse</tbody>
                    </table></div>
                </section>
            @endif
            </div>
        </x-slot:body>
    @endunless

    <x-slot:foot><p class="hc-l-note">{{ __('kobo.read_only') }}</p></x-slot:foot>
</x-list.plain>
