<?php

namespace App\Support\Datasets;

use App\Models\Checklist;
use App\Services\Assessments\NeedAssessment;
use App\Services\ProjectNumberAllocator;
use App\Support\ProjectStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * X4 W2b part 2: "Check lists" (ChecklistSearch) as a workspace source: one row per checklist with its project, the home and project visits,
 * the professional test and trainings, the team and committee dates, the opinions of the key people, the team and the committee and the
 * total of the need-assessment marks. Everything is SQL except, as on the Search page, the three opinion texts and the marks total, which
 * a cell works out for its row (NeedAssessment, the figure the checklist page shows): they are shown and exported, not filtered or grouped.
 * Aliases: checklists, b (the checklist's person), wa (their application in the project), plus the shared project aliases.
 */
final class ChecklistsSearchDataset extends SearchTypeDataset
{
    /** @var array<string, int|string> marks total by "project-person", read by prime() for the rows being exported */
    private array $marks = [];

    /** @var array<int, iterable<object>> opinions by person, read by prime() for the rows being exported */
    private array $opinionRows = [];

    public function mode(): string
    {
        return 'checklists';
    }

    public function query(): Builder
    {
        return $this->withProject(Checklist::query(), 'checklists.project_id')
            ->join('people as b', fn ($j) => $j->on('b.id', '=', 'checklists.person_id')->whereNull('b.deleted_at'))
            ->leftJoin('project_applicants as wa', fn ($j) => $j->on('wa.project_id', '=', 'pr.id')->on('wa.person_id', '=', 'checklists.person_id')->whereNull('wa.deleted_at'));
    }

    protected function define(): array
    {
        $c = 'checklists';
        $text = fn (string $key, string $column) => new Field($key, 'search.columns.'.$key, 'text', "{$c}.{$column}");
        $date = fn (string $key, string $column) => new Field($key, 'search.columns.'.$key, 'date', "{$c}.{$column}", groupable: true);
        $flag = fn (string $key, string $column, string $set) => new Field($key, 'search.columns.'.$key, 'bool', "{$c}.{$column}", groupable: true,
            options: fn () => ['1' => __('search.flag.'.$set.'.on'), '0' => __('search.flag.'.$set.'.off')]);
        $member = fn (string $key, string $column) => $this->lookupField($key, "{$c}.{$column}", 'checklist_members');
        $count = fn (string $key, string $where) => new Field($key, 'search.columns.'.$key, 'number',
            "(SELECT COUNT(*) FROM checklist_member_opinions o WHERE o.person_id = {$c}.person_id AND o.deleted_at IS NULL AND LOWER(o.location) = '{$where}')", aggregatable: true);
        $worked = fn (string $key, \Closure $value) => new Field($key, 'search.columns.'.$key, 'text', 'NULL', filterable: false, sortable: false,
            with: ['row_ck_person' => "{$c}.person_id", 'row_ck_project' => 'pr.id'],
            cell: fn (object $row) => ['text' => (string) $value((int) $row->row_ck_project, (int) $row->row_ck_person)]);

        return [
            $this->numberField(),
            new Field('beneficiary', 'search.columns.beneficiary', 'text', 'b.first_name', sortable: false, sensitive: true,
                searchColumns: ['b.first_name', 'b.father_name', 'b.last_name'], with: ['row_b_last' => 'b.last_name'],
                cell: fn (object $row) => ['text' => trim($row->col_beneficiary.' '.$row->row_b_last)]),
            new Field('father', 'search.columns.father', 'text', 'b.father_name', sortable: false, sensitive: true),
            ...$this->projectFields('checklist', ['career', 'category', 'subcategory']),
            $this->lookupField('subtype', 'pr.project_subtype_id', 'project_subtypes'),
            // Shown as the project's state everywhere: icon and word.
            new Field('state', 'search.columns.state', 'lookup', 'cs.project_state_id', groupable: true, options: self::names('project_states'),
                with: ['row_state_en' => '(SELECT sn.name_en FROM project_states sn WHERE sn.id = cs.project_state_id)'],
                cell: fn (object $row) => $row->col_state === null ? [] : ['badge' => true, 'tone' => ProjectStatus::tone($row->row_state_en), 'icon' => ProjectStatus::icon($row->row_state_en), 'state_en' => $row->row_state_en]),
            new Field('work_years', 'search.columns.work_years', 'text', 'wa.work_years'),
            $flag('home_visit', 'has_home_visit', 'done'), $date('home_visit_date', 'home_visit_date'), $text('home_visit_time', 'home_visit_time'),
            $member('home_visitor1', 'home_visitor_1_id'), $member('home_visitor2', 'home_visitor_2_id'), $text('home_visit_note', 'home_visit_note'),
            $flag('project_visit', 'has_project_visit', 'done'), $date('project_visit_date', 'project_visit_date'), $text('project_visit_time', 'project_visit_time'),
            $member('project_visitor1', 'project_visitor_1_id'), $member('project_visitor2', 'project_visitor_2_id'), $text('project_visit_note', 'project_visit_note'),
            $text('visits_report', 'visits_report'),
            $flag('needs_test', 'needs_professional_test', 'need'), $text('test_need_note', 'professional_test_need_note'), $flag('test_done', 'has_professional_test', 'yes'),
            $date('test_date', 'professional_test_date'), $text('test_note', 'professional_test_note'), $text('test_result', 'professional_test_result'), $member('tester', 'professional_tester_id'),
            $flag('pro_training', 'has_professional_training', 'yes'), $text('pro_trainer', 'professional_trainer'), $text('pro_place', 'professional_training_place'),
            $date('pro_start', 'professional_training_start'), $date('pro_end', 'professional_training_end'), $text('pro_note', 'professional_training_note'), $text('pro_result', 'professional_training_result'),
            $flag('mgmt_training', 'has_management_training', 'yes'), $text('mgmt_trainer', 'management_trainer'), $text('mgmt_place', 'management_training_place'),
            $date('mgmt_date', 'management_training_date'), $text('mgmt_result', 'management_training_result'),
            $flag('social_training', 'has_social_media_training', 'yes'), $text('social_trainer', 'social_media_trainer'), $text('social_place', 'social_media_training_place'),
            $date('social_date', 'social_media_training_date'), $text('social_result', 'social_media_training_result'), $text('notes', 'notes'),
            new Field('rejection', 'search.columns.rejection', 'enum', "(CASE WHEN {$c}.rejection_message IS NULL THEN NULL WHEN {$c}.rejection_message > 0 THEN 'on' ELSE 'off' END)", groupable: true,
                options: fn () => ['on' => __('search.flag.sent.on'), 'off' => __('search.flag.sent.off')]),
            $date('rejection_date', 'rejection_message_date'),
            $count('key_people_count', 'k'), $worked('key_people', fn ($project, $person) => $this->opinions($person, 'k')),
            $date('team_date', 'team_date'), $count('team_count', 't'), $worked('team_opinion', fn ($project, $person) => $this->opinions($person, 't')),
            $date('committee_date', 'committee_date'), $count('committee_count', 'c'), $worked('committee_opinion', fn ($project, $person) => $this->opinions($person, 'c')),
            $worked('total_marks', fn ($project, $person) => $this->marks[$project.'-'.$person] ?? app(NeedAssessment::class)->compute($project, $person)['total'] ?? ''),
            ...$this->projectFields('checklist', ['city', 'donor']),
        ];
    }

    /** The project number opens the checklist of this person (the `person` address only for an applicant of the project, as the checklist list always did). */
    private function numberField(): Field
    {
        return new Field('number', 'search.columns.number', 'number', 'pr.project_number',
            with: ['row_city_code' => 'ci.code', 'row_project_id' => 'pr.id', 'row_person_id' => 'checklists.person_id', 'row_applicant_id' => 'wa.id'],
            cell: fn (object $row) => [
                'text' => ProjectNumberAllocator::display((string) $row->row_city_code, (int) $row->col_number),
                'href' => route('checklists.show', ['locale' => app()->getLocale(), 'project' => $row->row_project_id, 'person' => $row->row_applicant_id ? $row->row_person_id : null]),
                'ltr' => false, 'class' => 'hc-pnum',
            ]);
    }

    /** The marks and opinions of all the rows at once, only for the columns shown. */
    public function prime(Collection $rows): void
    {
        $this->marks = $this->opinionRows = [];
        $first = $rows->first();
        if ($first === null) {
            return;
        }
        if (property_exists($first, 'col_total_marks')) {
            $need = app(NeedAssessment::class)->computeMany($rows->map(fn ($r) => [(int) $r->row_ck_project, (int) $r->row_ck_person]));
            $this->marks = array_map(fn ($n) => $n['total'] ?? '', $need);
        }
        if (property_exists($first, 'col_key_people') || property_exists($first, 'col_team_opinion') || property_exists($first, 'col_committee_opinion')) {
            $people = $rows->map(fn ($r) => (int) $r->row_ck_person)->unique()->all();
            $this->opinionRows = $this->readOpinions($people) + array_fill_keys($people, []);
        }
    }

    /** @param  array<int, int>  $people  @return array<int, Collection<int, object>> by person */
    private function readOpinions(array $people): array
    {
        return DB::table('checklist_member_opinions as o')->leftJoin('checklist_members as m', 'm.id', '=', 'o.checklist_member_id')
            ->leftJoin('checklist_opinions as op', 'op.id', '=', 'o.checklist_opinion_id')
            ->whereIn('o.person_id', $people)->whereNull('o.deleted_at')->orderBy('o.id')
            ->get(['o.person_id', 'o.location', 'o.notes', 'o.name_notes', 'o.role_notes', 'm.name_ar as member_ar', 'm.name_en as member_en', 'op.name_ar as opinion_ar', 'op.name_en as opinion_en'])
            ->groupBy('person_id')->all();
    }

    /** The opinions of one place (k key people, t team, c committee) as the Search page writes them, one per line. */
    private function opinions(int $person, string $where): string
    {
        $en = app()->getLocale() === 'en';
        $pick = fn ($ar, $enName) => $en && (string) $enName !== '' ? (string) $enName : (string) $ar;

        return collect($this->opinionRows[$person] ?? $this->readOpinions([$person])[$person] ?? [])
            ->filter(fn ($o) => strtolower((string) $o->location) === $where)
            ->map(function ($o) use ($where, $pick) {
                $member = $pick($o->member_ar, $o->member_en);
                $notes = (string) $o->notes;
                if ($where === 'k') {
                    return implode(' - ', array_filter([(string) $o->name_notes, $member, (string) $o->role_notes, $notes], fn ($x) => $x !== ''));
                }

                return $member.' - '.$pick($o->opinion_ar, $o->opinion_en).($notes === '' ? '' : ' - '.$notes);
            })->implode("\n");
    }

    public function defaultColumns(): array
    {
        return ['number', 'beneficiary', 'state', 'home_visit', 'project_visit', 'test_done', 'team_date', 'committee_date', 'total_marks'];
    }

    protected function rowSelect(): array
    {
        return ['checklists.id as id'];
    }

    /** Newest project first, as the Search page. */
    protected function defaultOrder(Builder $query): void
    {
        $query->orderByDesc('pr.project_number')->orderBy('pr.city_id');
    }

    protected function searchColumns(): array
    {
        return ['b.first_name', 'b.father_name', 'b.last_name'];
    }
}
