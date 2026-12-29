<?php

namespace Tests\Feature;

use App\Livewire\WebsiteStoryPanel;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Desk\Today;
use App\Services\Website\StoryService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class WebsiteStoryTest extends TestCase
{
    use RefreshDatabase;

    private function project(string $city, string $state): int
    {
        $id = (int) DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', $city)->whereNull('p.deleted_at')->orderBy('p.id')->value('p.id');
        DB::table('project_state_history')->where('project_id', $id)->update(['is_current' => false]);
        DB::table('project_state_history')->insert([
            'city_id' => DB::table('projects')->where('id', $id)->value('city_id'), 'project_id' => $id,
            'project_state_id' => DB::table('project_states')->where('name_en', $state)->value('id'),
            'changed_on' => '2026-01-01', 'is_current' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    public function test_data_entry_writes_sends_and_reopens_the_story_of_a_funded_project(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['database.connections.website' => ['driver' => 'sqlite', 'database' => '']]);
        $writer = $this->account('role.data-entry');
        $project = $this->project('ALP', 'Financed');
        $this->actingAs($writer);

        $this->get("/ar/projects/{$project}")->assertOk()->assertSee('pj-tab-story', false);

        $panel = Livewire::actingAs($writer)->test(WebsiteStoryPanel::class, ['projectId' => $project])
            ->assertSee(__('story.status.new'))
            ->call('send')->assertHasErrors(['form.story', 'form.governorate'])
            ->set('form.latitude', '36.2')->call('save')->assertHasErrors('form.latitude')
            ->set('form.longitude', '37.1')->set('form.story', 'قصة تجريبية')->call('save')->assertHasNoErrors();
        $this->assertSame('draft', DB::table('website_stories')->where('project_id', $project)->value('status'));

        $panel->set('form.governorate', 'idleb')->call('send')->assertHasNoErrors()->assertSee(__('story.status.sent'))
            ->set('form.story', 'تغيير')->call('save')->assertHasErrors('form.story');
        $row = DB::table('website_stories')->where('project_id', $project)->first();
        $this->assertSame(['sent', 'قصة تجريبية', 'idleb'], [$row->status, $row->story, $row->governorate]);
        $this->assertNotNull($row->sent_at);

        $panel->call('reopen')->assertSee(__('story.status.draft'));
        $this->assertSame(['story.saved', 'story.sent', 'story.reopened'],
            DB::table('account_audit_events')->where('event_type', 'like', 'story.%')->orderBy('id')->pluck('event_type')->all());
    }

    public function test_the_tab_is_only_for_funded_projects_and_writers(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['database.connections.website' => ['driver' => 'sqlite', 'database' => '']]);
        $project = $this->project('DAM', 'Waiting');
        $this->actingAs($this->account('role.data-entry'))->get("/ar/projects/{$project}")->assertOk()->assertDontSee('pj-tab-story', false);

        $this->project('DAM', 'Financed');
        $reader = WebAccount::query()->where('username', 'like', 'role.%')->get()
            ->first(fn ($a) => app(AccountAccess::class)->check($a, (int) DB::table('projects')->where('id', $project)->value('city_id'), 'projects.view')
                && ! app(AccountAccess::class)->check($a, (int) DB::table('projects')->where('id', $project)->value('city_id'), 'applications.manage'));
        $this->assertNotNull($reader);
        $this->actingAs($reader)->get("/ar/projects/{$project}")->assertOk()->assertDontSee('pj-tab-story', false);

        $this->expectException(NotFoundHttpException::class);
        app(StoryService::class)->save($reader, $project, ['story' => 'x']);
    }

    private function websiteWith(int $city, int $number, array $row = []): void
    {
        config(['database.connections.website' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('website');
        Schema::connection('website')->create('projects', function ($t) {
            $t->integer('id');
            $t->integer('MPE_City');
            $t->integer('MicroProject_ID');
            $t->integer('MPE_Published')->default(0);
            $t->integer('english_check')->default(0);
            $t->string('latitude')->default('0');
            $t->string('longtitude')->default('0');
            $t->string('MPE_Video')->default('0');
            $t->string('micro_return_note')->nullable();
            $t->string('micro_return_at')->nullable();
        });
        Schema::connection('website')->create('projects_english', function ($t) {
            $t->integer('project_id');
            $t->string('MPE_Name')->nullable();
            $t->text('MPE_Suffering')->nullable();
            $t->text('MPE_ExpSkill')->nullable();
        });
        DB::connection('website')->table('projects')->insert(['id' => 41, 'MPE_City' => $city, 'MicroProject_ID' => $number] + $row);
        DB::connection('website')->table('projects_english')->insert(['project_id' => 41, 'MPE_Name' => 'اسم', 'MPE_Suffering' => 'قصة بالعربي', 'MPE_ExpSkill' => 'خبرة']);
    }

    public function test_an_accepted_project_has_the_tab_one_story_field_and_feeds_the_export_view(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['database.connections.website' => ['driver' => 'sqlite', 'database' => '']]);
        $writer = $this->account('role.data-entry');
        $project = $this->project('ALP', 'Accepted');
        $this->actingAs($writer)->get("/ar/projects/{$project}")->assertOk()->assertSee('pj-tab-story', false);

        // Text kept in the old hardship field is shown after the story and joined when saved.
        DB::table('website_stories')->insert(['city_id' => DB::table('projects')->where('id', $project)->value('city_id'), 'project_id' => $project,
            'story' => 'القصة', 'suffering' => 'المعاناة', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        $panel = Livewire::actingAs($writer)->test(WebsiteStoryPanel::class, ['projectId' => $project]);
        $this->assertSame("القصة\n\nالمعاناة", $panel->get('form.story'));
        $this->assertSame(0, DB::table('website_story_export')->count(), 'a draft is not exported');

        $panel->set('form.governorate', 'aleppo')->call('send')->assertHasNoErrors();
        $row = DB::table('website_stories')->where('project_id', $project)->first();
        $this->assertSame([null, "القصة\n\nالمعاناة"], [$row->suffering, $row->story]);

        $export = DB::table('website_story_export')->where('project_id', $project)->first();
        $this->assertSame(['ALP', 'aleppo', "القصة\n\nالمعاناة", 'Accepted', 0], [$export->city_code, $export->governorate, $export->story_ar, $export->project_state, (int) $export->is_funded]);
        $this->assertSame([], array_values(array_intersect(array_keys((array) $export), ['national_number', 'mobile', 'home_address', 'birth_date'])), 'no identifier leaves in the view');
    }

    public function test_the_website_progress_and_the_dashboard_return_reach_the_writer(): void
    {
        $this->seed(DatabaseSeeder::class);
        $writer = $this->account('role.data-entry');
        $project = $this->project('ALP', 'Financed');
        $number = (int) DB::table('projects')->where('id', $project)->value('project_number');
        $this->websiteWith(3, $number);
        $this->actingAs($writer);

        $panel = Livewire::actingAs($writer)->test(WebsiteStoryPanel::class, ['projectId' => $project])
            ->set('form.story', 'قصة')->set('form.governorate', 'aleppo')->call('send')
            ->assertSee(__('story.progress.translating'));
        $english = fn (array $v) => DB::connection('website')->table('projects_english')->where('project_id', 41)->update($v);
        $english(['MPE_Suffering' => 'The story in English']);
        $panel->call('$refresh')->assertSee(__('story.progress.translated'))->assertSee('The story in English');
        DB::connection('website')->table('projects')->where('id', 41)->update(['english_check' => 1]);
        $panel->call('$refresh')->assertSee(__('story.progress.checked'));
        DB::connection('website')->table('projects')->where('id', 41)->update(['MPE_Published' => 1]);
        $panel->call('$refresh')->assertSee(__('story.progress.published'))->assertSee('projectDetailsModal=41', false);

        // A return older than the sending changes nothing; a newer one opens the story with its note and shows on the desk.
        $sent = DB::table('website_stories')->where('project_id', $project)->value('sent_at');
        DB::connection('website')->table('projects')->where('id', 41)->update(['micro_return_note' => 'غيّروا الصورة', 'micro_return_at' => now()->subDay()->toDateTimeString()]);
        $this->assertSame(0, app(StoryService::class)->syncReturns());
        DB::connection('website')->table('projects')->where('id', 41)->update(['micro_return_at' => now()->addMinute()->toDateTimeString()]);
        $this->assertSame(1, app(StoryService::class)->syncReturns());
        $this->assertSame(0, app(StoryService::class)->syncReturns());
        $this->assertSame(['returned', 'غيّروا الصورة'], [DB::table('website_stories')->where('project_id', $project)->value('status'), DB::table('website_stories')->where('project_id', $project)->value('return_note')]);
        $this->assertNotNull($sent);

        $waiting = collect(app(Today::class)->build($writer)['segments'])->firstWhere('key', 'story_returns');
        $this->assertSame([1, $project], [$waiting['count'], $waiting['rows'][0]['project']]);
        $panel = Livewire::actingAs($writer)->test(WebsiteStoryPanel::class, ['projectId' => $project])->assertSee('غيّروا الصورة')->call('send')->assertHasNoErrors();
        $this->assertSame('sent', DB::table('website_stories')->where('project_id', $project)->value('status'));
    }
}
