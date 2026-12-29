<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\Desk\Today;
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The home page (X6.2, X17.1.4): what waits on the account with the items themselves, in its own cities; the sidebar's groups are folded
 * except the current one, the developer's component page has no item, and a phone has a bottom bar.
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

    public function test_what_waits_longest_comes_first_and_no_national_number_is_on_the_page(): void
    {
        $admin = $this->as('administrator');
        $this->waiting('Waiting');
        $project = $this->oldestInstallment($this->cities[0]);

        $segments = array_column(app(Today::class)->build($admin)['segments'], null, 'key');
        $this->assertCount(Today::MANAGER_ROWS, $segments['decisions']['rows']);
        $dates = DB::table('projects')->whereIn('id', array_column($segments['decisions']['rows'], 'project'))->pluck('request_date', 'id');
        $shown = array_map(fn ($row) => $dates[$row['project']], $segments['decisions']['rows']);
        $sorted = $shown;
        sort($sorted);
        $this->assertSame($sorted, $shown, 'the longest waiting first');
        $this->assertGreaterThan(0, $segments['overdue']['count']);

        $page = $this->get('/ar')->assertOk()->assertSee('data-segment="overdue"', false);
        foreach ($segments['decisions']['rows'] as $row) {
            $this->assertNotSame('', $row['name']);
            $page->assertSee($row['href'], false);
        }
        $financial = array_column(app(Today::class)->build($this->as('financial'))['segments'], null, 'key');
        $this->assertGreaterThan(0, $financial['overdue']['count']);
        $this->assertTrue(DB::table('projects')->where('id', $project)->exists());
        $numbers = DB::table('people')->whereNotNull('national_number')->where('national_number', '<>', '')->limit(500)->pluck('national_number');
        $mobiles = DB::table('people')->whereNotNull('mobile')->where('mobile', '<>', '')->limit(500)->pluck('mobile');
        foreach ($numbers->merge($mobiles) as $number) {
            $page->assertDontSee((string) $number);
        }
    }

    public function test_every_listed_kind_gives_rows_that_open_their_project_inside_the_accounts_cities(): void
    {
        $admin = $this->as('administrator');
        $this->waiting('Waiting');
        $this->waiting('Accepted', 1, 5);
        $accepted = DB::table('project_state_history')->where('is_current', true)->where('project_state_id', DB::table('project_states')->where('name_en', 'Accepted')->value('id'))->pluck('project_id');
        DB::table('loans')->whereIn('project_id', $accepted)->update(['deleted_at' => now()]);
        foreach ($this->cities as $city) {
            $project = DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')->orderBy('id')->first();
            DB::table('web_notices')->insert(['city_id' => $city, 'account_id' => null, 'project_id' => $project->id, 'project_number' => $project->project_number, 'kind' => 'visit',
                'notice_date' => now()->subDay()->toDateString(), 'title' => 'Visit caption', 'body' => 'Visit M1-O', 'seen' => false, 'retired_by_kobo' => false, 'created_at' => now()]);
            DB::table('executive_files')->insert(['city_id' => $city, 'project_id' => $project->id, 'current_on' => now()->subMonths(30)->toDateString(), 'months' => 12, 'created_at' => now(), 'updated_at' => now()]);
            $this->oldestInstallment($city);
        }

        $this->onlyCity($admin, $this->cities[1]);
        $segments = array_column(app(Today::class)->build($admin->fresh())['segments'], null, 'key');
        foreach (['decisions', 'no_loan', 'overdue', 'missed', 'executive_expired'] as $key) {
            $this->assertNotEmpty($segments[$key]['rows'], $key);
            foreach ($segments[$key]['rows'] as $row) {
                $this->assertSame($this->cities[1], (int) DB::table('projects')->where('id', $row['project'])->value('city_id'), $key);
                $this->assertMatchesRegularExpression('~/(applications|projects)/'.$row['project'].'(/|#|$)~', $row['href'], $key);
                $this->assertNotSame('', $row['when'], $key);
            }
        }
        $this->assertSame([], app(Today::class)->build($this->as('guest'))['segments']);
    }

    public function test_the_home_numbers_open_the_data_page(): void
    {
        $this->as('administrator');
        $page = $this->get('/en')->assertOk();
        preg_match('~data-figure="funded">\s*<a href="([^"]+)"~', $page->getContent(), $link);
        $this->assertNotEmpty($link);
        $this->followingRedirects()->get(html_entity_decode($link[1]))->assertOk()->assertSee('data-reach="reached"', false);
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
