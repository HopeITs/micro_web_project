<?php

namespace Tests\Feature;

use App\Livewire\ProjectNeeds;
use App\Livewire\ProjectTasks;
use App\Models\WebAccount;
use App\Services\Lifecycle\LifecycleService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** X7: drawer. A stage task, the clearance paper and the donor completed from "what this stage needs" without leaving the project page. */
class NeedsDrawerScenarioTest extends TestCase
{
    use RefreshDatabase;

    private int $city;

    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        $this->city = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $this->project = (int) DB::table('projects')->where('city_id', $this->city)->where('application_stage', 'full')->whereNull('deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))->orderByDesc('id')->value('id');
        DB::table('project_tasks')->where('project_id', $this->project)->delete();
        DB::table('attachments')->where('project_id', $this->project)->delete();
        DB::table('loans')->where('project_id', $this->project)->update(['deleted_at' => now()]);
    }

    private function signIn(string $name): WebAccount
    {
        Auth::guard()->logout();
        $account = WebAccount::where('username', $name)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function state(string $en): void
    {
        DB::table('project_state_history')->where('project_id', $this->project)->delete();
        DB::table('project_state_history')->insert(['city_id' => $this->city, 'project_id' => $this->project, 'project_state_id' => (int) DB::table('project_states')->where('name_en', $en)->value('id'),
            'changed_on' => now()->subDays(3), 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function task(string $type): int
    {
        $definition = DB::table('task_definitions')->where('type', $type)->orderBy('sort_order')->first();

        return (int) DB::table('project_tasks')->insertGetId(['city_id' => $this->city, 'project_id' => $this->project, 'task_definition_id' => $definition->id, 'state' => 0,
            'task_date' => null, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<string> "key=done" in page order */
    private function needs(string $html): array
    {
        preg_match_all('#data-need="([a-z]+)" data-done="([01])"#', $html, $m);

        return array_map(fn ($k, $d) => $k.'='.$d, $m[1], $m[2]);
    }

    private function needsBox()
    {
        return Livewire::test(ProjectNeeds::class, ['projectId' => $this->project]);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('clearance.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    public function test_a_stage_task_is_ticked_from_the_drawer_and_the_list_and_tasks_card_show_it(): void
    {
        $account = $this->signIn('super.admin');
        $this->state('Under Review');
        $task = $this->task('a');
        $page = $this->get('/ar/projects/'.$this->project)->assertOk()->assertSeeLivewire(ProjectNeeds::class)->getContent();
        $this->assertStringContainsString('data-drawer="task:'.$task.'"', $page);

        $drawer = $this->needsBox()->call('open', 'task:'.$task)->assertSet('drawer', 'task:'.$task)
            ->assertSee('role="dialog"', false)->assertSee('aria-modal="true"', false);
        $drawer->set('taskDone', true)->call('saveTask')->assertHasNoErrors()->assertSet('drawer', null)
            ->assertDispatched('project-progress')->assertSee(__('project_page.needs.drawer.task_saved', [], 'ar'))->assertDontSee('role="dialog"', false);
        $this->assertContains('task=1', $this->needs($drawer->html()));

        $row = DB::table('project_tasks')->find($task);
        $this->assertSame(1, (int) $row->state);
        $this->assertSame(now()->toDateString(), substr((string) $row->task_date, 0, 10));
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'tasks.toggled')->where('actor_account_id', $account->id)->exists());
        // The tasks section listens to the same event, and shows the task ticked.
        Livewire::test(ProjectTasks::class, ['projectId' => $this->project])->dispatch('project-progress')->assertSeeHtml('checked');
    }

    public function test_the_task_drawer_refuses_saving_without_the_tick_and_stays_open(): void
    {
        $this->signIn('super.admin');
        $this->state('Under Review');
        $task = $this->task('a');
        $drawer = $this->needsBox()->call('open', 'task:'.$task)->call('saveTask')
            ->assertHasErrors('taskDone')->assertSet('drawer', 'task:'.$task)->assertSee(__('project_page.needs.drawer.task_required', [], 'ar'));
        $this->assertContains('task=0', $this->needs($drawer->html()));
        $this->assertSame(0, (int) DB::table('project_tasks')->where('id', $task)->value('state'));
    }

    public function test_the_clearance_is_uploaded_from_the_drawer(): void
    {
        $this->signIn('super.admin');
        $this->state('Financed');
        $page = $this->get('/en/projects/'.$this->project)->assertOk()->getContent();
        $this->assertContains('clearance=0', $this->needs($page));
        $this->assertStringContainsString('data-drawer="clearance"', $page);

        $this->needsBox()->call('open', 'clearance')->set('clearanceFile', $this->pdf())->call('saveClearance')
            ->assertHasNoErrors()->assertRedirect();
        $this->assertTrue(DB::table('attachments as a')->join('attachment_types as t', 't.id', '=', 'a.attachment_type_id')
            ->where('a.project_id', $this->project)->where('t.name_en', 'Clearance')->whereNull('a.deleted_at')->exists());
        // The same rule as the attachments section: a clearance on a Financed project finishes it, so this stage's list is done with.
        $this->assertSame(LifecycleService::FINISHED, app(LifecycleService::class)->currentState($this->project)?->state_en);
        $this->assertStringNotContainsString('data-need="clearance" data-done="0"', $this->get('/en/projects/'.$this->project)->assertOk()->getContent());
    }

    public function test_a_file_of_the_wrong_kind_keeps_the_clearance_open(): void
    {
        $this->signIn('super.admin');
        $this->state('Financed');
        $drawer = $this->needsBox()->call('open', 'clearance')->set('clearanceFile', UploadedFile::fake()->createWithContent('clearance.exe', 'MZ program'))
            ->call('saveClearance')->assertHasErrors('clearanceFile')->assertSet('drawer', 'clearance')->assertNoRedirect();
        $this->assertContains('clearance=0', $this->needs($drawer->html()));
        $this->assertFalse(DB::table('attachments')->where('project_id', $this->project)->whereNull('deleted_at')->exists());
    }

    public function test_the_donor_is_chosen_from_the_drawer_by_finance(): void
    {
        $account = $this->signIn('role.financial');
        $this->state('Accepted');
        DB::table('projects')->where('id', $this->project)->update(['donor_id' => null, 'donor_group_id' => null]);
        $donor = (int) DB::table('donors')->insertGetId(['name_ar' => 'مانح التجربة', 'name_en' => 'Trial donor', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('data-drawer="donor"', $this->get('/ar/projects/'.$this->project)->assertOk()->getContent());

        $drawer = $this->needsBox()->call('open', 'donor')->assertSee('مانح التجربة');
        $drawer->call('saveDonor')->assertHasErrors('donorId')->assertSet('drawer', 'donor');
        $drawer->set('donorId', (string) $donor)->call('saveDonor')->assertHasNoErrors()->assertRedirect();
        $this->assertSame($donor, (int) DB::table('projects')->where('id', $this->project)->value('donor_id'));
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'finance.donor_assigned')->where('actor_account_id', $account->id)->exists());
        $this->assertContains('donor=1', $this->needs($this->get('/ar/projects/'.$this->project)->assertOk()->getContent()));
    }

    public function test_an_account_without_the_capabilities_gets_no_drawer_and_a_direct_call_is_refused(): void
    {
        $task = $this->task('f');
        $this->state('Accepted');
        DB::table('projects')->where('id', $this->project)->update(['donor_id' => null, 'donor_group_id' => null]);
        $donor = (int) DB::table('donors')->where('is_active', true)->value('id');
        $this->signIn('role.guest');
        $page = $this->get('/ar/projects/'.$this->project)->assertOk()->getContent();
        $this->assertContains('donor=0', $this->needs($page));
        $this->assertStringNotContainsString('data-drawer=', $page);

        $this->needsBox()->call('open', 'donor')->assertForbidden();
        $this->needsBox()->call('open', 'task:'.$task)->assertForbidden();
        $this->needsBox()->set('drawer', 'donor')->set('donorId', (string) $donor)->call('saveDonor')->assertForbidden();
        $this->needsBox()->set('drawer', 'task:'.$task)->set('taskDone', true)->call('saveTask')->assertForbidden();
        $this->assertNull(DB::table('projects')->where('id', $this->project)->value('donor_id'));
        $this->assertSame(0, (int) DB::table('project_tasks')->where('id', $task)->value('state'));

        $this->state('Financed');
        $this->needsBox()->set('drawer', 'clearance')->set('clearanceFile', $this->pdf())->call('saveClearance')->assertForbidden();
        $this->assertFalse(DB::table('attachments')->where('project_id', $this->project)->exists());
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'access.denied')->exists());
    }
}
