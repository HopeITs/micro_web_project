<?php

namespace Tests\Feature;

use App\Livewire\ComplaintsPage;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** X13.6: the team enters a complaint, logistics answers, the project manager confirms and it is closed; people are told at each step. */
class ComplaintScenarioTest extends TestCase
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

    private function city(): int
    {
        return (int) DB::table('cities')->where('code', 'ALP')->value('id');
    }

    public function test_pages_open_only_for_the_people_with_a_duty(): void
    {
        foreach (['role.legal', 'role.financial', 'role.guest', 'role.media'] as $name) {
            $this->actingAs($this->account($name));
            $this->get('/ar/complaints')->assertForbidden();
        }
        foreach (['role.data-entry', 'role.monitoring', 'role.logistics', 'role.administrator'] as $name) {
            $this->actingAs($this->account($name));
            $this->get('/ar/complaints')->assertOk()->assertSee(__('hc.nav_complaints'));
        }
    }

    public function test_the_full_path_new_answered_closed_with_notices(): void
    {
        $project = DB::table('projects')->where('city_id', $this->city())->whereNull('deleted_at')->orderBy('id')->first(['id', 'project_number']);

        $this->actingAs($this->account('role.data-entry'));
        Livewire::test(ComplaintsPage::class)->call('openAdd')->set('add.city', (string) $this->city())->call('saveAdd')->assertHasErrors(['add.body'])
            ->set('add.body', 'لا يوجد ماء في الورشة')->set('add.area', 'الميدان')->call('pickProjectResult', (int) $project->id)->call('saveAdd')
            ->assertHasNoErrors()->assertSee('الميدان');
        $id = (int) DB::table('complaints')->value('id');
        $this->assertSame('new', DB::table('complaints')->where('id', $id)->value('status'));
        $this->assertSame((int) $project->id, (int) DB::table('complaints')->where('id', $id)->value('project_id'));
        $log = $this->account('role.logistics');
        $this->assertTrue(DB::table('web_notices')->where('account_id', $log->id)->where('title', __('complaints.notice.new_title', [], 'ar'))->exists(), 'logistics is told');
        $this->assertTrue(DB::table('web_notices')->where('account_id', $this->account('role.monitoring')->id)->where('title', __('complaints.notice.new_title', [], 'ar'))->exists(), 'M&E is told');

        // The data-entry volunteer who entered it cannot answer or confirm.
        $page = Livewire::test(ComplaintsPage::class)->call('view', $id)->assertDontSee(__('complaints.send_answer'))->assertDontSee(__('complaints.confirm'));
        $page->call('saveReply')->assertForbidden();
        $this->assertSame('new', DB::table('complaints')->where('id', $id)->value('status'));
    }

    public function test_logistics_answers_and_the_manager_confirms_only_a_settling_answer(): void
    {
        $id = (int) DB::table('complaints')->insertGetId(['city_id' => $this->city(), 'area' => 'س', 'body' => 'شكوى', 'received_on' => now()->toDateString(), 'status' => 'new',
            'created_by_account_id' => $this->account('role.data-entry')->id, 'created_at' => now(), 'updated_at' => now()]);

        // The manager cannot confirm before an answer.
        $this->actingAs($this->account('role.administrator'));
        Livewire::test(ComplaintsPage::class)->call('view', $id)->assertDontSee(__('complaints.confirm'));

        $this->actingAs($this->account('role.logistics'));
        Livewire::test(ComplaintsPage::class)->call('view', $id)->assertDontSee(__('complaints.confirm'))
            ->set('reply.outcome', 'will_solve')->set('reply.body', 'خلال أسبوع')->call('saveReply')->assertHasNoErrors();
        $this->assertSame('answered', DB::table('complaints')->where('id', $id)->value('status'));
        $this->assertTrue(DB::table('web_notices')->where('account_id', $this->account('role.data-entry')->id)->where('title', __('complaints.notice.reply_title', [], 'ar'))->exists(), 'who entered it is told');

        // "Will be solved" cannot be confirmed.
        $this->actingAs($this->account('role.administrator'));
        $page = Livewire::test(ComplaintsPage::class)->call('view', $id)->assertSee(__('complaints.waiting_solution'))->assertDontSee(__('complaints.confirm_hint'));
        $page->call('confirm')->assertHasErrors('confirm');
        $this->assertSame('answered', DB::table('complaints')->where('id', $id)->value('status'));

        $this->actingAs($this->account('role.logistics'));
        Livewire::test(ComplaintsPage::class)->call('view', $id)->set('reply.outcome', 'solved')->call('saveReply')->assertHasNoErrors();

        $this->actingAs($this->account('role.administrator'));
        Livewire::test(ComplaintsPage::class)->call('view', $id)->assertSee(__('complaints.confirm_hint'))->call('confirm')->assertHasNoErrors()->assertSee(__('complaints.closed_said'));
        $this->assertSame('closed', DB::table('complaints')->where('id', $id)->value('status'));
        $this->assertSame($this->account('role.administrator')->id, (int) DB::table('complaints')->where('id', $id)->value('confirmed_by_account_id'));

        // A closed complaint takes no more answers; the audit trail holds the three steps.
        $this->actingAs($this->account('role.logistics'));
        Livewire::test(ComplaintsPage::class)->call('view', $id)->assertDontSee(__('complaints.send_answer'));
        foreach (['complaint.replied', 'complaint.closed'] as $event) {
            $this->assertTrue(DB::table('account_audit_events')->where('event_type', $event)->exists(), $event);
        }
    }

    public function test_suggestions_and_picks_follow_the_cities_where_the_account_enters_complaints(): void
    {
        $other = (int) DB::table('cities')->where('id', '!=', $this->city())->value('id');
        $foreign = (int) DB::table('projects')->where('city_id', $other)->whereNull('deleted_at')->value('id');
        $account = $this->account('role.data-entry');
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'complaints.manage')->where('city_id', '!=', $this->city())->update(['revoked_at' => now()]);
        AccountAccess::forget();
        $this->actingAs($account);
        Livewire::test(ComplaintsPage::class)->call('openAdd')->call('pickProjectResult', $foreign)->assertHasErrors('projectPick');
    }

    /** X17.3.3: the list in the new look: a title, the order in the column name, and one button for the next step of whoever has it. */
    public function test_the_list_in_the_new_look_shows_the_next_step_only_to_who_has_it(): void
    {
        $this->actingAs($this->account('role.data-entry'));
        Livewire::test(ComplaintsPage::class)->call('openAdd')->set('add.city', (string) $this->city())->set('add.body', 'المحل بلا كهرباء')->set('add.area', 'العزيزية')->call('saveAdd')->assertHasNoErrors();
        $id = (int) DB::table('complaints')->value('id');
        $html = $this->get('/ar/complaints')->assertOk()->assertSee('data-list-plain', false)->assertSee(__('complaints.intro', [], 'ar'))->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $page = Livewire::test(ComplaintsPage::class)->assertSee(trans_choice('complaints.count', 1, ['count' => 1]))->assertSee('المحل بلا كهرباء')->assertDontSeeHtml('data-row-action=');
        $page->call('sortTo', '-date')->assertSet('sortKey', 'date')->assertSet('sortDir', 'desc')->assertSeeHtml('aria-sort="descending"')->call('sortTo', 'mobile')->assertSet('sortKey', '');
        $page->set('q', 'لا يوجد هنا')->assertSeeHtml(e("\$set('q', '')"))->assertSee(__('complaints.none'))->set('q', '')->assertDontSeeHtml(e("\$set('q', '')"));

        $this->actingAs($this->account('role.logistics'));
        Livewire::test(ComplaintsPage::class)->assertSeeHtml('data-row-action="reply"')->call('view', $id)->set('reply.outcome', 'solved')->call('saveReply')->assertHasNoErrors()->assertDontSeeHtml('data-row-action="confirm"');
        $this->actingAs($this->account('role.administrator'));
        Livewire::test(ComplaintsPage::class)->assertSeeHtml('data-row-action="confirm"')->call('view', $id)->call('confirm')->assertHasNoErrors()->call('selectTab', 'all')->assertDontSeeHtml('data-row-action=');
    }
}
