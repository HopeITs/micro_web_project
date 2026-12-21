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
<div>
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
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:12px;margin-block-end:16px">
        <x-hc.stat :label="__('field.meeting.stat_meetings')" :value="number_format($totals->meetings)"/>
        <x-hc.stat :label="__('field.meeting.invited')" :value="number_format($totals->invited)"/>
        <x-hc.stat :label="__('field.meeting.attendance')" :value="number_format($totals->attending)"/>
        <x-hc.stat :label="__('field.meeting.absent')" :value="number_format($totals->absent)"/>
    </div>
    @if($drafts > 0)<x-hc.alert type="info" style="margin-block-end:16px">{{ __('field.meeting.drafts_note', ['count' => $drafts]) }}</x-hc.alert>@endif

    <x-hc.card class="hc-meeting-chart-card" style="margin-block-end:16px">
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
            @if($chartHasAnswers)
                @php
                    $countLabel = __('field.meeting.chart_'.$chartMetric.'_count');
                    $shareLabel = $chartUsesShares ? __('field.meeting.chart_'.$chartMetric.'_share') : null;
                    $labels = $chartRows->pluck('label')->all();
                    $datasets = [['label' => $shareLabel ?? $countLabel, 'data' => $chartRows->pluck($chartUsesShares ? 'share' : 'count')->all()]];
                @endphp
                <p class="hc-hint">{{ __('field.meeting.chart_'.$chartMetric.'_basis') }}</p>
                <x-hc.chart :type="$chartType" :data-horizontal="$chartHorizontal ? '1' : '0'"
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

    <x-hc.card style="margin-block-end:16px"><h2 class="hc-h2">{{ __('field.meeting.per_career') }}</h2>
        @if($perCareer->isEmpty())<p class="muted">{{ __('field.meeting.report_none') }}</p>@else
        <div class="hc-table-wrap"><table class="hc-table hc-meeting-count-table"><thead><tr>
            <th scope="col">{{ __('field.meeting.career') }}</th>
            <th scope="col">{{ __('field.meeting.stat_meeting_count') }}</th>
            <th scope="col">{{ __('field.meeting.stat_total_attendance') }}</th>
        </tr></thead>
            <tbody>@foreach($perCareer as $r)<tr><td>{{ $r->label }}</td><td><span class="num">{{ $r->meetings }}</span></td><td><span class="num">{{ $r->attending }}</span></td></tr>@endforeach</tbody></table></div>@endif
    </x-hc.card>

    <x-hc.card class="hc-meeting-report-section" style="margin-block-end:16px"><h2 class="hc-h2">{{ __('field.meeting.interests') }}</h2><p class="muted">{{ __('field.meeting.interests_hint') }}</p>
        @forelse($interests as $i)
            <details><summary><strong>{{ $i->number }}. {{ $i->label }}</strong> — <span class="num">{{ $i->count }}</span></summary>
                <div class="hc-table-wrap"><table class="hc-table"><thead><tr><th>{{ __('field.meeting.name') }}</th><th>{{ __('field.meeting.speciality') }}</th><th>{{ __('field.meeting.project') }}</th><th>{{ __('staff.tasks.city') }}</th><th>{{ __('field.meeting.date') }}</th></tr></thead>
                    <tbody>@foreach($i->people as $p)<tr><td>{{ $p->name }}</td><td>{{ $p->speciality ?: '—' }}</td><td class="num ltr">{{ $p->project ?? '—' }}</td><td>{{ $p->city }}</td><td class="num ltr"><a href="{{ route('meetings.show', ['locale' => $locale, 'meeting' => $p->meeting]) }}">{{ $p->date }}</a></td></tr>@endforeach</tbody></table></div></details>
        @empty<p class="muted">{{ __('field.meeting.report_none') }}</p>@endforelse
    </x-hc.card>

    <x-hc.card class="hc-meeting-report-section"><h2 class="hc-h2">{{ __('field.meeting.answers') }}</h2>
        @foreach($questions as $q)
            <details><summary><strong>{{ $q->number }}. {{ $q->label }}</strong></summary>
                <div class="hc-table-wrap"><table class="hc-table"><thead><tr><th>{{ __('field.meeting.option') }}</th><th>{{ __('field.meeting.stat_meetings') }}</th>@if($q->counted)<th>{{ __('field.meeting.persons') }}</th>@endif</tr></thead>
                    <tbody>@foreach($q->options as $o)<tr><td>{{ $o->label }}</td><td><span class="num">{{ $o->meetings }}</span></td>@if($q->counted)<td><span class="num">{{ $o->persons }}</span></td>@endif</tr>@endforeach</tbody></table></div></details>
        @endforeach
    </x-hc.card>
</div>
