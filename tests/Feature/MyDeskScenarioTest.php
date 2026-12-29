<?php

namespace Tests\Feature;

use App\Livewire\MyDesk;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\Desk\DeskSummary;
use App\Services\Desk\Today;
use App\Support\Navigation;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The home page's user scenarios (X3, X17.1.4): the numbers equal direct queries and leave out the cities the account does not hold, only
 * the account's own saved items appear, a guest sees no work or notices, and the page renders in Arabic and English.
 */
class MyDeskScenarioTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    private array $cities;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->cities = DB::table('cities')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertGreaterThanOrEqual(2, count($this->cities));
    }

    private function as(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    /** Keeps the account's grants in one city only (the others are revoked, as an administrator would). */
    private function onlyCity(WebAccount $account, int $city): void
    {
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', '<>', $city)->update(['revoked_at' => now()]);
    }

    /** @return array<string, array<string, mixed>> the account's kinds of work by key */
    private function segments(WebAccount $account): array
    {
        request()->attributes->replace([]);

        return array_column(app(Today::class)->build($account->fresh())['segments'], null, 'key');
    }

    private function projectIn(int $city, int $skip = 0): object
    {
        return DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')->orderBy('id')->skip($skip)->firstOrFail();
    }

    private function setState(int $project, string $state): void
    {
        $id = (int) DB::table('project_states')->where('name_en', $state)->value('id');
        $this->assertGreaterThan(0, $id);
        DB::table('project_state_history')->where('project_id', $project)->where('is_current', true)->update(['project_state_id' => $id]);
    }

    public function test_the_counts_equal_direct_queries_and_leave_out_other_cities(): void
    {
        [$a, $b] = $this->cities;
        $admin = $this->as('administrator');
        $today = now()->toDateString();

        // Waiting decisions and accepted-without-loan projects in both cities.
        foreach ([$a, $b] as $city) {
            $this->setState($this->projectIn($city, 0)->id, 'Waiting');
            $this->setState($this->projectIn($city, 1)->id, 'Under Review');
            $accepted = $this->projectIn($city, 2)->id;
            $this->setState($accepted, 'Accepted');
            DB::table('loans')->where('project_id', $accepted)->update(['deleted_at' => now()]);
        }
        // Visits due: one per city, one far ahead (not due), one already seen.
        $notice = fn (int $city, string $date, bool $seen = false) => DB::table('web_notices')->insert(['city_id' => $city, 'account_id' => null, 'kind' => 'visit', 'notice_date' => $date,
            'title' => 'v', 'body' => 'Visit M1-1', 'seen' => $seen, 'retired_by_kobo' => false, 'created_at' => now()]);
        $notice($a, $today);
        $notice($a, now()->subDay()->toDateString());
        $notice($b, now()->subDays(3)->toDateString());
        $notice($b, now()->addDays(40)->toDateString());
        $notice($a, $today, true);
        // Executive files: expiring in a, expired in b, far in b.
        $file = fn (int $city, int $skip, string $current, int $months) => DB::table('executive_files')->insert(['city_id' => $city, 'project_id' => $this->projectIn($city, $skip)->id,
            'current_on' => $current, 'months' => $months, 'created_at' => now(), 'updated_at' => now()]);
        $file($a, 0, now()->subMonths(12)->toDateString(), 12);
        $file($b, 1, now()->subMonths(30)->toDateString(), 12);
        $file($b, 2, $today, 60);
        // My notices.
        foreach ([$a, $b] as $city) {
            DB::table('web_notices')->insert(['city_id' => $city, 'account_id' => $admin->id, 'kind' => 'message', 'notice_date' => $today, 'title' => 'm', 'body' => 'b', 'seen' => false, 'retired_by_kobo' => false, 'created_at' => now()]);
        }

        $counts = fn (array $cities) => [
            'decisions' => DB::table('projects as p')->whereNull('p.deleted_at')->whereIn('p.city_id', $cities)->whereIn('p.id', fn ($q) => $q->select('project_id')->from('project_state_history')
                ->where('is_current', 1)->whereNull('deleted_at')->whereIn('project_state_id', DB::table('project_states')->whereIn('name_en', ['Waiting', 'Under Review'])->pluck('id')))->count(),
            'no_loan' => DB::table('projects as p')->whereNull('p.deleted_at')->whereIn('p.city_id', $cities)->whereIn('p.id', fn ($q) => $q->select('project_id')->from('project_state_history')
                ->where('is_current', 1)->whereNull('deleted_at')->where('project_state_id', DB::table('project_states')->where('name_en', 'Accepted')->value('id')))
                ->whereNotIn('p.id', DB::table('loans')->whereNull('deleted_at')->select('project_id'))->count(),
            'overdue' => (int) DB::selectOne('select count(distinct p.id) c from loan_installments i join loans l on l.id = i.loan_id join projects p on p.id = l.project_id where i.deleted_at is null and l.deleted_at is null '
                .'and p.deleted_at is null and i.is_paid = 0 and i.due_on < ? and p.city_id in ('.implode(',', $cities).')', [$today])->c,
            'missed' => DB::table('web_notices')->where('kind', 'visit')->whereNull('account_id')->where('seen', 0)->whereIn('city_id', $cities)->where('notice_date', '<', $today)->count(),
            'visits' => DB::table('web_notices')->where('kind', 'visit')->whereNull('account_id')->where('seen', 0)->whereIn('city_id', $cities)->where('notice_date', '>=', $today)
                ->where('notice_date', '<', now()->addDays(7)->toDateString())->count(),
            'executive' => collect(DB::table('executive_files as f')->join('projects as p', 'p.id', '=', 'f.project_id')->whereNull('f.deleted_at')->whereNull('p.deleted_at')->whereIn('f.city_id', $cities)->get(['f.current_on', 'f.months']))
                ->filter(fn ($f) => Carbon::parse($f->current_on)->addMonthsNoOverflow((int) $f->months)->lt(now()->addDays(30)->startOfDay()))->count(),
            'notices' => DB::table('web_notices')->where('account_id', $admin->id)->where('seen', 0)->whereIn('city_id', $cities)->count(),
        ];

        // An empty kind may be left out; the expired and the soon expiring executive files are two kinds.
        $of = fn (array $segments, string $key) => $key === 'executive' ? ($segments['executive_expired']['count'] ?? 0) + ($segments['executive_soon']['count'] ?? 0) : ($segments[$key]['count'] ?? 0);
        $all = $this->segments($admin);
        foreach (['decisions', 'no_loan', 'overdue', 'missed', 'executive', 'notices'] as $key) {
            $this->assertSame($counts($this->cities)[$key], $of($all, $key), "$key (all cities)");
        }
        foreach (['decisions', 'no_loan', 'missed', 'executive'] as $key) {
            $this->assertGreaterThan(0, $of($all, $key), $key);
        }

        // A data-entry account held in one city counts that city alone.
        $entry = $this->as('data-entry');
        $this->onlyCity($entry, $a);
        $one = $this->segments($entry);
        foreach (['visits', 'missed'] as $key) {
            $this->assertSame($counts([$a])[$key], $of($one, $key), "$key (city $a only)");
        }
        $this->assertSame(1, $of($one, 'missed'));
        $this->assertLessThan($of($all, 'missed'), $of($one, 'missed'));

        // Same for the financial account in the second city.
        $financial = $this->as('financial');
        $this->onlyCity($financial, $b);
        $two = $this->segments($financial);
        foreach (['no_loan', 'overdue'] as $key) {
            $this->assertSame($counts([$b])[$key], $of($two, $key), "$key (city $b only)");
        }
        // Executive files are asked of who renews them: the legal account, not finance.
        $this->assertSame(0, $of($two, 'executive'));
        $legal = $this->as('legal');
        $this->onlyCity($legal, $b);
        $three = $this->segments($legal);
        $this->assertSame($counts([$b])['executive'], $of($three, 'executive'));
        $this->assertLessThan($of($all, 'executive'), $of($three, 'executive'));
    }

    public function test_the_old_task_board_is_gone_from_the_desk_and_the_menus_and_a_saved_layout_still_loads(): void
    {
        $admin = $this->as('administrator');
        $menu = collect(Navigation::for($admin))->flatten(1);
        $this->assertTrue($menu->contains('key', 'follow'));
        $this->assertFalse($menu->contains('key', 'tasks'));
        $this->get('/ar')->assertOk()->assertDontSee('/task-board', false);

        DB::table('desk_layouts')->insert(['account_id' => $admin->id, 'layout' => json_encode([['key' => 'tasks', 'hidden' => false], ['key' => 'waiting', 'hidden' => false], ['key' => 'project:'.($project = $this->projectIn($this->cities[0])->id), 'hidden' => false]]),
            'created_at' => now(), 'updated_at' => now()]);
        Livewire::test(MyDesk::class)->assertOk()->assertDontSeeHtml('data-key="tasks"')->assertSeeHtml('data-key="project:'.$project.'"');
    }

    public function test_only_own_saved_items_show_default_first_and_private_ones_of_others_never(): void
    {
        $me = $this->as('administrator');
        $other = WebAccount::where('username', 'role.financial')->firstOrFail();
        $save = fn (WebAccount $who, string $name, array $extra = []) => SavedView::create($extra + ['account_id' => $who->id, 'dataset' => 'projects', 'kind' => 'view', 'name' => $name,
            'spec' => ['filters' => [['field' => 'state', 'op' => 'in', 'values' => [(string) DB::table('project_states')->where('name_en', 'Waiting')->value('id')]]]],
            'columns' => null, 'is_shared' => false, 'is_default' => false]);
        $save($other, 'PRIVATE-OF-OTHER');
        $save($other, 'SHARED-OF-OTHER', ['is_shared' => true]);
        $save($me, 'ZZ mine plain');
        $save($me, 'AA mine default', ['is_default' => true]);
        $save($me, 'Mine report', ['kind' => 'report', 'spec' => ['rows' => ['field' => 'state'], 'columns' => null, 'measure' => ['type' => 'count', 'field' => null], 'filters' => []]]);
        foreach (range(1, 8) as $i) {
            $save($me, "Extra $i");
        }

        $cards = app(DeskSummary::class)->savedCards($me);
        $names = array_column($cards, 'name');
        $this->assertCount(DeskSummary::SAVED_LIMIT, $cards);
        $this->assertSame('AA mine default', $names[0]);
        $this->assertNotContains('PRIVATE-OF-OTHER', $names);
        $this->assertNotContains('SHARED-OF-OTHER', $names);

        $page = Livewire::test(MyDesk::class)->call('loadCards')->assertSee('AA mine default')->assertDontSee('PRIVATE-OF-OTHER')->assertDontSee('SHARED-OF-OTHER');
        $page->assertSeeHtml('data-desk-card=');

        // The view card shows its live count: projects waiting, in the admin's cities.
        $waiting = DB::table('project_state_history')->where('is_current', 1)->whereNull('deleted_at')->where('project_state_id', DB::table('project_states')->where('name_en', 'Waiting')->value('id'))->count();
        $card = collect($cards)->firstWhere('name', 'AA mine default');
        $this->assertSame($waiting, $card['count']);
        $this->assertStringContainsString('f%5Bstate%5D', $card['href']);

        // The report card ranks its rows (state counts) and links to the quick summary under Reports (X6.4).
        $report = collect($cards)->firstWhere('name', 'Mine report');
        $this->assertNotNull($report);
        $this->assertNotEmpty($report['rows']);
        $this->assertLessThanOrEqual(5, count($report['rows']));
        $this->assertStringContainsString('/analyze?', $report['href']);

        // The other account sees only what it owns.
        $this->as('financial');
        $this->assertContains('SHARED-OF-OTHER', array_column(app(DeskSummary::class)->savedCards($other), 'name'));
        $this->assertNotContains('AA mine default', array_column(app(DeskSummary::class)->savedCards($other), 'name'));
    }

    public function test_a_view_card_counts_only_the_cities_the_account_holds(): void
    {
        $me = $this->as('administrator');
        SavedView::create(['account_id' => $me->id, 'dataset' => 'projects', 'kind' => 'view', 'name' => 'All projects view', 'spec' => ['filters' => []], 'columns' => null, 'is_shared' => false, 'is_default' => false]);
        $total = app(DeskSummary::class)->savedCards($me)[0]['count'];
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->count(), $total);

        $this->onlyCity($me, $this->cities[0]);
        $one = app(DeskSummary::class)->savedCards($me)[0]['count'];
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->where('city_id', $this->cities[0])->count(), $one);
        $this->assertLessThan($total, $one);
    }

    public function test_guest_sees_no_work_or_notices_and_no_empty_block_for_saved_views(): void
    {
        $this->as('guest');
        $this->get('/ar')->assertOk()->assertDontSee('data-segment=', false)->assertDontSee(__('desk.seg.notices'))->assertDontSee(__('desk.seg.overdue'));
        Livewire::test(MyDesk::class)->assertDontSeeHtml('data-key=')->call('loadCards')->assertDontSeeHtml('data-desk-card=');
    }

    public function test_the_page_renders_in_arabic_and_english(): void
    {
        $this->as('administrator');
        $this->get('/ar')->assertOk()->assertSee('البرنامج اليوم')->assertSee('مطلوب منك')->assertSee('أين يلزم الانتباه')->assertSeeLivewire(MyDesk::class);
        $this->get('/en')->assertOk()->assertSee('The programme today')->assertSee('Asked of you')->assertSee('Where attention is needed');
        // No recently-opened list: recents never hold people or projects (owner decision, 20 Nov 2026).
        $this->get('/en')->assertDontSee('mp.recent.projects', false);
        $this->as('guest');
        $this->get('/en')->assertOk()->assertSee('Your work today')->assertDontSee('Asked of you');
    }
}
