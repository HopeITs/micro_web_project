<?php

namespace Tests\Feature;

use App\Livewire\ProfessionMeetingForm;
use App\Livewire\ProfessionMeetingList;
use App\Livewire\ProfessionMeetingReport;
use App\Models\WebAccount;
use App\Services\Field\ProfessionMeetingService;
use App\Services\ProjectNumberAllocator;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * M4.15 user scenarios: data entry saves a draft with only the profession and the date, then completes it and saves it final (every
 * required answers); final edits keep the status and only the administrator reopens it; participants link to the
 * projects of the profession (eligibility check); monitoring reads but cannot write; the report counts final meetings only and lists the
 * participants' interests; a stale page and a delete are handled; a meeting takes attachments.
 */
class ProfessionMeetingScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    /** A project that has a profession: its city, the profession and the display number. */
    private function project(): object
    {
        $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->whereNotNull('p.career_id')->whereNull('p.deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
                ->whereColumn('h.project_id', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at')->whereIn('s.name_en', ['Funded', 'Finished']))
            ->orderBy('p.id')
            ->first(['p.id', 'p.city_id', 'p.career_id', 'p.project_number', 'c.code']);
        $this->assertNotNull($project, 'The synthetic data has projects with a profession.');
        $project->display = ProjectNumberAllocator::display((string) $project->code, (int) $project->project_number);

        return $project;
    }

    /** A complete, valid final meeting for `$attendance` people. */
    private function complete(object $project, int $attendance = 2): array
    {
        $service = app(ProfessionMeetingService::class);
        $s = $service->blank();
        $s['careerIds'] = [(int) $project->career_id];
        $s['place'] = 'قاعة الكنيسة';
        $s['date'] = now()->toDateString();
        $s['invited'] = (string) ($attendance + 1);
        $s['attendance'] = (string) $attendance;
        foreach ($service->catalog()['questions'] as $q) {
            $first = $q->options->first();
            if ($q->answer_type === 'option_number') {
                $s['opt'][$first->id] = ['on' => false, 'n' => (string) $attendance, 'text' => $first->has_details || $first->is_other ? 'تفاصيل' : ''];
            } elseif ($q->answer_type === 'multi_option') {
                $s['opt'][$first->id] = ['on' => true, 'n' => '', 'text' => $first->has_details || $first->is_other ? 'تفاصيل' : ''];
            } elseif ($q->answer_type === 'text') {
                $s['tx'][$q->id] = 'إجابة';
            } elseif ($q->answer_type === 'brand_table') {
                $s['brands'] = "ماركة أ\nماركة ب";
            } elseif ($q->answer_type === 'participant_table' && (int) $q->number === 19) {
                $s['part'][$q->id] = [['project' => $project->display, 'name' => 'مشارك أول', 'speciality' => 'نجارة']];
            }
        }
        $s['comp'][1] = ['n' => (string) $attendance, 'reason' => 'كثرة المحلات'];
        $s['seasons'] = [['n' => (string) $attendance, 'from' => 'حزيران', 'to' => 'آب', 'reason' => 'الصيف']];
        $s['equipment'] = [['spec' => 'نجارة', 'items' => 'منشار']];
        $s['challenges'][0]['n'] = (string) $attendance;
        $s['challenges'][0]['solution'] = 'دعم مادي';
        $s['attendees'] = [];
        for ($i = 1; $i <= $attendance; $i++) {
            $s['attendees'][] = ['project' => $i === 1 ? $project->display : '', 'name' => 'حاضر '.$i, 'speciality' => ''];
        }
        foreach ($service->catalog()['sections'] as $section) {
            $s['minutes'][$section->id] = 'محضر '.$section->id;
        }

        return $s;
    }

    public function test_data_entry_saves_a_draft_then_edits_a_final_meeting(): void
    {
        $me = $this->as('role.data-entry');
        $project = $this->project();
        $this->get('/ar/profession-meetings')->assertOk()->assertSee(__('field.meeting.title', [], 'ar'));
        $this->get('/ar/profession-meetings/new?city='.$project->city_id)->assertOk()->assertSeeLivewire(ProfessionMeetingForm::class);

        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])
            ->call('saveDraft')->assertHasErrors(['careerIds', 'date', 'place'])
            ->assertDispatched('meeting-validation-failed')
            ->set('state.place', 'Test venue')->assertHasNoErrors('place')->assertHasErrors(['careerIds', 'date'])
            ->call('toggleCareer', (int) $project->career_id)->assertHasNoErrors('careerIds')->assertHasErrors('date')
            ->set('state.date', now()->toDateString())->assertHasNoErrors();
        $this->assertSame(0, DB::table('profession_meetings')->count());
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])
            ->set('state.careerIds', [(int) $project->career_id])
            ->set('state.date', now()->toDateString())
            ->set('state.place', 'Test venue')
            ->call('saveDraft')->assertHasNoErrors();
        $meeting = DB::table('profession_meetings')->first();
        $this->assertSame('draft', $meeting->record_state);
        $this->assertSame('Test venue', $meeting->place);
        $this->assertSame($me->id, (int) $meeting->program_registrar_account_id);
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'profession_meetings.saved')->where('subject_id', $meeting->id)->exists());

        // Final: an incomplete draft is refused with the reasons, nothing becomes final.
        $fields = app(ProfessionMeetingService::class)->catalog()['questions']->mapWithKeys(fn ($q) => [
            (int) $q->number => match ((int) $q->number) {
                6 => 'competition', 8 => 'season', 10 => 'brands', 12 => 'equipment', 16 => 'challenge', default => 'question'.$q->id,
            },
        ]);
        Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $meeting->id])->call('saveFinal')
            ->assertHasErrors($fields->only(range(1, 18))->values()->all())
            ->assertHasNoErrors($fields->only(range(19, 22))->values()->all());
        $this->assertSame('draft', DB::table('profession_meetings')->where('id', $meeting->id)->value('record_state'));

        // Invalid numeric values are still refused.
        $bad = $this->complete($project);
        $bad['challenges'][0]['n'] = '-1';
        Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $meeting->id])->set('state', $bad)->call('saveFinal')->assertHasErrors('challenge');

        // A complete meeting saves as final and links the participant to the project.
        $complete = $this->complete($project);
        $complete['challenges'][0]['n'] = '1';
        $complete['comp'][1]['n'] = '4';
        array_pop($complete['attendees']);
        array_pop($complete['minutes']);
        Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $meeting->id])->set('state', $complete)->call('saveFinal')->assertHasNoErrors();
        $final = DB::table('profession_meetings')->where('id', $meeting->id)->first();
        $this->assertSame('final', $final->record_state);
        $this->assertSame([3, 2, 1], [(int) $final->invited_count, (int) $final->attendance_count, (int) $final->absence_count]);
        $this->assertSame(1, DB::table('profession_meeting_attendees')->where('profession_meeting_id', $meeting->id)->count());
        $this->assertSame((int) $project->id, (int) DB::table('profession_meeting_participants')->where('profession_meeting_id', $meeting->id)->value('project_id'));
        $this->assertSame(2, DB::table('profession_meeting_brands')->where('profession_meeting_id', $meeting->id)->count());
        $this->assertSame(4, DB::table('profession_meeting_minutes')->where('profession_meeting_id', $meeting->id)->count());
        $this->assertGreaterThan(8, DB::table('profession_meeting_option_answers')->where('profession_meeting_id', $meeting->id)->count());

        // Data entry can edit it as final but cannot downgrade or reopen it.
        Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $meeting->id])->assertSee(__('field.meeting.final_edit_hint'))->assertDontSee(__('field.meeting.reopen'))
            ->call('saveDraft')->assertHasErrors('state');

        Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $meeting->id])
            ->set('state.place', 'Updated after finalization')->call('saveFinal')->assertHasNoErrors();
        $saved = DB::table('profession_meetings')->where('id', $meeting->id)->first();
        $this->assertSame('final', $saved->record_state);
        $this->assertSame('Updated after finalization', $saved->place);

        // The administrator reopens it as a draft; data entry can edit again.
        $this->as('role.administrator');
        Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $meeting->id])->assertSee(__('field.meeting.reopen'))->call('reopen');
        $this->assertSame('draft', DB::table('profession_meetings')->where('id', $meeting->id)->value('record_state'));
    }

    public function test_the_specialization_boxes_suggest_the_stored_specializations(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        DB::table('projects')->where('id', $project->id)->update(['speciality' => '  تصليح موبايلات ']);
        DB::table('projects')->where('id', '<>', $project->id)->limit(2)->update(['speciality' => '—']);
        $suggested = app(ProfessionMeetingService::class)->specialities();
        $this->assertContains('تصليح موبايلات', $suggested, 'Stored values are trimmed.');
        $this->assertNotContains('—', $suggested, 'Dash-only values are not suggested.');
        Livewire::test(ProfessionMeetingForm::class, ['city' => (int) $project->city_id])
            ->assertSeeHtml('<script type="application/json" id="meeting-specialities">')->assertSeeHtml('x-data="meetingSuggest(')
            ->assertViewHas('specialities', fn (array $values) => in_array('تصليح موبايلات', $values, true));
    }

    public function test_eligibility_check_and_unknown_project_numbers(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $service = app(ProfessionMeetingService::class);
        $account = auth()->user();

        $list = $service->beneficiaries($account, (int) $project->city_id, [(int) $project->career_id]);
        $this->assertTrue($list->contains('project', $project->display));
        $prefix = substr((string) $project->project_number, 0, -1);
        $this->assertTrue($service->beneficiaries($account, (int) $project->city_id, [(int) $project->career_id], $prefix)->contains('project', $project->display));
        $this->assertSame(0, $service->beneficiaries($account, (int) $project->city_id, [])->count());

        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state.careerIds', [(int) $project->career_id])->assertSee($project->display)
            ->call('addAttendee', $project->display, 'مستفيد')->assertSet('state.attendees.0.project', $project->display);

        // The row's project box suggests by a bare number and picks with a click (the shared way to choose a project).
        $bare = preg_replace('/\\D/', '', $project->display);
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state.careerIds', [(int) $project->career_id])->call('addRow', 'attendees')
            ->call('focusRow', 'attendees.0')->set('state.attendees.0.project', $bare)->assertSeeHtml('data-pick-row="'.$project->display.'"')
            ->call('pickRow', 'attendees.0', $project->display)->assertSet('state.attendees.0.project', $project->display);

        $state = $this->complete($project);
        $state['attendees'][1]['project'] = 'ZZZ-9999';
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $state)->call('saveFinal')->assertHasErrors('attendees');
        $this->assertSame(0, DB::table('profession_meetings')->count());

        $state = $this->complete($project);
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $state)->call('saveDraft')->assertHasNoErrors();
        $meetingId = DB::table('profession_meetings')->value('id');
        DB::table('project_state_history')->where('project_id', $project->id)->update(['is_current' => false]);

        $this->assertFalse($service->beneficiaries($account, (int) $project->city_id, [(int) $project->career_id])->contains('project', $project->display));
        Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $meetingId])->call('saveDraft')->assertHasNoErrors();
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $state)->call('saveDraft')->assertHasErrors('attendees');
    }

    public function test_monitoring_works_like_the_desktop_flag_and_others_are_refused(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $this->complete($project))->call('saveFinal')->assertHasNoErrors();
        $id = (int) DB::table('profession_meetings')->value('id');

        // The monitoring duty (desktop IsME) holds profession_meetings.manage already; may also edit a final meeting.
        $this->as('role.monitoring');
        $this->get('/ar/profession-meetings')->assertOk();
        $this->get('/ar/profession-meetings/'.$id)->assertOk()->assertSee(__('field.meeting.final_edit_hint', [], 'ar'));
        $this->get('/ar/profession-meetings/new?city='.$project->city_id)->assertOk();
        Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $id])->call('saveDraft')->assertHasErrors('state')->assertDontSee(__('field.meeting.reopen'));
        $this->assertSame(0, DB::table('profession_meetings')->whereNotNull('deleted_at')->count());

        foreach (['role.financial', 'role.guest'] as $username) {
            $this->as($username);
            $this->get('/ar/profession-meetings')->assertForbidden();
            $this->get('/ar/profession-meetings/'.$id)->assertForbidden();
            $this->get('/ar/profession-meetings/new?city='.$project->city_id)->assertForbidden();
            $this->get('/ar/profession-meetings/report')->assertForbidden();
        }
    }

    public function test_the_report_counts_final_meetings_and_lists_interests(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $this->complete($project, 3))->call('saveFinal')->assertHasNoErrors();
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state.careerIds', [(int) $project->career_id])->set('state.date', now()->toDateString())->set('state.place', 'Test venue')->call('saveDraft')->assertHasNoErrors();

        $this->as('role.administrator');
        $page = $this->get('/ar/profession-meetings/report')->assertOk();
        $report = app(ProfessionMeetingService::class)->report(auth()->user(), []);
        $this->assertSame([1, 4, 3, 1], [(int) $report['totals']->meetings, (int) $report['totals']->invited, (int) $report['totals']->attending, (int) $report['totals']->absent]);
        $this->assertSame(1, $report['drafts']);
        $this->assertSame(19, (int) $report['interests'][0]->number);
        $this->assertSame('مشارك أول', $report['interests'][0]->people[0]->name);
        $this->assertSame($project->display, $report['interests'][0]->people[0]->project);
        $page->assertSee('مشارك أول');
        $this->get('/en/profession-meetings/report?year='.now()->year)->assertOk()->assertSee('Statistics and interests');
        $this->get('/ar/profession-meetings/report/print')->assertOk()->assertSee('تقرير إحصاءات لقاءات المهن')->assertSee('ماركة أ');
        $this->get('/ar/profession-meetings/report/print?question=8')->assertOk()->assertSee('حزيران')->assertSee('آب');
        $this->get('/ar/profession-meetings?state=draft')->assertOk();
    }

    public function test_the_report_filters_are_live_multi_choice_and_old_links_still_open(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $other = (int) DB::table('careers')->where('id', '<>', $project->career_id)->orderBy('id')->value('id');
        $otherCity = (int) DB::table('cities')->where('id', '<>', $project->city_id)->orderBy('id')->value('id');
        foreach ([2, 5] as $attending) {
            $state = $this->complete($project, $attending);
            Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $state)->call('saveFinal')->assertHasNoErrors();
        }
        $ids = DB::table('profession_meetings')->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $ids);
        // Meeting 1: this career, 2023, the project's city; meeting 2: the other career, 2024, another city.
        DB::table('profession_meetings')->where('id', $ids[0])->update(['meeting_date' => '2023-05-01']);
        DB::table('profession_meetings')->where('id', $ids[1])->update(['meeting_date' => '2024-05-01', 'city_id' => $otherCity]);
        DB::table('profession_meeting_careers')->where('profession_meeting_id', $ids[0])->update(['career_id' => (int) $project->career_id]);
        DB::table('profession_meeting_careers')->where('profession_meeting_id', $ids[1])->update(['career_id' => $other]);

        $this->as('role.administrator');
        $service = app(ProfessionMeetingService::class);
        $sum = fn (array $f) => array_map(fn ($k) => (int) $service->report(auth()->user(), $f)['totals']->{$k}, ['meetings', 'invited', 'attending', 'absent']);
        $one = $sum(['years' => [2023]]);
        $two = $sum(['years' => [2024]]);
        $this->assertSame([1, 1], [$one[0], $two[0]]);
        $this->assertSame(array_map(fn ($a, $b) => $a + $b, $one, $two), $sum(['years' => [2023, 2024]]));
        $this->assertSame(array_map(fn ($a, $b) => $a + $b, $one, $two), $sum(['careers' => [(int) $project->career_id, $other]]));
        $this->assertSame($one, $sum(['careers' => [(int) $project->career_id]]));
        $this->assertSame($two, $sum(['cities' => [$otherCity]]));
        $this->assertSame($sum([]), $sum(['cities' => [$otherCity, (int) $project->city_id]]));

        // Live filters on the page; the old single-choice link maps to the equivalent choices.
        Livewire::test(ProfessionMeetingReport::class)->assertSet('years', [])
            ->call('togglePick', 'years', '2023')->assertSet('years', [2023])->call('togglePick', 'years', '2024')->assertSet('years', [2023, 2024])
            ->call('togglePick', 'careers', (string) $other)->assertSet('careers', [$other])->call('togglePick', 'years', '2023')->assertSet('years', [2024])
            ->call('clearFilters')->assertSet('years', [])->assertSet('careers', []);
        Livewire::withQueryParams(['year' => 2023, 'career' => (int) $project->career_id, 'cities' => [(int) $project->city_id]])->test(ProfessionMeetingReport::class)
            ->assertSet('years', [2023])->assertSet('careers', [(int) $project->career_id])->assertSet('cities', [(int) $project->city_id]);
        $this->get('/ar/profession-meetings/report?year=2023&career='.$project->career_id)->assertOk()->assertSee(__('field.meeting.back', [], 'ar'))->assertSee(route('meetings.index', ['locale' => 'ar']), false);
        $full = $this->get('/ar/profession-meetings/report/export?years[]=2023&years[]=2024')->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringStartsWith('PK', $full->streamedContent());
        $question = $this->get('/en/profession-meetings/report/export?question=4&from=2024-05-01&to=2024-05-01')->assertOk()
            ->assertDownload('profession-meetings-question-4.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'meeting-export-');
        file_put_contents($path, $question->streamedContent());
        $zip = new \ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('Share of selections (%)', $sheet);
            $xml = simplexml_load_string($sheet);
            $xml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            // Title, scope line and a spacer above the red header row (row 4); the first option is on row 5.
            $this->assertSame('1', (string) $xml->xpath('//x:c[@r="B5"]/x:v')[0]);
            $this->assertSame('100', (string) $xml->xpath('//x:c[@r="C5"]/x:v')[0]);
            $this->assertStringStartsWith('A4:C', (string) ($xml->xpath('//x:autoFilter/@ref')[0] ?? ''));
        } finally {
            $zip->close();
            unlink($path);
        }

        foreach (['role.financial', 'role.guest'] as $username) {
            $this->as($username);
            $this->get('/ar/profession-meetings/report?years[]=2023')->assertForbidden();
            $this->get('/ar/profession-meetings/report/export')->assertForbidden();
        }
    }

    public function test_the_list_filters_by_state_year_and_every_career_of_a_meeting(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $service = app(ProfessionMeetingService::class);
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $this->complete($project))->call('saveFinal')->assertHasNoErrors();
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state.careerIds', [(int) $project->career_id])->set('state.date', now()->toDateString())->set('state.place', 'Test venue')->call('saveDraft')->assertHasNoErrors();
        $final = DB::table('profession_meetings')->where('record_state', 'final')->first();
        $other = (int) DB::table('careers')->where('id', '<>', $project->career_id)->value('id');
        $this->assertGreaterThan(0, $other);
        // An extra profession of the final meeting (not its own career).
        DB::table('profession_meeting_careers')->insert(['profession_meeting_id' => $final->id, 'city_id' => $final->city_id, 'career_id' => $other, 'created_at' => now(), 'updated_at' => now()]);

        $list = fn () => Livewire::test(ProfessionMeetingList::class);
        $this->assertSame(2, $list()->viewData('rows')->total());
        $this->assertSame(1, $list()->set('filters', ['record_state' => ['op' => 'in', 'values' => ['draft']]])->viewData('rows')->total());
        $this->assertSame(1, $list()->set('filters', ['record_state' => ['op' => 'in', 'values' => ['final']]])->viewData('rows')->total());
        $this->assertSame(1, $list()->set('filters', ['career' => ['op' => 'in', 'values' => [(string) $other]]])->viewData('rows')->total());
        $this->assertSame(1, $list()->set('filters', ['career' => ['op' => 'not_in', 'values' => [(string) $other]]])->viewData('rows')->total());
        $year = now()->year;
        $this->assertSame(2, $list()->set('filters', ['meeting_date' => ['op' => 'between', 'values' => [$year.'-01-01', $year.'-12-31']]])->viewData('rows')->total());
        $this->assertSame(0, $list()->set('filters', ['meeting_date' => ['op' => 'between', 'values' => ['2001-01-01', '2001-12-31']]])->viewData('rows')->total());

        // X7 T8b: tabs «الكل» / draft / final with counts; a click filters; the counts ignore their own filter.
        $tabs = fn ($l) => collect($l->viewData('listBar')['tabs'])->keyBy('key');
        $bar = $list();
        $this->assertSame([2, 1, 1], [$tabs($bar)['all']['count'], $tabs($bar)['draft']['count'], $tabs($bar)['final']['count']]);
        $bar->call('selectTab', 'draft');
        $this->assertSame(1, $bar->viewData('rows')->total());
        $this->assertTrue($tabs($bar)['draft']['active']);
        $this->assertSame([2, 1], [$tabs($bar)['all']['count'], $tabs($bar)['final']['count']]);
        $bar->call('selectTab', 'all');
        $this->assertSame(2, $bar->viewData('rows')->total());

        // The old addresses still work (state, year, career) and the page shows the shared bar and the count.
        $this->get('/ar/profession-meetings?state=draft')->assertOk()->assertSeeLivewire(ProfessionMeetingList::class)->assertSee('hc-filter-bar', false);
        $this->assertSame(1, Livewire::withQueryParams(['state' => 'draft'])->test(ProfessionMeetingList::class)->viewData('rows')->total());
        $this->assertSame(1, Livewire::withQueryParams(['career' => $other, 'year' => $year])->test(ProfessionMeetingList::class)->viewData('rows')->total());
        $list()->set('search', 'لا يوجد هنا')->assertSee(__('field.meeting.empty', [], 'ar'));

        // Without the capability the list is refused, also when the component is driven directly.
        $this->as('role.financial');
        $this->get('/ar/profession-meetings')->assertForbidden();
        Livewire::test(ProfessionMeetingList::class)->assertForbidden();
    }

    public function test_stale_pages_deletes_and_attachments(): void
    {
        $me = $this->as('role.data-entry');
        $project = $this->project();
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state.careerIds', [(int) $project->career_id])->set('state.date', now()->toDateString())->set('state.place', 'Test venue')->call('saveDraft')->assertHasNoErrors();
        $id = (int) DB::table('profession_meetings')->value('id');

        // Two editors: the second save is refused because the page is older than the stored meeting.
        $first = Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $id]);
        $second = Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $id]);
        DB::table('profession_meetings')->where('id', $id)->update(['updated_at' => now()->addMinute()]);
        $first->call('saveDraft')->assertStatus(409);
        $this->assertSame('draft', DB::table('profession_meetings')->where('id', $id)->value('record_state'));

        // The meeting page carries the attachments panel.
        $this->get('/ar/profession-meetings/'.$id)->assertOk()->assertSee(__('attachments.title', [], 'ar'));

        // Delete: soft, audited; the list and the page no longer show it.
        $fresh = Livewire::test(ProfessionMeetingForm::class, ['meetingId' => $id]);
        $fresh->call('delete')->assertHasNoErrors();
        $this->assertNotNull(DB::table('profession_meetings')->where('id', $id)->value('deleted_at'));
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'profession_meetings.deleted')->where('subject_id', $id)->exists());
        $this->get('/ar/profession-meetings/'.$id)->assertNotFound();
    }

    public function test_the_guild_none_choice_excludes_the_other_guild_options(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $guild = app(ProfessionMeetingService::class)->catalog()['questions']->firstWhere('number', ProfessionMeetingService::GUILD_QUESTION);
        $none = ProfessionMeetingService::exclusiveOption($guild);
        $this->assertNotNull($none, 'Q9 has a plain "none" option.');
        $first = (int) $guild->options->firstWhere('id', '<>', $none)->id;

        // As on the desktop: ticking "none" unticks the others, and ticking another option unticks "none".
        $form = Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $this->complete($project))
            ->set('state.opt.'.$first.'.on', true)->set('state.opt.'.$first.'.text', 'نقابة النجارين')->set('state.opt.'.$none.'.on', true)
            ->assertSet('state.opt.'.$none.'.on', true)->assertSet('state.opt.'.$first.'.on', false)->assertSet('state.opt.'.$first.'.text', '')
            ->set('state.opt.'.$first.'.on', true)->assertSet('state.opt.'.$first.'.on', true)->assertSet('state.opt.'.$none.'.on', false);
        $form->set('state.opt.'.$first.'.text', 'نقابة النجارين')->call('saveFinal')->assertHasNoErrors();

        // A request that ticks "none" but still carries a name beside an unticked option does not keep it.
        $state = $this->complete($project);
        $state['opt'][$first] = ['on' => false, 'n' => '', 'text' => 'نقابة قديمة'];
        $state['opt'][$none] = ['on' => true, 'n' => '', 'text' => ''];
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $state)->call('saveDraft')->assertHasNoErrors();
        $this->assertSame(0, DB::table('profession_meeting_option_answers')->where('other_text', 'نقابة قديمة')->count());

        // A request that still sends both is refused, draft or final.
        $state = $this->complete($project);
        $state['opt'][$first] = ['on' => true, 'n' => '', 'text' => 'نقابة'];
        $state['opt'][$none] = ['on' => true, 'n' => '', 'text' => ''];
        $this->expectException(ValidationException::class);
        app(ProfessionMeetingService::class)->validateForm(auth()->user(), (int) $project->city_id, null, $state, false);
    }

    public function test_written_answers_interest_export_and_city_comparison(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $this->complete($project, 3))->call('saveFinal')->assertHasNoErrors();
        $meeting = (int) DB::table('profession_meetings')->value('id');
        $person = DB::table('people')->where('city_id', $project->city_id)->orderBy('id')->first(['id']);
        DB::table('people')->where('id', $person->id)->update(['mobile' => '0999111222']);
        DB::table('profession_meeting_participants')->where('profession_meeting_id', $meeting)->update(['person_id' => $person->id]);

        $this->as('role.administrator');
        $service = app(ProfessionMeetingService::class);
        $stored = DB::table('profession_meeting_option_answers')->whereNotNull('other_text')->first(['profession_option_id', 'other_text']);
        $this->assertContains($stored->other_text, $service->optionTexts()[(int) $stored->profession_option_id] ?? [], 'A written text is suggested again for its option.');
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->assertSee('meeting-option-texts', false);
        $report = $service->report(auth()->user(), []);

        // The texts written beside "Other" / details are listed per question, and the page lets the bar open them.
        $guild = $report['chartQuestions']->firstWhere('number', ProfessionMeetingService::GUILD_QUESTION);
        $this->assertSame('تفاصيل', $guild->written->first()->text);
        $this->assertSame($meeting, $guild->written->first()->meeting);
        Livewire::test(ProfessionMeetingReport::class)->set('question', ProfessionMeetingService::GUILD_QUESTION)
            ->assertSeeHtml('id="meeting-written-answers"')->assertSeeHtml('data-keys=')->assertSee('تفاصيل');

        // The interested people come with their mobile numbers, one row per person.
        $this->assertSame('0999111222', $report['interests'][0]->people[0]->mobile);
        $this->get('/ar/profession-meetings/report')->assertOk()->assertSee('0999111222');
        $sheets = $this->workbook($this->get('/ar/profession-meetings/report/interests?interest=19')->assertOk()->assertDownload('profession-meetings-interests-q19.xlsx'));
        $this->assertCount(1, $sheets, 'One sheet per kind of participation, nothing else.');
        $this->assertStringContainsString('0999111222', $sheets[0]);
        $this->assertStringContainsString('مشارك أول', $sheets[0]);
        $none = $this->workbook($this->get('/ar/profession-meetings/report/interests?people[]=p999999')->assertOk());
        $this->assertStringNotContainsString('0999111222', $none[0], 'Only the ticked people are exported.');
        $this->get('/ar/profession-meetings/report/interests?interest=7')->assertSessionHasErrors('interest');

        // Two cities side by side: each city's totals, and the meeting city has every answer.
        $this->as('role.administrator');
        $otherCity = (int) DB::table('cities')->where('id', '<>', $project->city_id)->orderBy('id')->value('id');
        $comparison = $service->compareCities(auth()->user(), [], [(int) $project->city_id, $otherCity]);
        $this->assertNotNull($comparison);
        $this->assertSame([1, 0], [(int) $comparison['totals'][0]->meetings, (int) $comparison['totals'][1]->meetings]);
        $first = $comparison['charts']->firstWhere('number', 1)->options->first();
        $this->assertSame([3, 0], $first['counts']);
        $this->assertNull($service->compareCities(auth()->user(), [], [(int) $project->city_id, (int) $project->city_id]), 'The two cities must differ.');
        Livewire::test(ProfessionMeetingReport::class)->set('compare', true)->assertSet('pair', fn ($pair) => count($pair) === 2)
            ->call('setPair', 0, (int) $project->city_id)->call('setPair', 1, $otherCity)
            ->assertSee(__('field.meeting.difference'))->assertViewHas('comparedChart', fn ($chart) => $chart !== null);
        $compared = $this->workbook($this->get('/ar/profession-meetings/report/export?question=1&pair[]='.$project->city_id.'&pair[]='.$otherCity)->assertOk()
            ->assertDownload('profession-meetings-compare-1.xlsx'));
        $this->assertStringContainsString(__('field.meeting.difference', [], 'ar'), $compared[0]);
    }

    /** @return list<string> the XML of every sheet of a downloaded workbook, with the shared strings written in */
    private function workbook(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'meeting-book-');
        file_put_contents($path, $response->streamedContent());
        $zip = new \ZipArchive;
        $zip->open($path);
        $sheets = [];
        for ($n = 1; ($xml = $zip->getFromName('xl/worksheets/sheet'.$n.'.xml')) !== false; $n++) {
            $sheets[] = $xml;
        }
        $zip->close();
        unlink($path);

        return $sheets;
    }

    /** X17.3.3: the meetings and their statistics in the new look: title and count, chips, filters and order from the column names, the new meeting only with its right. */
    public function test_the_list_and_the_statistics_in_the_new_look_say_their_conditions(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $this->complete($project))->call('saveFinal')->assertHasNoErrors();
        $html = $this->get('/ar/profession-meetings?new=1')->assertOk()->assertSee('data-list-plain', false)->assertSee(__('field.meeting.all_title', [], 'ar'))->assertSee(__('field.meeting.new', [], 'ar'))->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $page = Livewire::test(ProfessionMeetingList::class)->assertSee(trans_choice('field.meeting.count_meetings', 1, ['count' => 1]))->assertSeeHtml('data-meeting-link');
        $page->call('sortTo', '-date')->assertSet('sort', 'date')->assertSet('dir', 'desc')->assertSeeHtml('aria-sort="descending"')->call('sortTo', 'nonsense')->assertSet('sort', '');
        $page->call('toggleColumnValue', 'record_state', 'draft')->assertDontSee(__('field.meeting.all_title'))->assertSee(__('field.meeting.empty'));
        $page->call('removeFilter', 'record_state')->assertSee(__('field.meeting.all_title'));

        $report = Livewire::test(ProfessionMeetingReport::class)->assertSee(__('field.meeting.report_all_title'))->assertSeeHtml('meeting-export-pdf')->assertSeeHtml('meeting-export-excel');
        $report->call('togglePick', 'years', (string) substr((string) DB::table('profession_meetings')->value('meeting_date'), 0, 4))->assertDontSee(__('field.meeting.report_all_title'))->assertSeeHtml(e("removeFilter('years')"))
            ->call('removeFilter', 'years')->assertSee(__('field.meeting.report_all_title'));
        $this->assertSame(1, substr_count($this->get('/ar/profession-meetings/report')->getContent(), '<h1'));

        $this->as('role.national_viewer');
        $this->get('/ar/profession-meetings')->assertOk()->assertDontSee(__('field.meeting.new', [], 'ar'));
        $this->as('role.financial');
        $this->get('/ar/profession-meetings/report')->assertForbidden();
    }

    public function test_the_form_is_a_list_of_sections_and_a_reader_sees_text(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        Livewire::test(ProfessionMeetingForm::class, ['city' => $project->city_id])->set('state', $this->complete($project))->call('saveFinal')->assertHasNoErrors();
        $id = (int) DB::table('profession_meetings')->value('id');

        $html = $this->get('/ar/profession-meetings/'.$id)->assertOk()->assertSee('formPage({ guard: false })', false)->getContent();
        foreach (['meeting-details', 'meeting-section-1', 'meeting-section-5', 'meeting-attendees', 'meeting-eligibility', 'meeting-minutes'] as $section) {
            $this->assertStringContainsString('id="'.$section.'"', $html, $section);
        }
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSame(1, substr_count($html, 'class="fm-bar'));
        foreach (['state.date', 'state.place', 'state.invited', 'state.attendance', 'state.brands', 'state.notes'] as $model) {
            $this->assertMatchesRegularExpression('/(wire:model[a-z0-9.]*|data-notes-field)="'.preg_quote($model, '/').'"/', $html, $model);
        }

        $this->as('role.national_viewer');
        $read = $this->get('/ar/profession-meetings/'.$id)->assertOk()->assertSee('حاضر 1')->assertSee('كثرة المحلات')->assertSee('منشار')->assertSee('دعم مادي')->getContent();
        $this->assertStringNotContainsString('class="fm-bar', $read);
        $this->assertStringNotContainsString('wire:model="state', $read);
        $this->assertStringNotContainsString('wire:model.live="state', $read);
        $this->assertStringNotContainsString('wire:model.blur="state', $read);
    }
}
