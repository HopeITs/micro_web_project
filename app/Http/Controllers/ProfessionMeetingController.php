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
        if (isset($filters['question'])) {
            $chart = $report['chartQuestions']->firstWhere('number', (int) $filters['question']);
            abort_if($chart === null, 404);
            $hasShares = $chart->metric !== 'participants';
            $rows = [];
            foreach ($chart->options as $option) {
                $rows[] = [$chart->label, $option['label'], $option['count'], ...($hasShares ? [$option['share']] : []), ''];
            }
            foreach ($chart->details as $detail) {
                $rows[] = [$chart->label, $detail->label, null, null, $detail->detail];
            }
            foreach ($chart->written as $written) {
                $rows[] = [$chart->label, $written->label, null, null, $written->text.' — '.$written->city.' '.$written->date];
            }
            if (! $hasShares) {
                foreach ($report['interests'] as $interest) {
                    foreach ($interest->people as $person) {
                        $rows[] = [$interest->number.'. '.$interest->label, $person->name, null, $person->speciality, $person->project, $person->city, $person->date];
                    }
                }
            }
            $headings = [__('field.meeting.chart_question'), __('field.meeting.item'), __('field.meeting.chart_'.$chart->metric.'_count')];
            if ($hasShares) {
                $headings = [...$headings, __('field.meeting.chart_'.$chart->metric.'_share').' (%)', __('field.meeting.details')];
            } else {
                $headings[] = __('field.meeting.speciality');
                $headings = [...$headings, __('field.meeting.project'), __('staff.tasks.city'), __('field.meeting.date')];
            }

            return $export->stream('xlsx', 'profession-meetings-question-'.$chart->number, $headings, $rows, $hasShares ? [2, 3] : [2], $rightToLeft);
        }

        $rows = [];
        foreach ($report['perCareer'] as $r) {
            $rows[] = [__('field.meeting.per_career'), $r->label, $r->meetings, $r->attending, '', '', '', ''];
        }
        foreach ($report['interests'] as $i) {
            foreach ($i->people as $p) {
                $rows[] = [__('field.meeting.interests').': '.$i->number.'. '.$i->label, $p->name, '', '', (string) $p->speciality, (string) $p->project, $p->city, $p->date];
            }
        }
        $questions = $report['questions']->keyBy('number');
        foreach ($report['chartQuestions'] as $chart) {
            $label = __('field.meeting.answers').': '.$chart->number.'. '.$chart->label;
            $question = $questions->get($chart->number);
            foreach ($chart->options as $index => $option) {
                $original = $question?->options->values()->get($index);
                $rows[] = [$label, $option['label'], $original?->meetings, $question?->counted ? $original?->persons : null,
                    '', '', '', '', __('field.meeting.chart_'.$chart->metric.'_count'), $option['count'], $option['share'], ''];
            }
            foreach ($chart->details as $detail) {
                $rows[] = [$label, $detail->label, '', '', '', '', '', '', '', '', '', $detail->detail];
            }
            foreach ($chart->written as $written) {
                $rows[] = [$label, $written->label, '', '', '', '', $written->city, $written->date, '', '', '', $written->text];
            }
        }
        $headings = [__('field.meeting.table'), __('field.meeting.item'), __('field.meeting.stat_meetings'), __('field.meeting.count_col'), __('field.meeting.speciality'), __('field.meeting.project'), __('staff.tasks.city'), __('field.meeting.date'),
            __('field.meeting.chart_measure'), __('field.meeting.count'), __('field.meeting.chart_percentage'), __('field.meeting.details')];

        return $export->stream('xlsx', 'profession-meetings-report', $headings, $rows, [2, 3, 9, 10], $rightToLeft);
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
                $rows[] = [$chart->number.'. '.$chart->label, $option['label'], $option['counts'][0], $shares ? $option['shares'][0] : null, $option['counts'][1], $shares ? $option['shares'][1] : null, $gap];
            }
        }
        $headings = [__('field.meeting.chart_question'), __('field.meeting.item'), $a->name, $a->name.' (%)', $b->name, $b->name.' (%)', __('field.meeting.difference')];

        return $export->stream('xlsx', 'profession-meetings-compare'.(isset($filters['question']) ? '-'.$filters['question'] : ''), $headings, $rows, [2, 3, 4, 5, 6], $rightToLeft);
    }

    /**
     * The people who asked to take part (Q19–22), as on the desktop: a sheet of beneficiaries (one row per person, with their mobile numbers where
     * the account may see them), a sheet of participations and a sheet of the filters. `interest` keeps one kind of participation, so the people
     * who share it come out together; `people[]` keeps only the persons ticked on the page.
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

        $participations = [];
        $people = [];
        foreach ($report['interests'] as $i) {
            if ($interest !== null && (int) $i->number !== $interest) {
                continue;
            }
            foreach ($i->people as $p) {
                if ($keep !== [] && ! isset($keep[$p->key])) {
                    continue;
                }
                $kind = $i->number.'. '.$i->label;
                $participations[] = [$kind, $p->name, $p->mobile, $p->mobile_2, $p->speciality, $p->project, $p->city, $p->meeting, $p->date];
                $person = $people[$p->key] ??= (object) ['name' => $p->name, 'mobile' => $p->mobile, 'mobile_2' => $p->mobile_2, 'kinds' => [], 'projects' => [],
                    'cities' => [], 'meetings' => [], 'last' => '', 'lastShown' => ''];
                $person->kinds[$kind] = true;
                $p->project && $person->projects[$p->project] = true;
                $person->cities[$p->city] = true;
                $person->meetings[$p->meeting] = true;
                if ($p->day > $person->last) {
                    [$person->last, $person->lastShown] = [$p->day, $p->date];
                }
            }
        }
        $beneficiaries = array_map(fn ($p) => [$p->name, $p->mobile, $p->mobile_2, implode('، ', array_keys($p->kinds)), implode('، ', array_keys($p->projects)),
            implode('، ', array_keys($p->cities)), count($p->meetings), $p->lastShown], array_values($people));
        usort($beneficiaries, fn ($a, $b) => strcmp((string) $a[0], (string) $b[0]));

        $en = app()->isLocale('en');
        $names = fn (string $group, $rows) => collect($rows)->whereIn('id', $filters[$group] ?? [])->map(fn ($r) => $en && $r->name_en ? $r->name_en : $r->name_ar)->implode('، ');
        $label = $interest === null ? __('field.meeting.all_interests') : collect($report['interests'])->first(fn ($i) => (int) $i->number === $interest)?->label ?? (string) $interest;
        $filterRows = [
            [__('field.meeting.interest_kind'), $label],
            [__('hc.cities'), $report['scopeCities']->map(fn ($c) => $en ? $c->name_en : $c->name_ar)->implode('، ')],
            [__('field.meeting.year'), implode('، ', $filters['years'] ?? []) ?: __('field.meeting.all_years')],
            [__('field.meeting.career'), $names('careers', $report['careers']) ?: __('field.meeting.all_careers')],
            [__('field.meeting.report_date_from'), $filters['from'] ?? '—'],
            [__('field.meeting.report_date_to'), $filters['to'] ?? '—'],
            [__('field.meeting.selected_people'), $keep === [] ? __('field.meeting.everyone') : (string) count($beneficiaries)],
        ];
        $mobile = __('field.meeting.mobile');
        $mobile2 = __('field.meeting.mobile_2');

        return $export->streamSheets('profession-meetings-interests'.($interest ? '-q'.$interest : ''), [
            ['name' => __('field.meeting.sheet_beneficiaries'), 'numeric' => [6], 'rows' => $beneficiaries, 'headings' => [
                __('field.meeting.name'), $mobile, $mobile2, __('field.meeting.interests'), __('field.meeting.project'), __('staff.tasks.city'),
                __('field.meeting.stat_meeting_count'), __('field.meeting.last_meeting')]],
            ['name' => __('field.meeting.sheet_participations'), 'numeric' => [7], 'rows' => $participations, 'headings' => [
                __('field.meeting.interest_kind'), __('field.meeting.name'), $mobile, $mobile2, __('field.meeting.speciality'), __('field.meeting.project'),
                __('staff.tasks.city'), __('field.meeting.meeting_no'), __('field.meeting.date')]],
            ['name' => __('field.meeting.sheet_filters'), 'rows' => $filterRows, 'headings' => [__('hc.filters'), __('field.meeting.value')]],
        ], app()->isLocale('ar'));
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
