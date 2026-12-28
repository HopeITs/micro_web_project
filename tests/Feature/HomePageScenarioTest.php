<?php

namespace Tests\Feature;

use App\Livewire\MyDesk;
use App\Models\WebAccount;
use App\Services\Desk\DeskSummary;
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X6.2 (approved 30 November 2026): the home page shows one alert for the most pressing thing, then what waits on the account with the
 * items themselves, kinds with nothing in one line, and three actions by role; the sidebar's groups are folded except the current one,
 * the developer's component page has no item, and a phone has a bottom bar. Numbers, permissions and cities are those of the desk before.
 */
class HomePageScenarioTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    private array $cities;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->cities = DB::table('cities')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function as(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function onlyCity(WebAccount $account, int $city): void
    {
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', '<>', $city)->update(['revoked_at' => now()]);
    }

    /** Puts the first projects of every city into the state, so the lists have something in them. */
    private function waiting(string $state, int $perCity = 2, int $skip = 0): void
    {
        $id = (int) DB::table('project_states')->where('name_en', $state)->value('id');
        foreach ($this->cities as $city) {
            $projects = DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')->orderBy('id')->skip($skip)->take($perCity)->pluck('id');
            DB::table('project_state_history')->whereIn('project_id', $projects)->where('is_current', true)->update(['project_state_id' => $id]);
        }
    }

    /** Makes one instalment unpaid and long overdue, and returns its project. */
    private function oldestInstallment(int $city): int
    {
        $row = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('projects as p', 'p.id', '=', 'l.project_id')
            ->where('p.city_id', $city)->whereNull('i.deleted_at')->whereNull('l.deleted_at')->whereNull('p.deleted_at')->orderBy('i.id')->first(['i.id', 'p.id as project_id']);
        DB::table('loan_installments')->where('id', $row->id)->update(['is_paid' => false, 'due_on' => '2001-02-03']);

        return (int) $row->project_id;
    }

    public function test_the_most_pressing_thing_is_the_alert_and_every_other_kind_appears_exactly_once(): void
    {
        $admin = $this->as('administrator');
        $this->waiting('Waiting');
        $project = $this->oldestInstallment($this->cities[0]);

        $desk = app(DeskSummary::class);
        $tiles = collect($desk->tiles($admin))->keyBy('key');
        $board = $desk->board($admin);

        $this->assertSame('installments', $board['alert']['key']);
        $this->assertSame($tiles['installments']['count'], $board['alert']['count']);
        $this->assertSame('2001-02-03', $board['alert']['first']['date']);
        $this->assertStringContainsString("/applications/{$project}/finance", $board['alert']['first']['href']);

        $this->assertSame('decisions', $board['featured']['key']);
        $this->assertCount(min(DeskSummary::ITEM_LIMIT, $tiles['decisions']['count']), $board['featured']['items']);
        $dates = array_column($board['featured']['items'], 'date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates, 'the longest waiting first');
        $this->assertNotSame('', $board['featured']['items'][0]['title']);

        $shown = array_merge([$board['alert']['key'], $board['featured']['key']], array_column($board['others'], 'key'), $board['zero']);
        $keys = $tiles->keys()->all();
        sort($shown);
        sort($keys);
        $this->assertSame($keys, $shown);
        foreach ($board['others'] as $tile) {
            $this->assertGreaterThan(0, $tile['count']);
        }
        foreach ($board['zero'] as $key) {
            $this->assertSame(0, $tiles[$key]['count']);
        }

        $page = $this->get('/ar')->assertOk()->assertSee('data-desk-alert="installments"', false)->assertSee(__('desk.open_first', [], 'ar'));
        foreach ($board['featured']['items'] as $item) {
            $page->assertSee($item['href'], false);
        }
        // No national number on the home page.
        $numbers = DB::table('people')->whereNotNull('national_number')->where('national_number', '<>', '')->limit(500)->pluck('national_number');
        foreach ($numbers as $number) {
            $page->assertDontSee((string) $number);
        }
        $this->get('/en')->assertOk()->assertSee('Oldest due date');
    }

    public function test_every_listed_kind_gives_items_that_open_their_project_inside_the_accounts_cities(): void
    {
        $admin = $this->as('administrator');
        $this->waiting('Waiting');
        $this->waiting('Accepted', 1, 5);
        $accepted = DB::table('project_state_history')->where('is_current', true)->where('project_state_id', DB::table('project_states')->where('name_en', 'Accepted')->value('id'))->pluck('project_id');
        DB::table('loans')->whereIn('project_id', $accepted)->update(['deleted_at' => now()]);
        foreach ($this->cities as $city) {
            $project = DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')->orderBy('id')->first();
            DB::table('web_notices')->insert(['city_id' => $city, 'account_id' => null, 'project_id' => $project->id, 'project_number' => $project->project_number, 'kind' => 'visit',
                'notice_date' => now()->toDateString(), 'title' => 'Visit caption', 'body' => 'Visit M1-O', 'seen' => false, 'retired_by_kobo' => false, 'created_at' => now()]);
            DB::table('executive_files')->insert(['city_id' => $city, 'project_id' => $project->id, 'current_on' => now()->subMonths(30)->toDateString(), 'months' => 12, 'created_at' => now(), 'updated_at' => now()]);
            $this->oldestInstallment($city);
        }

        $desk = app(DeskSummary::class);
        $this->onlyCity($admin, $this->cities[1]);
        $admin = $admin->fresh();
        foreach (['decisions', 'no_loan', 'installments', 'visits', 'executive'] as $key) {
            $items = $desk->items($admin, $key, 50);
            $this->assertNotEmpty($items, $key);
            foreach ($items as $item) {
                $this->assertSame($this->cities[1], (int) $item['row']->city_id, $key);
                $this->assertMatchesRegularExpression('~/(applications|projects)/'.$item['row']->project_id.'(/|$)~', $item['href'], $key);
                $this->assertNotNull($item['date'], $key);
            }
        }
        $this->assertSame([], $desk->items($admin, 'notices', 5));
        $guest = $this->as('guest');
        foreach (['decisions', 'no_loan', 'installments', 'visits', 'executive'] as $key) {
            $this->assertSame([], $desk->items($guest, $key, 5), $key);
        }
    }

    public function test_three_actions_by_role_and_a_calm_page_when_nothing_waits(): void
    {
        $actions = fn (string $role) => array_column(array_slice(app(DeskSummary::class)->quickActions($this->as($role)), 0, DeskSummary::HOME_ACTIONS), 'key');
        $this->assertSame(['new_application', 'record_visit', 'national_check'], $actions('administrator'));
        $this->assertSame('payments', $actions('financial')[0]);

        $this->as('administrator');
        $html = Livewire::test(MyDesk::class)->html();
        $this->assertSame(DeskSummary::HOME_ACTIONS, substr_count($html, 'data-action="'));

        $this->as('guest');
        Livewire::test(MyDesk::class)->assertSee(__('desk.waiting_none'))->assertDontSeeHtml('data-desk-alert=')->assertDontSeeHtml('data-desk-item=')
            ->call('loadCards')->assertDontSee(__('desk.views'));

        // A kind with nothing is named once in the quiet line.
        $this->as('data-entry');
        Livewire::test(MyDesk::class)->assertSeeHtml('data-desk-zero="notices"')->assertDontSeeHtml('data-desk-tile="notices"');
    }

    public function test_the_home_numbers_open_the_data_page_on_the_stage(): void
    {
        $this->as('administrator');
        $page = $this->get('/en')->assertOk()->assertSee('data-home-stage="on_hold"', false)->assertSee('data-reach="reached"', false);
        preg_match('~href="([^"]+)" data-home-stage="financed"~', $page->getContent(), $link);
        $this->assertNotEmpty($link);
        $this->followingRedirects()->get(html_entity_decode($link[1]))->assertOk()->assertSee('data-section-tab', false);
    }

    public function test_sidebar_groups_are_folded_except_the_current_one_and_the_phone_has_a_bottom_bar(): void
    {
        $admin = $this->as('administrator');
        $menu = Navigation::for($admin);
        $this->assertNotContains('design', collect($menu)->flatten(1)->pluck('key')->all());
        $this->assertSame(['home', 'follow', 'new', 'reports'], array_column(Navigation::bottomBar($menu, true), 'key'));
        // On the Reports pages (X6.4: the quick summary and the documents) their own slot is the current one, not the data slot.
        foreach (['/ar/reports/documents'] as $address) {
            preg_match_all('~data-bottom="([a-z_]+)"\s+aria-current="page"~', $this->get($address)->assertOk()->getContent(), $current);
            $this->assertSame(['reports'], $current[1], $address);
        }
        preg_match_all('~data-bottom="([a-z_]+)"\s+aria-current="page"~', $this->get('/ar/explore')->assertOk()->getContent(), $current);
        $this->assertSame([], $current[1]); // the data page left the menus: no slot of its own

        $html = $this->get('/ar/payments')->assertOk()->getContent();
        preg_match_all('~<div class="hc-nav-section( is-open)?" data-nav-group="([a-z]+)"~', $html, $groups, PREG_SET_ORDER);
        $this->assertNotEmpty($groups);
        foreach ($groups as $group) {
            $this->assertSame($group[2] === 'finance', $group[1] !== '', $group[2]);
        }
        $this->assertStringContainsString('class="hc-bottombar"', $html);
        $this->assertStringContainsString('data-bottom="new"', $html);
        $this->assertStringContainsString('data-bottom="more"', $html);
        $this->assertStringNotContainsString('/ar/design', $html);
        // The page itself stays for the account administrator.
        $this->get('/ar/design')->assertOk();

        $guest = $this->as('guest');
        $this->assertSame(['home', 'requests', 'reports'], array_column(Navigation::bottomBar(Navigation::for($guest)), 'key'));
        $this->get('/ar')->assertOk()->assertDontSee('data-bottom="new"', false)->assertDontSee('data-new-open', false);
    }
}
