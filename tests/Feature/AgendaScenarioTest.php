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
