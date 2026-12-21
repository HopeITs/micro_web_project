<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Field\ProfessionMeetingService;
use App\Services\Papers\MeetingStatisticsPaper;
use App\Services\Reports\TableExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** M4.15 profession meetings: list, the form (Livewire `ProfessionMeetingForm`) and the statistics / interests report. The service rechecks every capability per city. */
final class ProfessionMeetingController
{
    public function index(Request $request, string $locale, ProfessionMeetingService $meetings): View
    {
        // Refused (and audited) without the view capability in any city; the filters, search and sorting live in the Livewire list.
        return view('meetings.index', ['creatable' => $meetings->listAccess($request->user())['creatable']]);
    }

    public function create(Request $request, string $locale, ProfessionMeetingService $meetings): View|RedirectResponse
    {
        if ($request->query('city') === null) {
            // An old link or bookmark without the city: one writable city opens it; several open the list with the city menu shown.
            $creatable = $meetings->listAccess($request->user(), false)['creatable'];

            return $creatable->count() === 1
                ? redirect()->route('meetings.create', ['locale' => $locale, 'city' => $creatable->first()->id])
                : redirect()->route('meetings.index', ['locale' => $locale] + ($creatable->isNotEmpty() ? ['new' => 1] : []));
        }
        $city = filter_var($request->query('city'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($city === false, 404);
        $meetings->create($request->user(), $city);

        return view('meetings.form', ['meetingId' => null, 'city' => $city]);
    }

    /** The form mounts through `ProfessionMeetingForm`, which checks the permission and records the visit. */
    public function show(Request $request, string $locale, int $meeting): View
    {
        return view('meetings.form', ['meetingId' => $meeting, 'city' => 0]);
    }

    /** The page is the Livewire `ProfessionMeetingReport` (live multi-choice filters); it reads the capability per city on every round trip. */
    public function report(): View
    {
        return view('meetings.report');
    }

    /** Download the full filtered report or the selected chart's data and written details. */
    public function export(Request $request, string $locale, ProfessionMeetingService $meetings, TableExport $export): StreamedResponse
    {
        $filters = $this->reportFilters($request);
        $rightToLeft = app()->isLocale('ar');
        $pair = $request->validate(['pair' => ['sometimes', 'array', 'size:2'], 'pair.*' => ['integer', 'min:1']])['pair'] ?? [];
        if ($pair !== []) {
            return $this->exportComparison($meetings, $export, $request, $filters, $pair, $rightToLeft);
        }
        $report = $meetings->report($request->user(), $filters);
        $subtitle = $this->scopeLine($report);
        $writtenSheet = fn (iterable $charts) => ['name' => __('field.meeting.written_answers'), 'title' => __('field.meeting.written_answers'), 'subtitle' => $subtitle, 'center' => [4],
            'headings' => [__('field.meeting.chart_question'), __('field.meeting.option'), __('field.meeting.written_text'), __('staff.tasks.city'), __('field.meeting.date')],
            'rows' => collect($charts)->flatMap(fn ($chart) => [
                ...$chart->details->map(fn ($d) => [$chart->label, $d->label, $d->detail, null, null])->all(),
                ...$chart->written->map(fn ($w) => [$chart->label, $w->label, $w->text, $w->city, $w->date])->all(),
            ])->all()];
        $peopleSheet = ['name' => __('field.meeting.interests'), 'title' => __('field.meeting.interests'), 'subtitle' => $subtitle, 'center' => [2, 4, 6],
            'headings' => [__('field.meeting.interest_kind'), __('field.meeting.name'), __('field.meeting.mobile'), __('field.meeting.speciality'), __('field.meeting.project'), __('staff.tasks.city'), __('field.meeting.date')],
            'rows' => collect($report['interests'])->flatMap(fn ($i) => array_map(fn ($p) => [$i->label, $p->name, $p->mobile, $p->speciality, $p->project, $p->city, $p->date], $i->people))->all()];

        if (isset($filters['question'])) {
            $chart = $report['chartQuestions']->firstWhere('number', (int) $filters['question']);
            abort_if($chart === null, 404);
            $hasShares = $chart->metric !== 'participants';
            $results = ['name' => __('field.meeting.sheet_results'), 'title' => $chart->label, 'subtitle' => $subtitle.' · '.__('field.meeting.chart_'.$chart->metric.'_basis'),
                'headings' => [__('field.meeting.option'), __('field.meeting.chart_'.$chart->metric.'_count'), ...($hasShares ? [__('field.meeting.chart_'.$chart->metric.'_share').' (%)'] : [])],
                'numeric' => [1, 2], 'rows' => $chart->options->map(fn ($o) => [$o['label'], $o['count'], ...($hasShares ? [$o['share']] : [])])->all()];
            $written = $writtenSheet([$chart]);
            $sheets = [$results, ...($written['rows'] !== [] ? [$written] : []), ...($hasShares ? [] : [$peopleSheet])];

            return $export->streamWorkbook('profession-meetings-question-'.$chart->number, $sheets, $rightToLeft);
        }

        $totals = $report['totals'];
        $summary = ['name' => __('field.meeting.sheet_summary'), 'title' => __('field.meeting.report'), 'subtitle' => $subtitle, 'numeric' => [1],
            'headings' => [__('field.meeting.item'), __('field.meeting.count')], 'rows' => [
                [__('field.meeting.stat_meetings'), $totals->meetings], [__('field.meeting.invited'), $totals->invited], [__('field.meeting.attendance'), $totals->attending],
                [__('field.meeting.absent'), $totals->absent], [__('field.meeting.state_draft'), $report['drafts']],
            ]];
        $careers = ['name' => __('field.meeting.per_career'), 'title' => __('field.meeting.per_career'), 'subtitle' => $subtitle, 'numeric' => [1, 2],
            'headings' => [__('field.meeting.career'), __('field.meeting.stat_meeting_count'), __('field.meeting.stat_total_attendance')],
            'rows' => $report['perCareer']->map(fn ($r) => [$r->label, $r->meetings, $r->attending])->all()];
        $questions = $report['questions']->keyBy('number');
        $answers = ['name' => __('field.meeting.answers'), 'title' => __('field.meeting.answers'), 'subtitle' => $subtitle, 'numeric' => [2, 3, 5, 6],
            'headings' => [__('field.meeting.chart_question'), __('field.meeting.option'), __('field.meeting.stat_meetings'), __('field.meeting.count_col'),
                __('field.meeting.chart_measure'), __('field.meeting.count'), __('field.meeting.chart_percentage')],
            'rows' => $report['chartQuestions']->flatMap(function ($chart) use ($questions) {
                $question = $questions->get($chart->number);

                return $chart->options->map(function ($option, $index) use ($chart, $question) {
                    $original = $question?->options->values()->get($index);

                    return [$chart->label, $option['label'], $original?->meetings, $question?->counted ? $original?->persons : null,
                        __('field.meeting.chart_'.$chart->metric.'_count'), $option['count'], $option['share']];
                });
            })->all()];

        return $export->streamWorkbook('profession-meetings-report', [$summary, $careers, $answers, $writtenSheet($report['chartQuestions']), $peopleSheet], $rightToLeft);
    }

    /** The two compared cities in one sheet: the totals, then each chart question (or only the chosen one) with both cities' counts, shares and the difference. */
    private function exportComparison(ProfessionMeetingService $meetings, TableExport $export, Request $request, array $filters, array $pair, bool $rightToLeft): StreamedResponse
    {
        $comparison = $meetings->compareCities($request->user(), $filters, $pair);
        abort_if($comparison === null, 404);
        [$a, $b] = $comparison['cities'];
        $rows = [];
        foreach (['stat_meetings' => 'meetings', 'invited' => 'invited', 'attendance' => 'attending', 'absent' => 'absent'] as $label => $field) {
            $rows[] = [__('field.meeting.report'), __('field.meeting.'.$label), $comparison['totals'][0]->{$field}, null, $comparison['totals'][1]->{$field}, null,
                (int) $comparison['totals'][0]->{$field} - (int) $comparison['totals'][1]->{$field}];
        }
        $charts = isset($filters['question']) ? $comparison['charts']->where('number', (int) $filters['question']) : $comparison['charts'];
        foreach ($charts as $chart) {
            $shares = $chart->metric !== 'participants';
            foreach ($chart->options as $option) {
                $gap = $shares ? round(($option['shares'][0] ?? 0) - ($option['shares'][1] ?? 0), 2) : $option['counts'][0] - $option['counts'][1];
                $rows[] = [$chart->label, $option['label'], $option['counts'][0], $shares ? $option['shares'][0] : null, $option['counts'][1], $shares ? $option['shares'][1] : null, $gap];
            }
        }
        $headings = [__('field.meeting.chart_question'), __('field.meeting.item'), $a->name, $a->name.' (%)', $b->name, $b->name.' (%)', __('field.meeting.difference')];

        return $export->streamWorkbook('profession-meetings-compare'.(isset($filters['question']) ? '-'.$filters['question'] : ''), [[
            'name' => __('field.meeting.compare_cities'), 'title' => __('field.meeting.compare_title', ['a' => $a->name, 'b' => $b->name]),
            'subtitle' => __('field.meeting.compare_hint').' · '.__('field.meeting.exported_at').': '.now()->format('Y-m-d'),
            'headings' => $headings, 'rows' => $rows, 'numeric' => [2, 3, 4, 5, 6],
        ]], $rightToLeft);
    }

    /** The line under a sheet's title: the cities and the export date. */
    private function scopeLine(array $report): string
    {
        $en = app()->isLocale('en');

        return __('hc.cities').': '.$report['scopeCities']->map(fn ($c) => $en ? $c->name_en : $c->name_ar)->implode('، ')
            .' · '.__('field.meeting.exported_at').': '.now()->format('Y-m-d');
    }

    /**
     * The people who asked to take part (Q19–22): one sheet per kind of participation, one row per person with their mobile numbers where the
     * account may see them. `interest` keeps one kind, so the people who share it come out together; `people[]` keeps only the persons ticked on the page.
     */
    public function exportInterests(Request $request, string $locale, ProfessionMeetingService $meetings, TableExport $export): StreamedResponse
    {
        $filters = $this->reportFilters($request);
        $chosen = $request->validate([
            'interest' => ['nullable', 'integer', 'in:'.implode(',', ProfessionMeetingService::INTEREST_QUESTIONS)],
            'people' => ['sometimes', 'array', 'max:2000'], 'people.*' => ['string', 'regex:/\A[pr]\d{1,12}\z/'],
        ]);
        $report = $meetings->report($request->user(), $filters);
        $interest = isset($chosen['interest']) ? (int) $chosen['interest'] : null;
        $keep = array_flip($chosen['people'] ?? []);
        $join = fn (array $values) => implode('، ', array_keys($values));
        $subtitle = $this->scopeLine($report);
        $headings = ['#', __('field.meeting.name'), __('field.meeting.mobile'), __('field.meeting.mobile_2'), __('field.meeting.speciality'), __('field.meeting.project'),
            __('staff.tasks.city'), __('field.meeting.stat_meeting_count'), __('field.meeting.last_meeting')];

        // One sheet per kind of participation (owner, 21 Dec 2026): the people who share it, one row each, with their numbers.
        $sheets = [];
        foreach ($report['interests'] as $i) {
            if ($interest !== null && (int) $i->number !== $interest) {
                continue;
            }
            $people = [];
            foreach ($i->people as $p) {
                if ($keep !== [] && ! isset($keep[$p->key])) {
                    continue;
                }
                $person = $people[$p->key] ??= (object) ['name' => $p->name, 'mobile' => $p->mobile, 'mobile_2' => $p->mobile_2, 'specialities' => [],
                    'projects' => [], 'cities' => [], 'meetings' => [], 'last' => '', 'lastShown' => ''];
                $p->speciality && $person->specialities[$p->speciality] = true;
                $p->project && $person->projects[$p->project] = true;
                $person->cities[$p->city] = true;
                $person->meetings[$p->meeting] = true;
                if ($p->day > $person->last) {
                    [$person->last, $person->lastShown] = [$p->day, $p->date];
                }
            }
            $people = array_values($people);
            usort($people, fn ($a, $b) => strcmp((string) $a->name, (string) $b->name));
            $rows = [];
            foreach ($people as $n => $p) {
                $rows[] = [$n + 1, $p->name, $p->mobile, $p->mobile_2, $join($p->specialities), $join($p->projects), $join($p->cities), count($p->meetings), $p->lastShown];
            }
            $sheets[] = ['name' => __('field.meeting.interest_short.'.$i->number), 'title' => $i->label,
                'subtitle' => $subtitle, 'headings' => $headings, 'numeric' => [0, 7], 'center' => [2, 3, 5, 8], 'rows' => $rows];
        }
        if ($sheets === []) {
            $sheets[] = ['name' => __('field.meeting.interests'), 'title' => __('field.meeting.interests'), 'subtitle' => $subtitle, 'headings' => $headings, 'rows' => []];
        }

        return $export->streamWorkbook('profession-meetings-interests'.($interest ? '-q'.$interest : ''), $sheets, app()->isLocale('ar'));
    }

    public function printReport(Request $request, string $locale, ProfessionMeetingService $meetings, MeetingStatisticsPaper $paper): View
    {
        $filters = $this->reportFilters($request);
        $report = $meetings->report($request->user(), $filters);

        return view('papers.meeting-statistics', $paper->build($report, $filters));
    }

    private function reportFilters(Request $request): array
    {
        return $request->validate([
            'cities' => ['sometimes', 'array', 'max:20'], 'cities.*' => ['integer', 'min:1'], 'years' => ['sometimes', 'array', 'max:40'], 'years.*' => ['integer', 'between:2000,'.(now()->year + 5)],
            'careers' => ['sometimes', 'array', 'max:60'], 'careers.*' => ['integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'question' => ['sometimes', 'integer', 'min:1'],
        ]);
    }
}
