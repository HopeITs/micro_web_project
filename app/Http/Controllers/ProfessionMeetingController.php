<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Field\ProfessionMeetingService;
use App\Services\Reports\TableExport;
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

    public function create(Request $request, string $locale, ProfessionMeetingService $meetings): View
    {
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

    /** One Excel sheet with every table of the filtered report. */
    public function export(Request $request, string $locale, ProfessionMeetingService $meetings, TableExport $export): StreamedResponse
    {
        $filters = $request->validate([
            'cities' => ['sometimes', 'array', 'max:20'], 'cities.*' => ['integer', 'min:1'], 'years' => ['sometimes', 'array', 'max:40'], 'years.*' => ['integer', 'between:2000,'.(now()->year + 5)],
            'careers' => ['sometimes', 'array', 'max:60'], 'careers.*' => ['integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $report = $meetings->report($request->user(), $filters);
        $rows = [];
        foreach ($report['perCareer'] as $r) {
            $rows[] = [__('field.meeting.per_career'), $r->label, $r->meetings, $r->attending, '', '', '', ''];
        }
        foreach ($report['interests'] as $i) {
            foreach ($i->people as $p) {
                $rows[] = [__('field.meeting.interests').': '.$i->number.'. '.$i->label, $p->name, '', '', (string) $p->speciality, (string) $p->project, $p->city, $p->date];
            }
        }
        foreach ($report['questions'] as $q) {
            foreach ($q->options as $o) {
                $rows[] = [__('field.meeting.answers').': '.$q->number.'. '.$q->label, $o->label, $o->meetings, $q->counted ? $o->persons : '', '', '', '', ''];
            }
        }
        $headings = [__('field.meeting.table'), __('field.meeting.item'), __('field.meeting.stat_meetings'), __('field.meeting.count_col'), __('field.meeting.speciality'), __('field.meeting.project'), __('staff.tasks.city'), __('field.meeting.date')];

        return $export->stream('xlsx', 'profession-meetings-report', $headings, $rows, [2, 3], app()->isLocale('ar'));
    }
}
