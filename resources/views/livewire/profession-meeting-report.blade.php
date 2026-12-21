@php
    $locale = app()->getLocale();
    $dropdowns = [
        'years' => ['label' => __('field.meeting.year'), 'options' => $yearOptions->mapWithKeys(fn ($y) => [(int) $y => (string) $y])->all(), 'chosen' => $chosenYears, 'all' => __('field.meeting.all_years')],
        'careers' => ['label' => __('field.meeting.career'), 'options' => $careerNames, 'chosen' => $chosenCareers, 'all' => __('field.meeting.all_careers')],
    ];
    if ($permitted->count() > 1) {
        $dropdowns['cities'] = ['label' => __('hc.cities'), 'options' => $cityNames, 'chosen' => $chosenCities, 'all' => __('hc.list_bar.all_cities')];
    }
    $chips = [];
    foreach ($dropdowns as $group => $d) {
        foreach ($d['chosen'] as $id) {
            isset($d['options'][$id]) && $chips[] = ['group' => $group, 'id' => $id, 'label' => $d['label'], 'text' => $d['options'][$id]];
        }
    }
@endphp
<div class="hc-meeting-report">
    <div class="hc-page-head"><div><h1>{{ __('field.meeting.report') }}</h1><p>{{ __('field.meeting.report_intro') }}</p></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <x-hc.button variant="secondary" icon="arrow" :href="route('meetings.index', ['locale' => $locale])">{{ __('field.meeting.back') }}</x-hc.button>
            @foreach(['excel' => 'meetings.report.export', 'pdf' => 'meetings.report.print'] as $format => $exportRoute)
                @php
                    $exportQuestion = $format === 'pdf' ? $reportQuestion : $chartQuestion;
                @endphp
                <div class="hc-filter-add" x-data="{ open: false }" x-on:click.outside="open = false"
                    x-on:keydown.escape.stop="if (open) { open = false; $refs.trigger.focus() }">
                    <x-hc.button type="button" variant="secondary" :icon="$format === 'pdf' ? 'file' : 'download'" x-ref="trigger"
                        aria-controls="meeting-export-{{ $format }}" x-bind:aria-expanded="open" x-on:click="open = !open">{{ __('field.meeting.'.($format === 'pdf' ? 'export_pdf' : 'export')) }}</x-hc.button>
                    <div class="hc-dropdown" id="meeting-export-{{ $format }}" x-show="open" x-cloak>
                        @foreach(['export_question' => $exportQuestion ? ['question' => $exportQuestion->number] : null, 'export_full_report' => []] as $label => $selection)
                            @continue($selection === null)
                            <a href="{{ route($exportRoute, ['locale' => $locale] + $selection + $exportQuery) }}"
                                @if($format === 'pdf') target="_blank" rel="noopener" @else download @endif
                                x-on:click="open = false">{{ __('field.meeting.'.$label) }}</a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div></div>

    <x-hc.card style="margin-block-end:16px">
        @php
            $activeFilters = count($chips) + ($from !== '' ? 1 : 0) + ($to !== '' ? 1 : 0);
        @endphp
        <div class="hc-list-bar" x-data="{ filters: false }">
            {{-- Phones: the filters fold behind one button, so the figures are on the first screen. --}}
            <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm hc-meeting-filters-toggle" x-on:click="filters = !filters"
                x-bind:aria-expanded="filters ? 'true' : 'false'" aria-controls="meeting-report-filters">
                <x-hc.icon name="filter" :size="16"/>{{ __('hc.filters') }}@if($activeFilters > 0) <span class="hc-meeting-filter-count num">{{ $activeFilters }}</span>@endif <span aria-hidden="true">▾</span>
            </button>
            <div class="hc-data-bar hc-meeting-report-filters" id="meeting-report-filters" x-bind:class="{ 'is-open': filters }">
                @foreach($dropdowns as $group => $d)
                    <div class="hc-filter-add" x-data="{ open: false, q: '' }" @click.outside="open = false" @keydown.escape.stop="open = false" wire:key="dd-{{ $group }}">
                        <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="true" aria-controls="rep-{{ $group }}" data-open="{{ $group }}">
                            {{ $d['label'] }}: {{ $d['chosen'] === [] ? $d['all'] : (count($d['chosen']) === 1 ? ($d['options'][$d['chosen'][0]] ?? '—') : __('field.meeting.chosen_count', ['count' => count($d['chosen'])])) }} <span aria-hidden="true">▾</span>
                        </button>
                        <div id="rep-{{ $group }}" class="hc-dropdown hc-city-menu" x-show="open" x-cloak role="group" aria-label="{{ $d['label'] }}">
                            @if(count($d['options']) > 8)
                                <input type="search" class="hc-input" x-model="q" placeholder="{{ __('hc.search') }}" aria-label="{{ __('hc.search') }}" style="margin-block-end:6px">
                            @endif
                            @forelse($d['options'] as $id => $text)
                                <label class="hc-city-check" wire:key="{{ $group }}-{{ $id }}" x-show="q === '' || @js(mb_strtolower($text)).includes(q.toLowerCase())">
                                    <input type="checkbox" @checked(in_array($id, $d['chosen'], true)) wire:click="toggle('{{ $group }}', {{ (int) $id }})"> <span>{{ $text }}</span>
                                </label>
                            @empty
                                <p class="muted" style="padding:6px 10px">{{ __('field.meeting.report_none') }}</p>
                            @endforelse
                        </div>
                    </div>
                @endforeach
                <label class="hc-field">
                    <span>{{ __('field.meeting.report_date_from') }}</span>
                    <input type="date" class="hc-input hc-meeting-report-date" wire:model.live="from">
                </label>
                <label class="hc-field">
                    <span>{{ __('field.meeting.report_date_to') }}</span>
                    <input type="date" class="hc-input hc-meeting-report-date" wire:model.live="to">
                </label>
                @if($permitted->count() > 1)
                    <label class="hc-meeting-compare-toggle"><input type="checkbox" wire:model.live="compare" style="width:20px;height:20px"> {{ __('field.meeting.compare_cities') }}</label>
                    @if($compare)
                        @foreach([0, 1] as $side)
                            <label class="hc-field" wire:key="compare-side-{{ $side }}">
                                <span>{{ __('field.meeting.compare_city_'.$side) }}</span>
                                <select class="hc-select" x-on:change="$wire.setPair({{ $side }}, Number($el.value))">
                                    <option value="0">—</option>
                                    @foreach($cityNames as $id => $name)
                                        <option value="{{ $id }}" @selected($pairChosen[$side] === (int) $id)>{{ $name }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endforeach
                    @endif
                @endif
            </div>
            @if($chips !== [] || $from !== '' || $to !== '')
                <div class="hc-applied" role="group" aria-label="{{ __('hc.filters') }}">
                    @foreach($chips as $chip)
                        <span class="hc-filter-chip" wire:key="chip-{{ $chip['group'] }}-{{ $chip['id'] }}">
                            <span class="hc-filter-chip-main"><span class="hc-filter-chip-field">{{ $chip['label'] }}:</span> <span>{{ $chip['text'] }}</span></span>
                            <button type="button" class="hc-filter-chip-x" wire:click="toggle('{{ $chip['group'] }}', {{ $chip['id'] }})" aria-label="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}" title="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}"><x-hc.icon name="x" :size="14"/></button>
                        </span>
                    @endforeach
                    <x-hc.button variant="ghost" size="sm" icon="x" wire:click="clearFilters">{{ __('hc.clear') }}</x-hc.button>
                </div>
            @endif
        </div>
    </x-hc.card>
    @php
        $sections = array_values(array_filter([
            ['id' => 'report-summary', 'title' => __('field.meeting.nav_summary'), 'count' => (int) $totals->meetings],
            $compare && $comparison ? ['id' => 'report-compare', 'title' => __('field.meeting.compare_cities'), 'count' => null] : null,
            ['id' => 'report-questions', 'title' => __('field.meeting.question_results'), 'count' => $reportQuestions->count()],
            ['id' => 'report-careers', 'title' => __('field.meeting.per_career'), 'count' => $perCareer->count()],
            ['id' => 'report-interests', 'title' => __('field.meeting.interests'), 'count' => collect($interests)->sum('count')],
            ['id' => 'report-answers', 'title' => __('field.meeting.answers'), 'count' => $questions->count()],
        ]));
    @endphp
    {{-- The page is long: its sections in a list that follows the reader (side rail on desktop, a row of chips under the header on phones). --}}
    <div class="hc-guided hc-meeting-report-guided">
    <aside class="hc-guided-rail" aria-label="{{ __('field.meeting.nav_title') }}"
        x-data="{ active: 'report-summary', init() { const io = new IntersectionObserver(es => es.forEach(e => { if (e.isIntersecting) this.active = e.target.id }), { rootMargin: '-25% 0px -65% 0px' }); this.$root.parentElement.querySelectorAll('.hc-meeting-report-part').forEach(s => io.observe(s));
                this.$watch('active', id => { const list = this.$el.querySelector('.hc-guided-steps'); if (list.scrollWidth > list.clientWidth) list.querySelector('[href=\'#' + id + '\']')?.scrollIntoView({ block: 'nearest', inline: 'center' }) }) },
            go(id) { const s = document.getElementById(id); if (! s) return; s.scrollIntoView({ behavior: 'smooth', block: 'start' }); this.active = id } }">
        <p class="hc-guided-head">{{ __('field.meeting.nav_title') }}</p>
        <ol class="hc-guided-steps">
            @foreach($sections as $index => $section)
                <li wire:key="report-nav-{{ $section['id'] }}"><a href="#{{ $section['id'] }}" class="hc-guided-step" x-on:click.prevent="go('{{ $section['id'] }}')" x-bind:aria-current="active === '{{ $section['id'] }}' ? 'step' : null">
                    <span class="n num">{{ $index + 1 }}</span><span class="t">{{ $section['title'] }}</span>@if($section['count'] !== null)<span class="c num">{{ number_format($section['count']) }}</span>@endif</a></li>
            @endforeach
        </ol>
    </aside>
    <div class="hc-guided-form">
    <section id="report-summary" class="hc-meeting-report-part" aria-label="{{ __('field.meeting.nav_summary') }}">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:12px;margin-block-end:16px">
        <x-hc.stat :label="__('field.meeting.stat_meetings')" :value="number_format($totals->meetings)"/>
        <x-hc.stat :label="__('field.meeting.invited')" :value="number_format($totals->invited)"/>
        <x-hc.stat :label="__('field.meeting.attendance')" :value="number_format($totals->attending)"/>
        <x-hc.stat :label="__('field.meeting.absent')" :value="number_format($totals->absent)"/>
    </div>
    @if($drafts > 0)<x-hc.alert type="info" style="margin-block-end:16px">{{ __('field.meeting.drafts_note', ['count' => $drafts]) }}</x-hc.alert>@endif
    </section>
    @if($compare && $permitted->count() > 1)
        @if($comparison === null)
            <x-hc.alert type="warning" style="margin-block-end:16px">{{ __('field.meeting.compare_pick') }}</x-hc.alert>
        @else
            @php
                [$cityA, $cityB] = $comparison['cities'];
                [$totalA, $totalB] = $comparison['totals'];
                $compareRows = ['stat_meetings' => 'meetings', 'invited' => 'invited', 'attendance' => 'attending', 'absent' => 'absent'];
            @endphp
            <x-hc.card id="report-compare" class="hc-meeting-compare hc-meeting-report-part" style="margin-block-end:16px">
                <h2 class="hc-h2">{{ __('field.meeting.compare_title', ['a' => $cityA->name, 'b' => $cityB->name]) }}</h2>
                <p class="hc-hint">{{ __('field.meeting.compare_hint') }}</p>
                <div class="hc-table-wrap"><table class="hc-table hc-meeting-count-table">
                    <thead><tr><th scope="col">{{ __('field.meeting.item') }}</th><th scope="col">{{ $cityA->name }}</th><th scope="col">{{ $cityB->name }}</th><th scope="col">{{ __('field.meeting.difference') }}</th></tr></thead>
                    <tbody>
                        @foreach($compareRows as $label => $field)
                            @php
                                $gap = (int) $totalA->{$field} - (int) $totalB->{$field};
                            @endphp
                            <tr><td>{{ __('field.meeting.'.$label) }}</td><td><span class="num">{{ number_format($totalA->{$field}) }}</span></td><td><span class="num">{{ number_format($totalB->{$field}) }}</span></td>
                                <td><bdi class="num">{{ $gap > 0 ? '+' : '' }}{{ number_format($gap) }}</bdi></td></tr>
                        @endforeach
                    </tbody>
                </table></div>
            </x-hc.card>
        @endif
    @endif

    <x-hc.card id="report-questions" class="hc-meeting-chart-card hc-meeting-report-part" style="margin-block-end:16px">
        <h2 class="hc-h2">{{ __('field.meeting.question_results') }}</h2>
        @if($reportQuestion)
            <label class="hc-field">
                <span>{{ __('field.meeting.chart_question') }}</span>
                <select class="hc-select" wire:key="report-question-{{ $reportQuestion->number }}"
                    x-on:change="$wire.set('question', Number($el.value))">
                    @foreach($reportQuestions as $question)
                        <option value="{{ $question->number }}" @selected($question->number === $reportQuestion->number)>
                            {{ $question->number }}. {{ $question->label }}
                        </option>
                    @endforeach
                </select>
            </label>
        @endif
        @if($chartQuestion)
            <label class="hc-field">
                <span>{{ __('report_builder.chart_type') }}</span>
                <select class="hc-select" wire:model.live="chartStyle">
                    @foreach($chartStyles as $style)
                        <option value="{{ $style }}">{{ __('field.meeting.chart_styles.'.$style) }}</option>
                    @endforeach
                </select>
            </label>
            @if($comparedChart)
                @php
                    $cmpShares = $comparedChart->metric !== 'participants';
                    $cmpType = in_array($chartType, ['pie', 'doughnut'], true) ? 'bar' : $chartType;
                    $cmpRows = $comparedChart->options;
                    $cmpSets = [];
                    foreach ($comparison['cities'] as $index => $city) {
                        $cmpSets[] = ['label' => $city->name, 'data' => $cmpRows->map(fn ($row) => $cmpShares ? $row['shares'][$index] : $row['counts'][$index])->all()];
                    }
                    $fmtShare = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.').'%';
                @endphp
                <p class="hc-hint">{{ __('field.meeting.chart_'.$comparedChart->metric.'_basis') }}</p>
                @if($cmpRows->sum(fn ($row) => array_sum($row['counts'])) > 0)
                    <x-hc.chart :type="$cmpType" :data-horizontal="$chartHorizontal ? '1' : '0'"
                        :data-height="$chartHorizontal ? max(200, 80 + $cmpRows->count() * 64) : 340"
                        :labels="$cmpRows->pluck('label')->all()" :title="$comparedChart->label" :datasets="$cmpSets" :percent="$cmpShares"/>
                @else
                    <p class="hc-hint">{{ __('field.meeting.chart_no_answers') }}</p>
                @endif
                <div class="hc-table-wrap"><table class="hc-table hc-meeting-count-table hc-meeting-compare-table">
                    <thead><tr><th scope="col">{{ __('field.meeting.option') }}</th>
                        @foreach($comparison['cities'] as $city)<th scope="col">{{ $city->name }}</th>@if($cmpShares)<th scope="col">%</th>@endif @endforeach
                        <th scope="col">{{ __('field.meeting.difference') }}</th></tr></thead>
                    <tbody>
                        @foreach($cmpRows as $row)
                            @php
                                $gap = $cmpShares ? (($row['shares'][0] ?? 0) - ($row['shares'][1] ?? 0)) : $row['counts'][0] - $row['counts'][1];
                            @endphp
                            <tr><td>{{ $row['label'] }}</td>
                                @foreach([0, 1] as $index)<td><span class="num">{{ number_format($row['counts'][$index]) }}</span></td>@if($cmpShares)<td><bdi class="num">{{ $fmtShare($row['shares'][$index]) }}</bdi></td>@endif @endforeach
                                <td><bdi class="num">{{ $gap > 0 ? '+' : '' }}{{ $cmpShares ? $fmtShare(round($gap, 2)) : number_format($gap) }}</bdi></td></tr>
                        @endforeach
                    </tbody>
                </table></div>
            @elseif($chartHasAnswers)
                @php
                    $countLabel = __('field.meeting.chart_'.$chartMetric.'_count');
                    $shareLabel = $chartUsesShares ? __('field.meeting.chart_'.$chartMetric.'_share') : null;
                    $labels = $chartRows->pluck('label')->all();
                    $datasets = [['label' => $shareLabel ?? $countLabel, 'data' => $chartRows->pluck($chartUsesShares ? 'share' : 'count')->all()]];
                @endphp
                <p class="hc-hint">{{ __('field.meeting.chart_'.$chartMetric.'_basis') }}</p>
                @php
                    $writtenKeys = $chartQuestion->written->isNotEmpty() ? $chartRows->map(fn ($row) => ($row['written'] ?? false) ? 'written' : '')->all() : null;
                @endphp
                @if($writtenKeys !== null && in_array('written', $writtenKeys, true))<p class="hc-hint">{{ __('field.meeting.written_answers_hint') }}</p>@endif
                <x-hc.chart :type="$chartType" :data-horizontal="$chartHorizontal ? '1' : '0'"
                    :data-keys="$writtenKeys !== null ? json_encode($writtenKeys) : null"
                    x-on:hc-chart-pick="const box = document.getElementById('meeting-written-answers'); if (box) { box.open = true; box.scrollIntoView({ block: 'start', behavior: 'smooth' }) }"
                    :data-height="$chartHorizontal ? max(180, 70 + $chartRows->count() * 42) : 320"
                    :labels="$labels" :title="$chartQuestion->label" :datasets="$datasets" :percent="$chartUsesShares"/>
                <div class="hc-table-wrap">
                    <table class="hc-table hc-meeting-count-table">
                        <thead><tr><th scope="col">{{ __('field.meeting.option') }}</th>
                            <th scope="col">{{ $countLabel }}</th>
                            @if($chartUsesShares)<th scope="col">{{ $shareLabel }}</th>@endif</tr></thead>
                        <tbody>
                            @foreach($chartRows as $row)
                                <tr><td>{{ $row['label'] }}</td>
                                    <td><span class="num">{{ number_format($row['count']) }}</span></td>
                                    @if($chartUsesShares)<td><bdi class="num hc-meeting-share">{{ rtrim(rtrim(number_format($row['share'], 2, '.', ''), '0'), '.') }}%</bdi></td>@endif</tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="hc-hint">{{ __('field.meeting.chart_no_answers') }}</p>
            @endif
            @if($chartQuestion->written->isNotEmpty())
                <details id="meeting-written-answers" class="hc-meeting-anchor" wire:key="chart-written-{{ $chartQuestion->number }}">
                    <summary>{{ __('field.meeting.written_answers') }} (<span class="num">{{ $chartQuestion->written->count() }}</span>)</summary>
                    <div class="hc-table-wrap hc-stack-on-phone"><table class="hc-table">
                        <thead><tr><th scope="col">{{ __('field.meeting.option') }}</th><th scope="col">{{ __('field.meeting.written_text') }}</th><th scope="col">{{ __('staff.tasks.city') }}</th><th scope="col">{{ __('field.meeting.date') }}</th></tr></thead>
                        <tbody>
                            @foreach($chartQuestion->written as $row)
                                <tr><td data-label="{{ __('field.meeting.option') }}">{{ $row->label }}</td><td data-label="{{ __('field.meeting.written_text') }}">{{ $row->text }}</td><td data-label="{{ __('staff.tasks.city') }}">{{ $row->city }}</td>
                                    <td data-label="{{ __('field.meeting.date') }}" class="num ltr"><a href="{{ route('meetings.show', ['locale' => $locale, 'meeting' => $row->meeting]) }}">{{ $row->date }}</a></td></tr>
                            @endforeach
                        </tbody>
                    </table></div>
                </details>
            @endif
            @if($chartQuestion->details->isNotEmpty())
                <details wire:key="chart-details-{{ $chartQuestion->number }}">
                    <summary>{{ __('field.meeting.details') }}</summary>
                    <div class="hc-table-wrap"><table class="hc-table">
                        <thead><tr><th scope="col">{{ __('field.meeting.option') }}</th><th scope="col">{{ __('field.meeting.details') }}</th></tr></thead>
                        <tbody>
                            @foreach($chartQuestion->details as $row)
                                <tr><td>{{ $row->label }}</td><td>{{ $row->detail }}</td></tr>
                            @endforeach
                        </tbody>
                    </table></div>
                </details>
            @endif
        @elseif($reportQuestion)
            <p class="hc-hint">{{ __('field.meeting.pdf_written_answers_hint') }}</p>
        @else
            <p class="hc-hint">{{ __('field.meeting.chart_no_questions') }}</p>
        @endif
    </x-hc.card>

    <x-hc.card id="report-careers" class="hc-meeting-report-part" style="margin-block-end:16px"><h2 class="hc-h2">{{ __('field.meeting.per_career') }}</h2>
        @if($perCareer->isEmpty())<p class="muted">{{ __('field.meeting.report_none') }}</p>@else
        <div class="hc-table-wrap"><table class="hc-table hc-meeting-count-table"><thead><tr>
            <th scope="col">{{ __('field.meeting.career') }}</th>
            <th scope="col">{{ __('field.meeting.stat_meeting_count') }}</th>
            <th scope="col">{{ __('field.meeting.stat_total_attendance') }}</th>
        </tr></thead>
            <tbody>@foreach($perCareer as $r)<tr><td>{{ $r->label }}</td><td><span class="num">{{ $r->meetings }}</span></td><td><span class="num">{{ $r->attending }}</span></td></tr>@endforeach</tbody></table></div>@endif
    </x-hc.card>

    @php
        $interestsUrl = route('meetings.report.interests', ['locale' => $locale] + $exportQuery);
    @endphp
    <x-hc.card id="report-interests" class="hc-meeting-report-section hc-meeting-report-part" style="margin-block-end:16px">
        <div x-data="{ picked: [], url() { const u = new URL(@js($interestsUrl)); this.picked.forEach((k) => u.searchParams.append('people[]', k)); return u.toString() } }">
        <h2 class="hc-h2">{{ __('field.meeting.interests') }}</h2><p class="muted">{{ __('field.meeting.interests_hint') }}</p>
        @if($interests !== [])
            <div class="hc-meeting-interest-export">
                <a class="hc-btn hc-btn-secondary" x-bind:href="url()" href="{{ $interestsUrl }}" download><x-hc.icon name="download" :size="16"/>
                    <span x-show="picked.length === 0">{{ __('field.meeting.export_interests') }}</span>
                    <span x-show="picked.length > 0" x-cloak x-text="@js(__('field.meeting.export_selected', ['count' => '__N__'])).replace('__N__', new Set(picked).size)"></span></a>
                <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" x-show="picked.length > 0" x-cloak x-on:click="picked = []">{{ __('field.meeting.clear_selection') }}</button>
                <p class="hc-hint">{{ __('field.meeting.export_interests_hint') }}</p>
            </div>
        @endif
        @forelse($interests as $i)
            {{-- One table per kind of participation (Q19–22): the people who share it, with their numbers and their own export. --}}
            <section class="hc-meeting-interest" wire:key="interest-{{ $i->number }}" aria-labelledby="interest-title-{{ $i->number }}">
                <header class="hc-meeting-interest-head">
                    <h3 class="hc-meeting-interest-title" id="interest-title-{{ $i->number }}"><span class="hc-meeting-interest-number num">{{ $i->number }}</span> {{ $i->label }}</h3>
                    <span class="hc-meeting-interest-count">{{ trans_choice('field.meeting.interest_people', $i->count, ['count' => $i->count]) }}</span>
                    <a class="hc-btn hc-btn-secondary hc-btn-sm" href="{{ route('meetings.report.interests', ['locale' => $locale, 'interest' => $i->number] + $exportQuery) }}" download>
                        <x-hc.icon name="download" :size="16"/>{{ __('field.meeting.export_this_interest') }}</a>
                </header>
                <div class="hc-table-wrap hc-stack-on-phone"><table class="hc-table hc-meeting-interest-table"><thead><tr><th scope="col"><span class="sr-only">{{ __('field.meeting.selected_people') }}</span></th><th scope="col">{{ __('field.meeting.name') }}</th><th scope="col">{{ __('field.meeting.mobile') }}</th><th scope="col">{{ __('field.meeting.speciality') }}</th><th scope="col">{{ __('field.meeting.project') }}</th><th scope="col">{{ __('staff.tasks.city') }}</th><th scope="col">{{ __('field.meeting.date') }}</th></tr></thead>
                    <tbody>@foreach($i->people as $p)<tr>
                        <td class="hc-meeting-pick"><input type="checkbox" value="{{ $p->key }}" x-model="picked" aria-label="{{ __('field.meeting.select_person', ['name' => $p->name]) }}" style="width:20px;height:20px"></td>
                        <td data-label="{{ __('field.meeting.name') }}"><strong>{{ $p->name }}</strong></td>
                        <td data-label="{{ __('field.meeting.mobile') }}"><bdi class="num">{{ $p->mobile ?: '—' }}</bdi></td>
                        <td data-label="{{ __('field.meeting.speciality') }}">{{ $p->speciality ?: '—' }}</td>
                        <td data-label="{{ __('field.meeting.project') }}"><bdi class="num">{{ $p->project ?? '—' }}</bdi></td>
                        <td data-label="{{ __('staff.tasks.city') }}">{{ $p->city }}</td>
                        <td data-label="{{ __('field.meeting.date') }}"><a class="num" href="{{ route('meetings.show', ['locale' => $locale, 'meeting' => $p->meeting]) }}"><bdi>{{ $p->date }}</bdi></a></td></tr>@endforeach</tbody></table></div>
            </section>
        @empty<p class="muted">{{ __('field.meeting.report_none') }}</p>@endforelse
        </div>
    </x-hc.card>

    <x-hc.card id="report-answers" class="hc-meeting-report-section hc-meeting-report-part"><h2 class="hc-h2">{{ __('field.meeting.answers') }}</h2>
        @foreach($questions as $q)
            <details><summary><strong>{{ $q->number }}. {{ $q->label }}</strong></summary>
                <div class="hc-table-wrap"><table class="hc-table"><thead><tr><th>{{ __('field.meeting.option') }}</th><th>{{ __('field.meeting.stat_meetings') }}</th>@if($q->counted)<th>{{ __('field.meeting.persons') }}</th>@endif</tr></thead>
                    <tbody>@foreach($q->options as $o)<tr><td>{{ $o->label }}</td><td><span class="num">{{ $o->meetings }}</span></td>@if($q->counted)<td><span class="num">{{ $o->persons }}</span></td>@endif</tr>@endforeach</tbody></table></div></details>
        @endforeach
    </x-hc.card>
    </div>
    </div>
</div>
