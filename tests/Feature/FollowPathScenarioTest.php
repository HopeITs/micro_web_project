<?php

namespace Tests\Feature;

use App\Livewire\ProjectFollowPath;
use App\Models\WebAccount;
use App\Services\Desk\Today;
use App\Services\FollowUp\FollowPath;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** X13.1: the follow-up path, its responsible volunteer, the "my files" desk card and the carry-over of the old task board. */
class FollowPathScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    private function project(string $state, int $skip = 0): int
    {
        $id = (int) DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'ALP')->whereNull('p.deleted_at')->orderBy('p.id')->skip($skip)->value('p.id');
        DB::table('project_state_history')->where('project_id', $id)->update(['is_current' => false]);
        DB::table('project_state_history')->insert([
            'city_id' => DB::table('projects')->where('id', $id)->value('city_id'), 'project_id' => $id, 'project_state_id' => DB::table('project_states')->where('name_en', $state)->value('id'),
            'changed_on' => '2026-12-01', 'is_current' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // A clean start: no record proves anything yet.
        DB::table('projects')->where('id', $id)->update(['responsible_account_id' => null, 'project_subtype_id' => null]);
        foreach (['checklists', 'skills_tests', 'price_quotes', 'disbursement_requests', 'equipment_receipts', 'partnership_contracts', 'visits', 'website_stories', 'attachments'] as $table) {
            DB::table($table)->where('project_id', $id)->update(['deleted_at' => now()]);
        }

        return $id;
    }

    private function step(string $nameAr): int
    {
        return (int) DB::table('follow_steps')->where('name_ar', $nameAr)->value('id');
    }

    private function path(int $project): array
    {
        app()->setLocale('ar');

        return app(FollowPath::class)->paths(DB::table('projects')->where('id', $project)->get())[$project];
    }

    private function churchOpinion(int $project): void
    {
        $city = (int) DB::table('projects')->where('id', $project)->value('city_id');
        $position = DB::table('checklist_positions')->where('type', 'k')->value('id') ?? DB::table('checklist_positions')->insertGetId(['type' => 'k', 'name_ar' => 'كاهن', 'created_at' => now(), 'updated_at' => now()]);
        $member = DB::table('checklist_members')->insertGetId(['city_id' => $city, 'checklist_position_id' => $position, 'name_ar' => FollowPath::CHURCH_MEMBER, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('checklist_member_opinions')->insert(['city_id' => $city, 'person_id' => DB::table('project_applicants')->where('project_id', $project)->whereNull('deleted_at')->value('person_id'),
            'checklist_member_id' => $member, 'location' => 'k', 'notes' => 'موافقة', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_visit_steps_follow_the_visit_count_of_the_project_type(): void
    {
        $project = $this->project('Financed');
        $steps = fn () => collect($this->path($project)['steps'])->pluck('applies', 'proof');
        // A standard project: M1, M2, M3 and the final visit; M5 belongs to agricultural projects only.
        $this->assertSame(['yes', 'yes', 'yes', 'yes', 'no'], [$steps()['me_visit_1'], $steps()['me_visit_2'], $steps()['me_visit_3'], $steps()['me_visit_4'], $steps()['me_visit_5']]);
        $type = DB::table('project_types')->insertGetId(['name_ar' => 'مشروع زراعي', 'name_en' => 'Agricultural', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('projects')->where('id', $project)->update(['project_type_id' => $type]);
        $this->assertSame('yes', $steps()['me_visit_5']);
        DB::table('project_types')->where('id', $type)->update(['name_ar' => 'طاقة شمسية']);
        $this->assertSame(['yes', 'yes', 'no', 'no', 'no'], [$steps()['me_visit_1'], $steps()['me_visit_2'], $steps()['me_visit_3'], $steps()['me_visit_4'], $steps()['me_visit_5']]);
    }

    public function test_the_path_follows_the_records_and_the_team_ticks(): void
    {
        $this->assertSame(29, DB::table('follow_steps')->count());
        $project = $this->project('Under Review');
        $this->assertSame('تحديد المتطوع المسؤول', $this->path($project)['next']['name']);
        $this->assertSame('later', collect($this->path($project)['steps'])->firstWhere('name_ar', 'عرض السعر')['applies']);

        // The administrator names the responsible volunteer on the path card.
        $volunteer = $this->account('role.data-entry');
        $this->actingAs($this->account('role.administrator'));
        $this->get("/ar/projects/{$project}")->assertOk()->assertSeeLivewire(ProjectFollowPath::class);
        Livewire::test(ProjectFollowPath::class, ['projectId' => $project])->set('responsible', (string) $volunteer->id)->call('assign')
            ->assertHasNoErrors()->assertSee(__('follow.assigned'));
        $this->assertSame($volunteer->id, (int) DB::table('projects')->where('id', $project)->value('responsible_account_id'));
        $this->assertSame('رأي الطائفة', $this->path($project)['next']['name']);

        // The volunteer ticks the next step; a financial account may not tick a data-entry step of someone else's file.
        $this->actingAs($volunteer);
        // The project page is a read-only guide (owner, 16 Dec 2026): registrations first, M&E visits last, no tick buttons; a step is ticked by its activity.
        Livewire::test(ProjectFollowPath::class, ['projectId' => $project])->assertDontSeeHtml('data-mark=')->assertSee(__('follow.guide.zero_form'))->assertSee('الزيارة M1')
            ->assertSeeHtml('data-project-activities')->assertSee(__('follow.activities.none'));
        // No done without the record (owner, 23 Dec 2026): refused and nothing stored; with the opinion in the checklist the step waits for the answer.
        try {
            app(FollowPath::class)->set($volunteer, $project, $this->step('رأي الطائفة'), 'done');
            $this->fail('a step was done without its record');
        } catch (ValidationException $e) {
            $this->assertSame([__('follow.errors.no_record', ['step' => 'رأي الطائفة'])], $e->errors()['step']);
        }
        $this->assertFalse(DB::table('project_follow_steps')->where('project_id', $project)->exists());
        $this->churchOpinion($project);
        $this->assertSame(['رأي الطائفة', true, __('follow.awaiting')], array_values(array_intersect_key($this->path($project)['next'], ['name' => 1, 'ask' => 1, 'hint' => 1])));
        app(FollowPath::class)->set($volunteer, $project, $this->step('رأي الطائفة'), 'done');
        // «Not needed» asks for no record.
        app(FollowPath::class)->set($volunteer, $project, $this->step('زيارة المحل'), 'not_needed');
        $this->assertSame('المفتاحيين', $this->path($project)['next']['name']);
        $this->actingAs($this->account('role.financial'));
        try {
            app(FollowPath::class)->set($this->account('role.financial'), $project, $this->step('المفتاحيين'), 'done');
            $this->fail('a financial account ticked a data-entry step');
        } catch (HttpException $e) {
            $this->assertContains($e->getStatusCode(), [403, 404]);
        }

        // Accepted: the steps after acceptance apply; a price quote with its item waits for the answer, which can be taken back.
        $this->project('Accepted') === $project || $this->fail('another project');
        DB::table('projects')->where('id', $project)->update(['responsible_account_id' => $volunteer->id]);
        $quote = collect($this->path($project)['steps'])->firstWhere('name_ar', 'عرض السعر');
        $this->assertSame(['yes', 'open'], [$quote['applies'], $quote['status']]);
        $id = DB::table('price_quotes')->insertGetId(['city_id' => DB::table('projects')->where('id', $project)->value('city_id'), 'project_id' => $project, 'supplier_name' => 'مورد', 'quoted_on' => '2026-12-10', 'created_at' => now(), 'updated_at' => now()]);
        $quote = collect($this->path($project)['steps'])->firstWhere('name_ar', 'عرض السعر');
        $this->assertSame(['open', 'partial', [__('follow.missing.priced_item')]], [$quote['status'], $quote['record'], $quote['missing']]);
        DB::table('price_quote_items')->insert(['city_id' => DB::table('projects')->where('id', $project)->value('city_id'), 'price_quote_id' => $id, 'item_name' => 'براد', 'unit_price' => 200, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['done', ['done', 'auto', false]], ['open', ['open', null, true]]] as [$set, $expected]) {
            app(FollowPath::class)->set($this->account('role.administrator'), $project, $quote['id'], $set);
            $now = collect($this->path($project)['steps'])->firstWhere('name_ar', 'عرض السعر');
            $this->assertSame($expected, [$now['status'], $now['source'], $now['ask']]);
        }

        $this->assertSame(['follow.responsible_set', 'follow.step_set', 'follow.step_set', 'follow.step_set', 'follow.step_set'],
            DB::table('account_audit_events')->where('event_type', 'like', 'follow.%')->orderBy('id')->pluck('event_type')->all());
    }

    public function test_the_course_is_for_new_projects_and_a_rejection_stops_after_the_message(): void
    {
        $project = $this->project('Accepted');
        $expand = DB::table('project_subtypes')->where('name_en', 'Development/Expand')->value('id');
        DB::table('projects')->where('id', $project)->update(['project_subtype_id' => $expand]);
        $this->assertSame('no', collect($this->path($project)['steps'])->firstWhere('name_ar', 'دورة إدارة المشاريع')['applies']);

        $rejected = $this->project('Rejected', 1);
        $steps = collect($this->path($rejected)['steps']);
        $this->assertSame('done', $steps->firstWhere('name_ar', 'قرار المشروع')['status']);
        $this->assertSame('no', $steps->firstWhere('name_ar', 'عرض السعر')['applies']);
        $this->assertSame(0, $steps->where('phase', '<>', 'study')->where('applies', 'yes')->count());
    }

    public function test_my_files_lists_the_volunteers_files_with_the_rejection_reminder_first(): void
    {
        $volunteer = $this->account('role.data-entry');
        $study = $this->project('Under Review');
        $rejected = $this->project('Rejected', 1);
        DB::table('projects')->whereIn('id', [$study, $rejected])->update(['responsible_account_id' => $volunteer->id]);

        $this->actingAs($volunteer);
        $files = app(FollowPath::class)->files($volunteer, false);
        $this->assertSame([$rejected, $study], array_column($files['rows'], 'id'));
        $this->assertTrue($files['rows'][0]['urgent']);
        // The home page: the volunteer's own steps, the one to tell first.
        $steps = collect(app(Today::class)->build($volunteer)['segments'])->firstWhere('key', 'steps');
        $this->assertSame([$rejected, $study], array_slice(array_column($steps['rows'], 'project'), 0, 2));
        $this->assertTrue($steps['rows'][0]['late']);
        $this->get('/ar')->assertOk()->assertSee('data-segment="steps"', false)->assertSee(__('follow.board.told_tag'));

        // The administrator (project manager of the city) sees where the team's files stand and those stuck, not another's own steps.
        $this->actingAs($this->account('role.administrator'));
        $this->get('/ar')->assertOk()->assertSee('data-phase="study"', false)->assertSee('data-segment="stuck"', false)->assertDontSee('data-segment="steps"', false);
        $this->assertSame([], app(FollowPath::class)->files($this->account('role.administrator'), false)['rows']);
    }

    public function test_a_step_taken_back_without_a_record_waits_for_the_record_and_the_answer(): void
    {
        $project = $this->project('Under Review');
        $step = $this->step('اللجنة الأولى');
        DB::table('checklists')->where('project_id', $project)->update(['team_date' => null]);
        DB::table('project_follow_steps')->insert(['city_id' => DB::table('projects')->where('id', $project)->value('city_id'), 'project_id' => $project, 'follow_step_id' => $step,
            'status' => 'done', 'source' => 'seeded', 'created_at' => now(), 'updated_at' => now()]);
        $status = fn () => collect($this->path($project)['steps'])->firstWhere('id', $step)['status'];
        $this->assertSame('done', $status(), 'an old tick stays');

        $admin = $this->account('role.administrator');
        app(FollowPath::class)->set($admin, $project, $step, 'open');
        $this->assertSame('open', $status());
        try {
            app(FollowPath::class)->set($admin, $project, $step, 'done');
            $this->fail('done without its record');
        } catch (ValidationException) {
            $this->assertSame('open', $status());
        }

        DB::table('checklists')->updateOrInsert(['project_id' => $project], ['person_id' => DB::table('project_applicants')->where('project_id', $project)->value('person_id'), 'city_id' => DB::table('projects')->where('id', $project)->value('city_id'), 'team_date' => '2026-12-20', 'deleted_at' => null]);
        $this->assertSame('open', $status(), 'the record alone does not make it done');
        app(FollowPath::class)->set($admin, $project, $step, 'done');
        $this->assertSame('done', $status());
        // The record goes: so does the answer over it.
        DB::table('checklists')->where('project_id', $project)->update(['team_date' => null]);
        $this->assertSame('open', $status());
        $this->artisan('follow:seed-from-old', ['--write' => true])->assertSuccessful();
    }

    public function test_the_old_task_ticks_are_carried_over_once(): void
    {
        $project = $this->project('Under Review');
        $task = DB::table('task_definitions')->where('name_ar', 'الطائفة')->value('id');
        // Owner, 15 Dec 2026: the old "team meeting" is the first committee.
        $meeting = DB::table('task_definitions')->where('name_ar', 'اجتماع الفريق')->value('id');
        $this->assertNotNull($task);
        $this->assertNotNull($meeting);
        DB::table('project_tasks')->where('project_id', $project)->delete();
        foreach ([$task, $meeting] as $definition) {
            DB::table('project_tasks')->insert(['city_id' => DB::table('projects')->where('id', $project)->value('city_id'), 'project_id' => $project, 'task_definition_id' => $definition,
                'state' => 1, 'task_date' => '2026-11-02 10:00:00', 'created_at' => now(), 'updated_at' => now()]);
        }
        $step = $this->step('رأي الطائفة');

        $this->artisan('follow:seed-from-old')->assertSuccessful();
        $this->assertFalse(DB::table('project_follow_steps')->where('project_id', $project)->exists(), 'a report writes nothing');

        $this->artisan('follow:seed-from-old', ['--write' => true])->assertSuccessful();
        $row = DB::table('project_follow_steps')->where('project_id', $project)->where('follow_step_id', $step)->first();
        $this->assertSame(['done', 'seeded', '2026-11-02'], [$row->status, $row->source, substr((string) $row->done_on, 0, 10)]);
        $this->assertSame('done', collect($this->path($project)['steps'])->firstWhere('id', $step)['status']);
        $this->assertSame('done', collect($this->path($project)['steps'])->firstWhere('id', $this->step('اللجنة الأولى'))['status']);

        $this->artisan('follow:seed-from-old', ['--write' => true])->assertSuccessful();
        $this->assertSame(2, DB::table('project_follow_steps')->where('project_id', $project)->count());
    }
}
