<?php

namespace Tests\Feature;

use App\Livewire\WebsiteStoryPanel;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Website\StoryService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
}
