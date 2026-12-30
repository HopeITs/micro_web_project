<?php

namespace Tests\Feature;

use App\Livewire\AgendaPage;
use App\Livewire\ProjectFollowPath;
use App\Models\WebAccount;
use App\Services\Agenda\Agenda;
use App\Services\Desk\Today;
use App\Services\FollowUp\FollowPath;
use App\Services\Lifecycle\LifecycleService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** X13.2: the team agenda — planning activities, doing them, and the link with the follow-up path both ways. */
class AgendaScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    /** A project of Aleppo under review with nothing proved yet; returns [id, number as typed]. */
    private function project(int $skip = 0): array
    {
        $p = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'ALP')->whereNull('p.deleted_at')->orderBy('p.id')->skip($skip)->first(['p.id', 'p.project_number', 'p.city_id']);
        DB::table('project_state_history')->where('project_id', $p->id)->update(['is_current' => false]);
        DB::table('project_state_history')->insert(['city_id' => $p->city_id, 'project_id' => $p->id, 'project_state_id' => DB::table('project_states')->where('name_en', 'Under Review')->value('id'),
            'changed_on' => now()->toDateString(), 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('projects')->where('id', $p->id)->update(['responsible_account_id' => null]);
        DB::table('checklists')->where('project_id', $p->id)->update(['deleted_at' => now()]);

        return [(int) $p->id, 'ALP-'.$p->project_number];
    }

    private function kind(string $name): int
    {
        return (int) DB::table('activity_kinds')->where('name_ar', $name)->value('id');
    }

    private function stepStatus(int $project, string $step): string
    {
        $path = app(FollowPath::class)->paths(DB::table('projects')->where('id', $project)->get())[$project];

        return collect($path['steps'])->firstWhere('name_ar', $step)['status'];
    }

    public function test_the_owners_activities_are_installed_with_their_steps(): void
    {
        $this->assertSame(23, DB::table('activity_kinds')->count());
        $this->assertSame('external', DB::table('activity_kinds')->where('name_ar', 'توقيع العقد')->value('place'));
        $this->assertSame((int) DB::table('follow_steps')->where('name_ar', 'توقيع العقد')->value('id'), (int) DB::table('activity_kinds')->where('name_ar', 'توقيع العقد')->value('follow_step_id'));
        $this->assertSame(19, DB::table('activity_kinds')->whereNotNull('follow_step_id')->count());
        $this->assertFalse((bool) DB::table('activity_kinds')->where('name_ar', 'اجتماع')->value('needs_project'));
    }

    public function test_a_volunteer_plans_and_does_an_activity_and_the_path_follows(): void
    {
        $volunteer = $this->account('role.data-entry');
        [$project, $number] = $this->project();
        $today = now()->toDateString();
        $this->actingAs($volunteer);
        $this->get('/ar/agenda')->assertOk()->assertSee(__('agenda.title'))->assertSeeLivewire(AgendaPage::class);

        // Plan a shop visit for the project, with the volunteer on it.
        $page = Livewire::test(AgendaPage::class)->call('add')
            ->set('form.kind_id', (string) $this->kind('زيارة محل'))->set('form.project', $number)->set('form.starts_at', '10:00')->set('form.ends_at', '11:00')
            ->set('form.team', [(string) $volunteer->id])->call('save')->assertHasNoErrors()->assertSee(__('agenda.saved'));
        $activity = (int) DB::table('activities')->value('id');
        $page->assertSeeHtml('data-activity="'.$activity.'" data-status="scheduled"')->assertSeeHtml('data-day="'.$today.'"');
        $this->assertSame(['scheduled', $project], [DB::table('activities')->value('status'), (int) DB::table('activities')->value('project_id')]);
        $this->assertSame('open', $this->stepStatus($project, 'زيارة المحل'));

        // It shows on the desk; "done" first asks for the visit itself (the checklist record), then ticks the step of the path.
        // Today's activity is in its own card, by hour; one whose day has passed is asked of the volunteer instead.
        $home = fn () => app(Today::class)->build($volunteer);
        $late = fn () => array_column(collect($home()['segments'])->firstWhere('key', 'agenda')['rows'] ?? [], 'id');
        $this->assertSame([[$activity, '10:00']], array_map(fn ($r) => [$r['id'], $r['time']], $home()['agenda']['rows']));
        $this->assertSame([], $late());
        $this->get('/ar')->assertSee('data-agenda="1"', false)->assertSee('data-activity="'.$activity.'"', false)->assertDontSee('data-segment="agenda"', false);
        DB::table('activities')->update(['on_date' => now()->subDays(2)->toDateString()]);
        $this->assertSame([[], [$activity]], [$home()['agenda']['rows'], $late()]);
        $this->get('/ar')->assertSee('data-segment="agenda"', false)->assertSee(__('desk.agenda.none'));
        DB::table('activities')->update(['on_date' => $today]);
        $page->call('markDone', $activity)->assertSeeHtml('data-proof="checklist_shop_visit"');
        $this->assertSame('scheduled', DB::table('activities')->value('status'));
        $page->set('proofWin.data.visitor_1', (string) $this->teamMember())->call('saveProof')->assertHasNoErrors()
            ->assertSee(__('agenda.proof.recorded', ['record' => __('agenda.proof.labels.checklist_shop_visit')]));
        $this->assertSame($today, substr((string) DB::table('checklists')->where('project_id', $project)->whereNull('deleted_at')->value('project_visit_date'), 0, 10));
        $this->assertSame('done', DB::table('activities')->value('status'));
        $this->assertSame('done', $this->stepStatus($project, 'زيارة المحل'));

        // The other way: a step ticked by hand on the path (the lawyer check, which has no record) shows its scheduled activity done.
        $this->state($project, 'Accepted');
        $page->call('add')->set('form.kind_id', (string) $this->kind('كشف محامي'))->set('form.project', $number)->set('form.team', [(string) $volunteer->id])->call('save')->assertHasNoErrors();
        $second = (int) DB::table('activities')->max('id');
        DB::table('projects')->where('id', $project)->update(['responsible_account_id' => $volunteer->id]);
        app(FollowPath::class)->set($volunteer, $project, (int) DB::table('follow_steps')->where('name_ar', 'كشف المحامي')->value('id'), 'done');
        $row = app(Agenda::class)->find($volunteer, $second);
        $this->assertSame(['done', true, 'scheduled'], [$row['status'], $row['by_step'], $row['stored_status']]);

        $this->assertSame(['agenda.saved', 'agenda.saved', 'agenda.saved'], DB::table('account_audit_events')->where('event_type', 'like', 'agenda.%')->orderBy('id')->pluck('event_type')->all());
    }

    public function test_an_activity_set_back_from_done_takes_its_tick_back(): void
    {
        // The lawyer check has no record of its own: "done" ticks the step by hand, and going back takes the tick away.
        $volunteer = $this->account('role.administrator');
        [$project] = $this->project();
        $this->state($project, 'Accepted');
        $this->actingAs($volunteer);
        $id = app(Agenda::class)->save($volunteer, ['kind_id' => $this->kind('كشف محامي'), 'on_date' => now()->toDateString(), 'project_id' => $project, 'team' => [$volunteer->id]])['id'];
        $page = Livewire::test(AgendaPage::class)->call('markDone', $id)->assertHasNoErrors();
        $this->assertSame('done', $this->stepStatus($project, 'كشف المحامي'));

        $page->call('edit', $id)->set('form.status', 'scheduled')->call('save')->assertHasNoErrors()
            ->assertSeeHtml('data-activity="'.$id.'" data-status="scheduled"');
        $this->assertSame('open', $this->stepStatus($project, 'كشف المحامي'));
    }

    public function test_done_needs_its_record_and_records_make_activities_done(): void
    {
        $volunteer = $this->account('role.data-entry');
        [$project, $number] = $this->project();
        $city = (int) DB::table('projects')->where('id', $project)->value('city_id');
        $person = (int) DB::table('project_applicants')->where('project_id', $project)->value('person_id');
        $this->actingAs($volunteer);
        $agenda = app(Agenda::class);

        // Saved as done without its record: refused, with the record named.
        try {
            $agenda->save($volunteer, ['kind_id' => $this->kind('زيارة منزل'), 'on_date' => now()->toDateString(), 'project_id' => $project, 'status' => 'done', 'team' => [$volunteer->id]]);
            $this->fail('done without the home visit was saved');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(__('agenda.proof.labels.checklist_home_visit'), $e->errors()['form.status'][0]);
        }
        // A kind without a record (a meeting) is saved done as before.
        $agenda->save($volunteer, ['kind_id' => $this->kind('اجتماع'), 'on_date' => now()->toDateString(), 'city_id' => $city, 'status' => 'done', 'team' => [$volunteer->id]]);

        // A1: an open activity becomes done when its record is saved elsewhere, and the page says so.
        $home = $agenda->save($volunteer, ['kind_id' => $this->kind('زيارة منزل'), 'on_date' => now()->toDateString(), 'project_id' => $project, 'team' => [$volunteer->id]])['id'];
        // The edit form says why, under the status.
        Livewire::test(AgendaPage::class)->call('edit', $home)->set('form.status', 'done')->call('save')->assertHasErrors('form.status')
            ->assertSee(__('agenda.proof.required', ['record' => __('agenda.proof.labels.checklist_home_visit')]));
        $checklist = DB::table('checklists')->insertGetId(['city_id' => $city, 'project_id' => $project, 'person_id' => $person, 'home_visit_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        // Without its visitor the record is not complete: the activity stays open, and the window says what is missing.
        Livewire::test(AgendaPage::class)->assertDontSeeHtml('data-auto-notice')->call('markDone', $home)->assertSeeHtml('data-proof-missing')->assertSee(__('follow.missing.visitor'));
        $this->assertSame('scheduled', DB::table('activities')->where('id', $home)->value('status'));
        DB::table('checklists')->where('id', $checklist)->update(['home_visitor_1_id' => $this->teamMember()]);
        // A2: a church opinion saved today with no planned activity creates a done one, marked automatic.
        DB::table('checklist_member_opinions')->insert(['city_id' => $city, 'person_id' => $person, 'checklist_member_id' => $this->church($city), 'location' => 'k', 'notes' => 'موافقة',
            'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $page = Livewire::test(AgendaPage::class)->assertSeeHtml('data-auto-notice')->assertSeeHtml('data-auto="done"')->assertSeeHtml('data-auto="created"')
            ->assertSee(__('agenda.proof.auto.title'))->assertSee($number);
        $this->assertSame('done', DB::table('activities')->where('id', $home)->value('status'));
        $this->assertStringContainsString('تلقائي', (string) DB::table('activities')->where('id', $home)->value('result'));
        $created = DB::table('activities')->where('project_id', $project)->where('activity_kind_id', $this->kind('رأي الطائفة'))->first();
        $this->assertSame(['done', null], [$created->status, $created->created_by_account_id]);
        // Neither answers "is the step done?": the steps wait for a person.
        $this->assertSame(['open', 'open'], [$this->stepStatus($project, 'زيارة المنزل'), $this->stepStatus($project, 'رأي الطائفة')]);
        $page->set('tab', 'team')->assertSeeHtml('data-auto-badge');
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'agenda.synced')->count());

        // Once said, nothing more to say; a deleted automatic activity is not created again.
        Livewire::test(AgendaPage::class)->assertDontSeeHtml('data-auto-notice');
        $agenda->delete($this->account('role.administrator'), (int) $created->id); // an automatic activity has no creator: the city's manager deletes it
        Livewire::test(AgendaPage::class)->assertDontSeeHtml('data-auto-notice');
        $this->assertSame(1, DB::table('activities')->where('project_id', $project)->where('activity_kind_id', $this->kind('رأي الطائفة'))->count());
    }

    public function test_the_done_window_records_the_church_opinion_or_sends_to_the_page(): void
    {
        $volunteer = $this->account('role.data-entry');
        [$project] = $this->project();
        $city = (int) DB::table('projects')->where('id', $project)->value('city_id');
        DB::table('checklist_member_opinions')->whereIn('person_id', DB::table('project_applicants')->where('project_id', $project)->pluck('person_id'))->update(['deleted_at' => now()]);
        $this->actingAs($volunteer);
        $agenda = app(Agenda::class);
        $this->church($city);
        $church = $agenda->save($volunteer, ['kind_id' => $this->kind('رأي الطائفة'), 'on_date' => now()->toDateString(), 'project_id' => $project, 'team' => [$volunteer->id]])['id'];

        $page = Livewire::test(AgendaPage::class)->call('markDone', $church)->assertSeeHtml('data-proof="church_opinion"')
            ->call('saveProof')->assertHasErrors('proof.text');
        $page->set('proofWin.data.text', 'الطائفة موافقة')->call('saveProof')->assertHasNoErrors()->assertSeeHtml('data-activity="'.$church.'" data-status="done"');
        $this->assertSame('الطائفة موافقة', DB::table('checklist_member_opinions')->where('checklist_member_id', $this->church($city))->whereNull('deleted_at')->orderByDesc('id')->value('notes'));
        $this->assertSame('done', $this->stepStatus($project, 'رأي الطائفة'));
        $this->assertSame('auto', DB::table('project_follow_steps')->where('project_id', $project)->whereNull('deleted_at')->value('source'));
        // Set back, the activity takes its answer back; saved again as done, it gives it again. A later change of the done activity gives none.
        $page->call('edit', $church)->set('form.status', 'scheduled')->call('save')->assertHasNoErrors();
        $this->assertSame('open', $this->stepStatus($project, 'رأي الطائفة'));
        $page->call('edit', $church)->set('form.status', 'done')->call('save')->assertHasNoErrors();
        $this->assertSame('done', $this->stepStatus($project, 'رأي الطائفة'));
        app(FollowPath::class)->set($this->account('role.administrator'), $project, (int) DB::table('follow_steps')->where('name_ar', 'رأي الطائفة')->value('id'), 'open');
        $page->call('edit', $church)->set('form.note', 'ملاحظة')->call('save')->assertHasNoErrors();
        $this->assertSame('open', $this->stepStatus($project, 'رأي الطائفة'));

        // A price quote is recorded on its own page: the window sends there and does not mark the activity.
        $this->state($project, 'Accepted');
        $quote = $agenda->save($volunteer, ['kind_id' => $this->kind('عرض سعر'), 'on_date' => now()->toDateString(), 'project_id' => $project, 'team' => [$volunteer->id]])['id'];
        $page->call('markDone', $quote)->assertSeeHtml('data-proof="price_quote"')->assertSeeHtml('data-proof-link')->assertDontSeeHtml('data-proof-save');
        $this->assertSame('scheduled', DB::table('activities')->where('id', $quote)->value('status'));
        // The delete warning names the activity.
        $page->assertSee(__('agenda.confirm_delete_named', ['kind' => 'عرض سعر', 'date' => now()->toDateString()]));
    }

    public function test_the_project_comes_first_and_the_project_page_lists_its_activities(): void
    {
        $volunteer = $this->account('role.data-entry');
        [$project] = $this->project();
        // With no responsible volunteer yet (a step without an activity), the guess is the first open step that has one.
        $this->assertSame($this->kind('رأي الطائفة'), app(Agenda::class)->projectFacts($volunteer, $project)['next_kind_id']);
        DB::table('projects')->where('id', $project)->update(['responsible_account_id' => $volunteer->id]);
        $this->actingAs($volunteer);

        // From the project page: the form opens with the project and its next activity guessed, said under the activity.
        $next = app(Agenda::class)->projectFacts($volunteer, $project)['next_kind_id'];
        $this->assertNotNull($next);
        $html = $this->get('/ar/agenda?project='.$project)->assertOk()->getContent();
        $this->assertStringContainsString('data-picked="'.$project.'"', $html);
        $this->assertStringContainsString('data-kind-guessed', $html);
        $this->assertStringContainsString('data-picked="'.$project.'"', $html);
        $this->assertLessThan(strpos($html, 'id="ag-kind"'), strpos($html, 'data-project-picker'), 'the project comes before the activity');
        Livewire::withQueryParams(['project' => $project])->test(AgendaPage::class)->assertSet('form.on_date', now()->toDateString())->assertSet('form.kind_id', (string) $next)->assertSet('form.project_id', (string) $project);

        // Planned, it shows on the project page with its status; the page offers to add another.
        $id = app(Agenda::class)->save($volunteer, ['kind_id' => $next, 'on_date' => now()->toDateString(), 'project_id' => $project, 'team' => [$volunteer->id]])['id'];
        Livewire::test(ProjectFollowPath::class, ['projectId' => $project])->assertSeeHtml('data-project-activity="'.$id.'" data-status="scheduled"')
            ->assertSeeHtml('data-add-activity');
    }

    public function test_registrations_count_as_activities(): void
    {
        $volunteer = $this->account('role.data-entry');
        [$project] = $this->project();
        $city = (int) DB::table('projects')->where('id', $project)->value('city_id');
        $this->actingAs($volunteer);
        // A preliminary form entered on the web today, then completed: one zero and one full registration, for the one who registered.
        DB::table('projects')->where('id', $project)->update(['application_stage' => 'preliminary', 'legacy_id' => null, 'created_at' => now(), 'request_date' => now()->toDateString(),
            'program_registrar_account_id' => $volunteer->id]);
        Livewire::test(AgendaPage::class);
        $zero = DB::table('activities')->where('project_id', $project)->where('activity_kind_id', $this->kind('تسجيل استمارة زيرو'))->first();
        $this->assertSame('done', $zero->status);
        $this->assertSame($volunteer->id, (int) DB::table('activity_assignees')->where('activity_id', $zero->id)->value('account_id'));
        $this->assertFalse(DB::table('activities')->where('project_id', $project)->where('activity_kind_id', $this->kind('تسجيل استمارة كاملة'))->exists());

        DB::table('projects')->where('id', $project)->update(['application_stage' => 'full']);
        DB::table('project_state_history')->insert(['city_id' => $city, 'project_id' => $project, 'project_state_id' => DB::table('project_states')->where('name_en', 'Waiting')->value('id'),
            'changed_on' => now()->toDateString(), 'is_current' => false, 'created_at' => now(), 'updated_at' => now()]);
        Livewire::test(AgendaPage::class)->assertSeeHtml('data-auto="created"');
        $this->assertSame('done', DB::table('activities')->where('project_id', $project)->where('activity_kind_id', $this->kind('تسجيل استمارة كاملة'))->value('status'));
        // Only this project: the invented projects of the seed (no desktop id but made long ago) create nothing.
        $this->assertSame(2, DB::table('activities')->count());
    }

    private function teamMember(): int
    {
        $id = (int) DB::table('checklist_members as m')->join('checklist_positions as p', 'p.id', '=', 'm.checklist_position_id')
            ->where('m.city_id', DB::table('cities')->where('code', 'ALP')->value('id'))->where('p.type', 't')->where('m.is_active', true)->value('m.id');
        DB::table('checklist_members')->where('id', $id)->update(['account_id' => DB::table('web_accounts')->where('username', 'role.monitoring')->value('id')]);

        return $id;
    }

    private function church(int $city): int
    {
        // The real lists have «الطائفة» as a key person in every city; the invented data may not.
        $id = DB::table('checklist_members as m')->join('checklist_positions as p', 'p.id', '=', 'm.checklist_position_id')->where('m.city_id', $city)->where('p.type', 'k')->where('m.name_ar', 'الطائفة')->value('m.id');

        return (int) ($id ?? DB::table('checklist_members')->insertGetId(['city_id' => $city, 'name_ar' => 'الطائفة', 'is_active' => true,
            'checklist_position_id' => DB::table('checklist_positions')->where('type', 'k')->value('id'), 'created_at' => now(), 'updated_at' => now()]));
    }

    private function state(int $project, string $state): void
    {
        $city = DB::table('projects')->where('id', $project)->value('city_id');
        DB::table('project_state_history')->where('project_id', $project)->update(['is_current' => false]);
        DB::table('project_state_history')->insert(['city_id' => $city, 'project_id' => $project, 'project_state_id' => DB::table('project_states')->where('name_en', $state)->value('id'),
            'changed_on' => now()->toDateString(), 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_form_checks_what_it_needs(): void
    {
        $volunteer = $this->account('role.data-entry');
        $this->actingAs($volunteer);
        // A shop visit needs its project; the time must be in order; somebody must be on it.
        Livewire::test(AgendaPage::class)->call('add')->set('form.kind_id', (string) $this->kind('زيارة محل'))->set('form.starts_at', '11:00')->set('form.ends_at', '10:00')->set('form.team', [])
            ->call('save')->assertHasErrors(['form.project', 'form.ends_at', 'form.team']);
        $this->assertSame(0, DB::table('activities')->count());

        // A meeting needs no project: the city is enough.
        $city = (int) DB::table('cities')->where('code', 'ALP')->value('id');
        Livewire::test(AgendaPage::class)->call('add')->set('form.kind_id', (string) $this->kind('اجتماع'))->set('form.city_id', (string) $city)->set('form.place', 'المركز')
            ->set('form.team', [(string) $volunteer->id])->call('save')->assertHasNoErrors();
        $this->assertSame([null, $city], [DB::table('activities')->value('project_id'), (int) DB::table('activities')->value('city_id')]);
    }

    public function test_who_may_see_and_change_an_activity(): void
    {
        $volunteer = $this->account('role.data-entry');
        $other = $this->account('role.financial');
        $city = (int) DB::table('cities')->where('code', 'ALP')->value('id');
        $this->actingAs($volunteer);
        $id = app(Agenda::class)->save($volunteer, ['kind_id' => $this->kind('اجتماع'), 'on_date' => now()->toDateString(), 'city_id' => $city, 'team' => [$volunteer->id]])['id'];

        // Another team member sees it but may not change it; the manager may.
        $this->actingAs($other);
        $this->assertFalse(app(Agenda::class)->find($other, $id)['can_edit']);
        Livewire::test(AgendaPage::class)->set('tab', 'team')->assertSeeHtml('data-activity="'.$id.'"')->assertDontSeeHtml('data-edit="'.$id.'"')
            ->call('delete', $id)->assertForbidden();
        $this->actingAs($this->account('role.administrator'));
        Livewire::test(AgendaPage::class)->set('tab', 'team')->call('delete', $id)->assertSee(__('agenda.deleted'));
        $this->assertNotNull(DB::table('activities')->where('id', $id)->value('deleted_at'));

        // A guest has no agenda.
        $this->actingAs($this->account('role.guest'));
        $this->get('/ar/agenda')->assertForbidden();
    }

    /** The window of a new activity suggests files before anything is chosen; with two files or more it answered 500 (30 Dec 2026). */
    public function test_a_new_activity_opens_with_several_files_and_the_own_ones_come_first(): void
    {
        $manager = $this->account('role.administrator');
        $other = $this->account('role.data-entry');
        $open = DB::table('project_states')->where('name_en', 'Under Review')->value('id');
        $ids = DB::table('project_state_history')->where('is_current', true)->whereNull('deleted_at')->where('project_state_id', $open)->orderBy('project_id')->limit(4)->pluck('project_id')->all();
        $this->assertCount(4, $ids);
        DB::table('projects')->whereIn('id', $ids)->update(['responsible_account_id' => $other->id]);
        DB::table('projects')->where('id', $ids[3])->update(['responsible_account_id' => $manager->id]);
        $this->actingAs($manager);

        Livewire::test(AgendaPage::class)->call('add')->assertOk()->assertHasNoErrors();
        $kind = DB::table('activity_kinds')->whereNotNull('follow_step_id')->value('id');
        Livewire::test(AgendaPage::class)->call('add')->set('form.kind_id', (string) $kind)->assertOk();

        $rows = app(FollowPath::class)->files($manager, true, 500)['rows'];
        $this->assertGreaterThan(1, count($rows));
        $this->assertSame([$ids[3]], array_column(array_filter($rows, fn ($r) => $r['mine']), 'id'));
        $this->assertContains((int) $ids[3], array_column(app(Agenda::class)->suggestions($manager, null), 'id'));
    }

    public function test_the_form_finds_the_project_and_fills_in_the_rest(): void
    {
        $volunteer = $this->account('role.data-entry');
        [$project, $number] = $this->project();
        $p = DB::table('projects')->where('id', $project)->first();
        DB::table('projects')->where('id', $project)->update(['responsible_account_id' => $volunteer->id, 'place_address' => 'سوق التلل']);
        $name = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->where('a.project_id', $project)->whereNull('a.deleted_at')->orderBy('a.id')->value('pe.first_name');
        $this->actingAs($volunteer);
        $agenda = app(Agenda::class);

        // The bare number is enough, and so is the beneficiary name.
        $this->assertContains($project, array_column($agenda->searchProjects($volunteer, (string) $p->project_number), 'id'));
        $this->assertContains($project, array_column($agenda->searchProjects($volunteer, $number), 'id'));
        $name !== null && $this->assertContains($project, array_column($agenda->searchProjects($volunteer, $name, 50), 'id'));

        // The file waits for its church opinion: the suggestions for that kind show it.
        $this->assertContains($project, array_column($agenda->suggestions($volunteer, $this->kind('رأي الطائفة')), 'id'));

        // Picking it fills the city, the responsible volunteer, the kind of the next step; a shop visit takes the shop address;
        // the end time follows the start.
        $page = Livewire::test(AgendaPage::class)->call('add')->set('form.team', [])->set('projectQ', (string) $p->project_number)
            ->assertSeeHtml('data-pick="'.$project.'"')->call('pickProject', $project)
            ->assertSet('form.city_id', (string) $p->city_id)->assertSet('form.team', [(string) $volunteer->id])
            ->assertSet('form.kind_id', (string) $this->kind('رأي الطائفة'))->assertSeeHtml('data-picked="'.$project.'"')
            ->set('form.kind_id', (string) $this->kind('زيارة محل'))->assertSet('form.place', 'سوق التلل')
            ->set('form.starts_at', '09:30')->assertSet('form.ends_at', '10:30')
            ->call('save')->assertHasNoErrors();
        $this->assertSame([$project, 'سوق التلل'], [(int) DB::table('activities')->value('project_id'), DB::table('activities')->value('place')]);
    }

    public function test_the_committee_window_records_the_decision(): void
    {
        $manager = $this->account('role.administrator');
        [$project] = $this->project();
        $this->actingAs($manager);
        $agenda = app(Agenda::class);
        $first = $agenda->save($manager, ['kind_id' => $this->kind('اللجنة الأولى'), 'on_date' => now()->toDateString(), 'project_id' => $project, 'team' => [$manager->id]])['id'];

        // A first committee: "done" opens the window; "on to the second" ticks the step and leaves the state.
        $page = Livewire::test(AgendaPage::class)->call('markDone', $first)->assertSeeHtml('data-committee="'.$first.'"')
            ->assertSeeHtml('data-result="next"')->assertSeeHtml('data-result="rejected"')->assertDontSeeHtml('data-result="accepted"')
            ->call('saveDecision')->assertHasNoErrors()->assertSet('decision', null);
        $this->assertSame('done', $this->stepStatus($project, 'اللجنة الأولى'));
        $this->assertSame('Under Review', app(LifecycleService::class)->currentState($project)->state_en);

        // A second committee rejects: the state changes with its reason, the activity carries the result.
        $second = $agenda->save($manager, ['kind_id' => $this->kind('اللجنة الثانية'), 'on_date' => now()->toDateString(), 'project_id' => $project, 'team' => [$manager->id]])['id'];
        $reason = (int) DB::table('state_reasons')->where('is_active', true)->value('id');
        $page->call('markDone', $second)->set('decision.result', 'rejected')->set('decision.reason_id', (string) $reason)->set('decision.note', 'لا خبرة كافية')
            ->call('saveDecision')->assertHasNoErrors()->assertSee(__('agenda.committee.saved', ['state' => 'مرفوض']));
        $this->assertSame('Rejected', app(LifecycleService::class)->currentState($project)->state_en);
        $this->assertSame('done', DB::table('activities')->where('id', $second)->value('status'));
        $this->assertStringContainsString('مرفوض', (string) DB::table('activities')->where('id', $second)->value('result'));

        // A volunteer without the state right may only record that it was held.
        $volunteer = $this->account('role.data-entry');
        $third = $agenda->save($manager, ['kind_id' => $this->kind('اللجنة الثانية'), 'on_date' => now()->toDateString(), 'project_id' => $this->project(1)[0], 'team' => [$volunteer->id]])['id'];
        $this->actingAs($volunteer);
        Livewire::test(AgendaPage::class)->call('markDone', $third)->assertSeeHtml('data-result="none"')->assertDontSeeHtml('data-result="rejected"')
            ->call('saveDecision')->assertHasNoErrors();
        $this->assertSame('done', DB::table('activities')->where('id', $third)->value('status'));
    }

    public function test_the_month_moves_and_exports(): void
    {
        $volunteer = $this->account('role.data-entry');
        $this->actingAs($volunteer);
        $city = (int) DB::table('cities')->where('code', 'ALP')->value('id');
        $next = now()->addMonthNoOverflow()->startOfMonth();
        app(Agenda::class)->save($volunteer, ['kind_id' => $this->kind('اجتماع'), 'on_date' => $next->toDateString(), 'city_id' => $city, 'team' => [$volunteer->id], 'place' => 'قاعة']);

        $page = Livewire::test(AgendaPage::class)->call('shiftMonth', 1)->assertSet('month', $next->format('Y-m'))->assertSee('قاعة');
        $page->call('exportTable', 'xlsx');
        $this->get($page->effects['redirect'])->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->get('/en/agenda')->assertOk()->assertSee('Team agenda');
    }

    public function test_the_page_is_a_list_with_a_sentence_and_the_month_as_calendar_or_list(): void
    {
        $manager = $this->account('role.administrator');
        $volunteer = $this->account('role.data-entry');
        $this->actingAs($volunteer);
        $city = (int) DB::table('cities')->where('code', 'ALP')->value('id');
        $agenda = app(Agenda::class);
        $month = now()->startOfMonth();
        $save = fn (string $kind, int $day, string $place, string $status) => $agenda->save($volunteer, ['kind_id' => $this->kind($kind), 'on_date' => $month->copy()->addDays($day)->toDateString(),
            'starts_at' => '09:00', 'ends_at' => '10:00', 'city_id' => $city, 'team' => [$volunteer->id], 'place' => $place, 'status' => $status]);
        $save('اجتماع', 3, 'قاعة أولى', 'scheduled');
        $save('اجتماع', 9, 'قاعة ثانية', 'canceled');
        $id = (int) DB::table('activities')->where('place', 'قاعة أولى')->value('id');
        $name = $month->copy()->locale('ar_SY')->translatedFormat('F Y');

        // The title is a sentence with the number of activities; the old heading is gone.
        $html = $this->get('/ar/agenda')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $page = Livewire::test(AgendaPage::class)->assertSee(__('agenda.heading.mine', ['month' => $name]))->assertSee(trans_choice('agenda.count_words', 2, ['count' => 2]));

        // A condition is a chip and joins the sentence; taking the chip off brings the rows back.
        $page->call('togglePick', 'status', 'canceled')->assertSee(__('agenda.status_label').': '.__('agenda.status.canceled'))->assertSee(trans_choice('agenda.count_words', 1, ['count' => 1]))
            ->assertSee('removeFilter(&#039;status&#039;)', false)->call('removeFilter', 'status')->assertSee(trans_choice('agenda.count_words', 2, ['count' => 2]));

        // The month as a list, ordered from the column names; an unknown order is ignored.
        $places = fn () => array_column($page->viewData('dayRows')->items(), 'place');
        $page->call('show', 'list');
        $this->assertSame(['قاعة أولى', 'قاعة ثانية'], $places());
        $page->call('sortTo', '-when');
        $this->assertSame(['قاعة ثانية', 'قاعة أولى'], $places());
        $page->call('sortTo', 'nonsense')->assertSet('sort', 'when')->call('setColumnFilter', 'kind', '');

        // The one button of a row is for those who may change it, and only while it is open.
        $page->assertSee('data-done="'.$id.'"', false);
        $this->assertSame(1, substr_count($page->html(), 'data-done="'));
        $this->actingAs($this->account('role.national_viewer'));
        Livewire::test(AgendaPage::class)->call('selectTab', 'team')->call('show', 'list')->assertSee('قاعة أولى')
            ->assertDontSee('data-done=', false)->assertDontSee('data-edit=', false)->assertDontSee('data-agenda-add', false);
    }
}
