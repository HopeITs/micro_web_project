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
        $report = $meetings->report($request->user(), $filters);
        $rightToLeft = app()->isLocale('ar');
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
        }
        $headings = [__('field.meeting.table'), __('field.meeting.item'), __('field.meeting.stat_meetings'), __('field.meeting.count_col'), __('field.meeting.speciality'), __('field.meeting.project'), __('staff.tasks.city'), __('field.meeting.date'),
            __('field.meeting.chart_measure'), __('field.meeting.count'), __('field.meeting.chart_percentage'), __('field.meeting.details')];

        return $export->stream('xlsx', 'profession-meetings-report', $headings, $rows, [2, 3, 9, 10], $rightToLeft);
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
