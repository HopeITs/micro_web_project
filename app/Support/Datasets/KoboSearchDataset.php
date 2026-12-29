<?php

namespace App\Support\Datasets;

use App\Models\KoboForm;
use App\Models\KoboSubmission;
use App\Services\Kobo\KoboReadService;
use App\Services\ProjectNumberAllocator;
use App\Services\Reports\Search\SearchMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * X7 T12d: the Kobo forms screen (KoboIndex, "Submissions" tab) as a workspace source: one row per submission with its date, form, project
 * number, beneficiary, visit number, visitors and status, the rows KoboReadService::submissions() lists. Read only by accounts holding
 * `visits.manage` (the Kobo screen's capability) and only in those cities; the export needs `reports.export` there. No national number or mobile.
 * It is not a desktop search type (no SearchMode of its own); it extends SearchTypeDataset so the workspace streams its export, and replaces
 * the capabilities the search type would read from its SearchMode.
 * Aliases: kobo_submissions (the base, unaliased so CityScope and soft deletes qualify), ci (city), f (form), mr (monitoring record: project,
 * person, visit number and date), v (the opening visit), p (project), bp (the person of the record).
 */
final class KoboSearchDataset extends SearchTypeDataset
{
    protected string $pj = 'p';

    public function mode(): string
    {
        return 'kobo';
    }

    public function label(): string
    {
        return (string) __('data.source_label.search_kobo');
    }

    public function searchMode(): SearchMode
    {
        throw new LogicException('The Kobo source is not a Search page type.');
    }

    public function group(): string
    {
        return 'field';
    }

    public function viewCapabilities(): array
    {
        return ['visits.manage'];
    }

    public function exportCapabilities(): array
    {
        return ['reports.export'];
    }

    public function cityColumn(): string
    {
        return 'kobo_submissions.city_id';
    }

    /** v, p and bp on their ids, f on its unique city and form, mr on the submission it is grouped by. */
    protected function optionalJoins(): array
    {
        return ['f', 'mr', 'v', 'p', 'bp'];
    }

    public function query(): Builder
    {
        $records = DB::table('kobo_monitoring_records')->whereNull('deleted_at')
            ->selectRaw('kobo_submission_id, MIN(project_id) as project_id, MIN(person_id) as person_id, MIN(visit_number) as visit_number, MIN(visit_date) as visit_date')
            ->groupBy('kobo_submission_id');

        return KoboSubmission::query()
            ->join('cities as ci', 'ci.id', '=', 'kobo_submissions.city_id')
            ->leftJoin('kobo_forms as f', fn ($j) => $j->on('f.form_uid', '=', 'kobo_submissions.form_uid')->on('f.city_id', '=', 'kobo_submissions.city_id')->whereNull('f.deleted_at'))
            ->leftJoinSub($records, 'mr', 'mr.kobo_submission_id', '=', 'kobo_submissions.id')
            ->leftJoin('visits as v', fn ($j) => $j->on('v.id', '=', 'kobo_submissions.local_record_id')->where('kobo_submissions.local_table', '=', 'visits'))
            ->leftJoin('projects as p', 'p.id', '=', DB::raw('COALESCE(mr.project_id, v.project_id)'))
            ->leftJoin('people as bp', 'bp.id', '=', 'mr.person_id');
    }

    protected function define(): array
    {
        $day = 'COALESCE(mr.visit_date, v.visit_date, DATE(kobo_submissions.submitted_at))';
        $groups = '';
        foreach (KoboReadService::STATUSES as $key => $statuses) {
            $groups .= " WHEN kobo_submissions.sync_status IN ('".implode("','", $statuses)."') THEN '{$key}'";
        }
        $status = "(CASE WHEN kobo_submissions.is_deleted_in_kobo = 1 THEN 'deleted'{$groups} ELSE 'other' END)";
        $name = "COALESCE(NULLIF(sv.display_name, ''), sv.kobo_name)";
        $visitors = DB::getDriverName() === 'sqlite'
            ? "(SELECT group_concat({$name}, '، ') FROM kobo_visit_visitors sv WHERE sv.kobo_submission_id = kobo_submissions.id AND sv.deleted_at IS NULL)"
            : "(SELECT GROUP_CONCAT({$name} ORDER BY sv.visitor_order SEPARATOR '، ') FROM kobo_visit_visitors sv WHERE sv.kobo_submission_id = kobo_submissions.id AND sv.deleted_at IS NULL)";
        [$beneficiary, $city] = $this->projectFields('project', ['beneficiary', 'city']);
        // A submission may have no project yet (an import error): its number is empty and has no link.
        $number = new Field('number', 'search.columns.number', 'number', 'p.project_number', with: ['row_city_code' => 'ci.code', 'row_project_id' => 'p.id'],
            cell: fn (object $row) => $row->row_project_id === null || $row->col_number === null ? ['text' => ''] : [
                'text' => ProjectNumberAllocator::display((string) $row->row_city_code, (int) $row->col_number),
                'href' => route('projects.show', ['locale' => app()->getLocale(), 'project' => $row->row_project_id]), 'ltr' => false, 'class' => 'hc-pnum',
            ]);

        return [
            new Field('date', 'kobo.date', 'date', $day, groupable: true),
            new Field('form', 'kobo.form', 'enum', 'kobo_submissions.form_uid', groupable: true, options: function () {
                $out = [];
                foreach (KoboForm::query()->join('cities as fc', 'fc.id', '=', 'kobo_forms.city_id')->orderBy('fc.id')->orderBy('kobo_forms.visit_type')->orderBy('kobo_forms.form_name')
                    ->get(['kobo_forms.form_uid', 'kobo_forms.form_name', 'fc.code as city_code']) as $form) {
                    $out[(string) $form->form_uid] = $form->form_name.' · '.$form->city_code;
                }

                return $out;
            }),
            new Field('visit_type', 'kobo.type', 'enum', 'f.visit_type', groupable: true,
                options: fn () => array_combine(['opening', 'monitoring', 'final'], array_map(fn ($t) => (string) __('kobo.types.'.$t), ['opening', 'monitoring', 'final']))),
            $number,
            $beneficiary,
            new Field('stage', 'kobo.stage', 'text', 'mr.visit_number'),
            new Field('visitors', 'kobo.visitors', 'text', $visitors, sortable: false),
            new Field('status', 'kobo.status', 'enum', $status, groupable: true,
                options: fn () => array_combine(array_keys(KoboReadService::STATUSES), array_map(fn ($s) => (string) __('kobo.statuses.'.$s), array_keys(KoboReadService::STATUSES)))),
            $city->withSql('kobo_submissions.city_id'),
        ];
    }

    public function defaultColumns(): array
    {
        return ['date', 'form', 'number', 'beneficiary', 'stage', 'visitors', 'status', 'city'];
    }

    protected function rowSelect(): array
    {
        return ['kobo_submissions.id as id'];
    }

    /** The Kobo screen's search: beneficiary name, project name, form name, submitter and submission reference (a project number is the parent's rule). */
    protected function searchColumns(): array
    {
        return ['bp.first_name', 'bp.father_name', 'bp.last_name', 'p.name', 'kobo_submissions.form_name', 'kobo_submissions.submitted_by', 'kobo_submissions.kobo_submission_id'];
    }

    protected function defaultOrder(Builder $query): void
    {
        $query->orderByDesc(DB::raw('COALESCE(mr.visit_date, v.visit_date, DATE(kobo_submissions.submitted_at))'))->orderByDesc('kobo_submissions.id');
    }

    /** A row is a submission: its record's person is not counted as a beneficiary or a household. */
    public function personKey(): ?string
    {
        return null;
    }

    public function familyKey(): ?string
    {
        return null;
    }
}
