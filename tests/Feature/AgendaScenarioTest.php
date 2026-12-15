<?php

namespace Tests\Feature;

use App\Livewire\AgendaPage;
use App\Livewire\MyDesk;
use App\Models\WebAccount;
use App\Services\Agenda\Agenda;
use App\Services\FollowUp\FollowPath;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

        // It shows on the desk, then "done" ticks the step of the path.
        Livewire::test(MyDesk::class)->assertSeeHtml('data-desk-activity="'.$activity.'"');
        $page->call('markDone', $activity)->assertSee(__('agenda.saved_step', ['step' => 'زيارة المحل']));
        $this->assertSame('done', DB::table('activities')->value('status'));
        $this->assertSame('done', $this->stepStatus($project, 'زيارة المحل'));

        // The other way: a step ticked on the path shows its scheduled activity done.
        $page->call('add')->set('form.kind_id', (string) $this->kind('رأي الطائفة'))->set('form.project', $number)->set('form.team', [(string) $volunteer->id])->call('save')->assertHasNoErrors();
        $second = (int) DB::table('activities')->max('id');
        DB::table('projects')->where('id', $project)->update(['responsible_account_id' => $volunteer->id]);
        app(FollowPath::class)->set($volunteer, $project, (int) DB::table('follow_steps')->where('name_ar', 'رأي الطائفة')->value('id'), 'done');
        $row = app(Agenda::class)->find($volunteer, $second);
        $this->assertSame(['done', true, 'scheduled'], [$row['status'], $row['by_step'], $row['stored_status']]);

        $this->assertSame(['agenda.saved', 'agenda.saved', 'agenda.saved'], DB::table('account_audit_events')->where('event_type', 'like', 'agenda.%')->orderBy('id')->pluck('event_type')->all());
    }

    public function test_an_activity_set_back_from_done_takes_its_tick_back(): void
    {
        $volunteer = $this->account("role.data-entry");
        [$project] = $this->project();
        $this->actingAs($volunteer);
        $id = app(Agenda::class)->save($volunteer, ["kind_id" => $this->kind("زيارة محل"), "on_date" => now()->toDateString(), "project_id" => $project, "team" => [$volunteer->id]])["id"];
        $page = Livewire::test(AgendaPage::class)->call("markDone", $id);
        $this->assertSame("done", $this->stepStatus($project, "زيارة المحل"));

        // Back to scheduled: the activity shows scheduled and the step is open again.
        $page->call("edit", $id)->set("form.status", "scheduled")->call("save")->assertHasNoErrors()
            ->assertSeeHtml("data-activity=\"".$id."\" data-status=\"scheduled\"");
        $this->assertSame("open", $this->stepStatus($project, "زيارة المحل"));

        // A step proved by a record stays done: then the activity shows done because of it.
        $page->call("markDone", $id);
        DB::table("checklists")->insert(["city_id" => DB::table("projects")->where("id", $project)->value("city_id"), "project_id" => $project,
            "person_id" => DB::table("project_applicants")->where("project_id", $project)->value("person_id"), "project_visit_date" => now()->toDateString(), "created_at" => now(), "updated_at" => now()]);
        $page->call("edit", $id)->set("form.status", "scheduled")->call("save");
        $this->assertSame("done", $this->stepStatus($project, "زيارة المحل"));
        $this->assertTrue(app(Agenda::class)->find($volunteer, $id)["by_step"]);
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

    public function test_the_form_finds_the_project_and_fills_in_the_rest(): void
    {
        $volunteer = $this->account("role.data-entry");
        [$project, $number] = $this->project();
        $p = DB::table("projects")->where("id", $project)->first();
        DB::table("projects")->where("id", $project)->update(["responsible_account_id" => $volunteer->id, "place_address" => "سوق التلل"]);
        $name = DB::table("project_applicants as a")->join("people as pe", "pe.id", "=", "a.person_id")->where("a.project_id", $project)->whereNull("a.deleted_at")->orderBy("a.id")->value("pe.first_name");
        $this->actingAs($volunteer);
        $agenda = app(Agenda::class);

        // The bare number is enough, and so is the beneficiary name.
        $this->assertContains($project, array_column($agenda->searchProjects($volunteer, (string) $p->project_number), "id"));
        $this->assertContains($project, array_column($agenda->searchProjects($volunteer, $number), "id"));
        $name !== null && $this->assertContains($project, array_column($agenda->searchProjects($volunteer, $name, 50), "id"));

        // The file waits for its church opinion: the suggestions for that kind show it.
        $this->assertContains($project, array_column($agenda->suggestions($volunteer, $this->kind("رأي الطائفة")), "id"));

        // Picking it fills the city, the responsible volunteer, the kind of the next step; a shop visit takes the shop address;
        // the end time follows the start.
        $page = Livewire::test(AgendaPage::class)->call("add")->set("form.team", [])->set("projectQ", (string) $p->project_number)
            ->assertSeeHtml("data-pick=\"".$project."\"")->call("pickProject", $project)
            ->assertSet("form.city_id", (string) $p->city_id)->assertSet("form.team", [(string) $volunteer->id])
            ->assertSet("form.kind_id", (string) $this->kind("رأي الطائفة"))->assertSeeHtml("data-picked=\"".$project."\"")
            ->set("form.kind_id", (string) $this->kind("زيارة محل"))->assertSet("form.place", "سوق التلل")
            ->set("form.starts_at", "09:30")->assertSet("form.ends_at", "10:30")
            ->call("save")->assertHasNoErrors();
        $this->assertSame([$project, "سوق التلل"], [(int) DB::table("activities")->value("project_id"), DB::table("activities")->value("place")]);
    }

    public function test_the_committee_window_records_the_decision(): void
    {
        $manager = $this->account("role.administrator");
        [$project] = $this->project();
        $this->actingAs($manager);
        $agenda = app(Agenda::class);
        $first = $agenda->save($manager, ["kind_id" => $this->kind("اللجنة الأولى"), "on_date" => now()->toDateString(), "project_id" => $project, "team" => [$manager->id]])["id"];

        // A first committee: "done" opens the window; "on to the second" ticks the step and leaves the state.
        $page = Livewire::test(AgendaPage::class)->call("markDone", $first)->assertSeeHtml("data-committee=\"".$first."\"")
            ->assertSeeHtml("data-result=\"next\"")->assertSeeHtml("data-result=\"rejected\"")->assertDontSeeHtml("data-result=\"accepted\"")
            ->call("saveDecision")->assertHasNoErrors()->assertSet("decision", null);
        $this->assertSame("done", $this->stepStatus($project, "اللجنة الأولى"));
        $this->assertSame("Under Review", app(\App\Services\Lifecycle\LifecycleService::class)->currentState($project)->state_en);

        // A second committee rejects: the state changes with its reason, the activity carries the result.
        $second = $agenda->save($manager, ["kind_id" => $this->kind("اللجنة الثانية"), "on_date" => now()->toDateString(), "project_id" => $project, "team" => [$manager->id]])["id"];
        $reason = (int) DB::table("state_reasons")->where("is_active", true)->value("id");
        $page->call("markDone", $second)->set("decision.result", "rejected")->set("decision.reason_id", (string) $reason)->set("decision.note", "لا خبرة كافية")
            ->call("saveDecision")->assertHasNoErrors()->assertSee(__("agenda.committee.saved", ["state" => "مرفوض"]));
        $this->assertSame("Rejected", app(\App\Services\Lifecycle\LifecycleService::class)->currentState($project)->state_en);
        $this->assertSame("done", DB::table("activities")->where("id", $second)->value("status"));
        $this->assertStringContainsString("مرفوض", (string) DB::table("activities")->where("id", $second)->value("result"));

        // A volunteer without the state right may only record that it was held.
        $volunteer = $this->account("role.data-entry");
        $third = $agenda->save($manager, ["kind_id" => $this->kind("اللجنة الثانية"), "on_date" => now()->toDateString(), "project_id" => $this->project(1)[0], "team" => [$volunteer->id]])["id"];
        $this->actingAs($volunteer);
        Livewire::test(AgendaPage::class)->call("markDone", $third)->assertSeeHtml("data-result=\"none\"")->assertDontSeeHtml("data-result=\"rejected\"")
            ->call("saveDecision")->assertHasNoErrors();
        $this->assertSame("done", DB::table("activities")->where("id", $third)->value("status"));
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
}
