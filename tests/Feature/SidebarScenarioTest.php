<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\FollowUp\MySteps;
use App\Support\Navigation;
use App\Support\NewMenu;
use App\Support\Sections;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** X17.1: the sidebar in groups and the "New" menu, for the ten roles. No role loses a page it had in the old menu, and no line leads to a refusal. */
class SidebarScenarioTest extends TestCase
{
    use RefreshDatabase;

    /** The lines of the menu before X17, per role. */
    private const BEFORE = [
        'administrator' => 'home reports requests quick_add people checklist strength map national_number loans purchases restored executive_files attachments kobo visits special_cases meetings meetings_report follow agenda plan legal_queue logistics_queue funding waivers complaints notifications papers accounts lookups audit',
        'financial' => 'home reports requests quick_add people strength map loans restored executive_files attachments follow agenda plan waivers notifications papers',
        'legal' => 'home reports requests quick_add people strength map loans purchases executive_files attachments follow agenda plan legal_queue notifications papers',
        'data-entry' => 'home reports requests quick_add people checklist strength map national_number purchases restored attachments kobo visits special_cases meetings meetings_report follow agenda plan complaints notifications papers lookups',
        'logistics' => 'home reports requests quick_add people strength map purchases restored follow agenda plan logistics_queue complaints notifications papers',
        'media' => 'home reports requests people strength map follow agenda plan notifications papers',
        'guest' => 'home reports requests people strength map papers',
        'national_viewer' => 'home reports requests quick_add people checklist strength map loans purchases restored executive_files attachments visits special_cases meetings meetings_report follow agenda plan notifications papers',
        'monitoring' => 'home reports requests quick_add strength map kobo visits special_cases meetings meetings_report follow agenda plan complaints notifications papers',
        'communication' => 'home reports requests strength map follow agenda plan notifications papers',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $role, array $revoke = []): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        if ($revoke !== []) {
            DB::table('account_city_capabilities')->where('account_id', $account->id)->whereIn('capability', $revoke)->update(['revoked_at' => now()]);
            $account = $account->fresh();
        }
        $this->actingAs($account);

        return $account;
    }

    /** @return array<string, list<string>> */
    private function lines(WebAccount $account): array
    {
        return array_map(fn (array $group) => array_column($group['items'], 'key'), Navigation::sidebar(Navigation::for($account)));
    }

    public function test_every_line_of_the_old_menu_has_its_place_in_the_new_frame_for_the_ten_roles(): void
    {
        foreach (self::BEFORE as $role => $keys) {
            $account = $this->as($role);
            $shown = array_merge(...array_values($this->lines($account)));
            $tabs = fn (string $section): array => array_column(Sections::tabs($section, $account), 'key');
            $lost = array_filter(explode(' ', $keys), fn (string $key) => ! match ($key) {
                'quick_add' => in_array('project', array_column(NewMenu::for($account), 'key'), true),
                'notifications' => str_contains($this->get('/ar/map')->assertOk()->getContent(), 'hc-bell'),
                'kobo' => in_array('visits', $shown, true) && in_array('kobo', $tabs('visits'), true),
                'visits' => in_array('visits', $shown, true) && in_array('schedule', $tabs('visits'), true),
                'meetings_report' => in_array('meetings', $shown, true) && in_array('statistics', $tabs('meetings'), true),
                default => in_array($key, $shown, true),
            });
            $this->assertSame([], array_values($lost), $role);
            $this->assertSame([], array_values(array_diff($shown, explode(' ', $keys))), $role.' gained a line');
        }
    }

    public function test_every_line_of_the_sidebar_and_of_the_new_menu_opens_for_the_ten_roles(): void
    {
        foreach (array_keys(self::BEFORE) as $role) {
            $account = $this->as($role);
            $links = array_merge(...array_values(array_map(fn (array $items) => array_column($items, 'url', 'key'), Navigation::for($account))));
            foreach (NewMenu::for($account) as $entry) {
                $links['new:'.$entry['key']] = strtok($entry['url'], '#');
            }
            foreach (array_unique($links) as $key => $url) {
                $this->actingAs($account);
                $this->followingRedirects()->get($url)->assertStatus(200, "$role $key $url");
            }
        }
    }

    public function test_the_daily_items_come_first_then_the_groups_in_the_owners_order(): void
    {
        $this->assertSame([
            'main' => ['home', 'follow', 'agenda', 'plan', 'reports'],
            'applications' => ['requests', 'people', 'checklist', 'strength', 'map', 'papers', 'attachments', 'national_number'],
            'finance' => ['loans', 'waivers', 'funding'],
            'legal' => ['legal_queue', 'executive_files'],
            'logistics' => ['logistics_queue', 'purchases', 'restored'],
            'field' => ['visits', 'special_cases', 'meetings', 'complaints'],
            'admin' => ['accounts', 'lookups', 'audit'],
        ], $this->lines($this->as('administrator')));
        $html = $this->get('/ar')->assertOk()->getContent();
        foreach (['اليوم', 'أجندة الفريق', 'الطلبات والعائلات', 'اللوجستية', 'القروض والأقساط', 'الملفات التنفيذية', 'افتح كل المجموعات'] as $words) {
            $this->assertStringContainsString($words, $html);
        }
        $this->get('/en')->assertOk()->assertSee('Requests &amp; families', false)->assertSee('Logistics')->assertSee('Open all groups')->assertSee('What do you want to add?');
    }

    public function test_which_groups_start_open(): void
    {
        $open = function (string $address): array {
            preg_match_all('~<div class="hc-nav-section is-open" data-nav-group="([a-z]+)"~', $this->get($address)->assertOk()->getContent(), $found);

            return $found[1];
        };
        $this->as('administrator');
        $this->assertSame(['applications'], $open('/ar/map'));
        $this->assertSame(['applications'], $open('/ar/plan')); // no group holds the page: the requests, for the account administrator
        $this->assertSame(['field'], $open('/ar/kobo'));
        $this->assertSame(['logistics'], $open('/ar/purchases'));
        // An account with few items sees them all.
        $legal = $this->as('legal');
        $this->assertLessThanOrEqual(Navigation::OPEN_ALL, count(array_merge(...array_values($this->lines($legal)))));
        $this->assertSame(['applications', 'finance', 'legal', 'logistics'], $open('/ar/plan'));
    }

    public function test_an_item_the_account_only_reads_says_so_and_still_opens(): void
    {
        $readonly = fn (WebAccount $account): array => collect(Navigation::for($account))->flatten(1)->where('hidden', false)->where('readonly', true)->pluck('key')->sort()->values()->all();
        $this->assertSame([], $readonly($this->as('administrator')));
        $this->assertSame(['checklist', 'executive_files', 'loans', 'meetings', 'people', 'purchases', 'restored', 'special_cases', 'visits'], $readonly($this->as('national_viewer')));
        $this->assertSame(['loans', 'people'], $readonly($this->as('legal')));
        $this->assertSame(['executive_files', 'people'], $readonly($this->as('financial')));
        $this->assertSame(1, preg_match('~href="[^"]+/ar/loans"[^>]*>.*?hc-nav-ro">عرض فقط<~s', (function () {
            $this->as('legal');

            return $this->get('/ar/loans')->assertOk()->getContent();
        })()));
        $this->as('legal');
        $this->get('/en/loans')->assertOk()->assertSee('View only');
    }

    public function test_the_right_item_is_current_on_record_pages_and_section_tabs(): void
    {
        $this->as('administrator');
        $project = (int) DB::table('projects')->whereNull('deleted_at')->value('id');
        foreach ([
            '/ar/projects/'.$project => 'requests', '/ar/explore?s=requests&ds=search_materials' => 'requests', '/ar/kobo' => 'visits', '/ar/visits/results' => 'visits',
            '/ar/explore?s=kobo&ds=search_kobo' => 'visits', '/ar/profession-meetings/report' => 'meetings', '/ar/purchases' => 'purchases', '/ar/applications/'.$project.'/purchases' => 'purchases',
            '/ar/applications/'.$project.'/finance' => 'loans', '/ar/applications/'.$project.'/executive-file' => 'executive_files', '/ar/applications/'.$project.'/special-cases' => 'special_cases',
            '/ar/applications/'.$project.'/visits' => 'visits', '/ar/projects/'.$project.'/strength' => 'strength', '/ar/ready/finance' => 'loans', '/ar/reports/documents' => 'reports', '/ar/admin/tasks' => 'accounts',
        ] as $address => $item) {
            preg_match_all('~<a class="hc-nav-link" href="[^"]*"\s+aria-current="page"[^>]*>.*?hc-nav-label">([^<]+)<~s', $this->get($address)->assertOk()->getContent(), $current);
            $this->assertSame([__('hc.nav_'.$item, [], 'ar')], $current[1], $address);
        }
    }

    public function test_the_meetings_statistics_are_a_tab_of_the_meetings(): void
    {
        $this->as('monitoring');
        $this->get('/ar/profession-meetings')->assertOk()->assertSee('data-section-tab="statistics"', false);
        $this->assertMatchesRegularExpression('~data-section-tab="statistics"\s+aria-current="page"~', $this->get('/ar/profession-meetings/report')->assertOk()->assertSee('data-section-tab="meetings"', false)->getContent());
    }

    public function test_the_new_menu_offers_each_role_its_own_work_first_and_nothing_it_may_not_do(): void
    {
        $keys = fn (string $role, array $revoke = []): array => array_column(NewMenu::for($this->as($role, $revoke)), 'key');
        $this->assertSame(['application', 'project', 'visit', 'payment', 'paper', 'visit_offline', 'executive', 'purchase', 'restored', 'special_case', 'complaint', 'meeting'], $keys('administrator'));
        $this->assertSame(['payment', 'paper', 'project', 'restored'], $keys('financial'));
        $this->assertSame(['paper', 'executive', 'project', 'purchase'], $keys('legal'));
        $this->assertSame(['purchase', 'restored', 'paper', 'project', 'complaint'], $keys('logistics'));
        $this->assertSame(['visit', 'visit_offline', 'complaint', 'meeting', 'project'], $keys('monitoring'));
        $entry = $keys('data-entry');
        $this->assertSame(['application', 'project', 'visit', 'paper'], array_slice($entry, 0, 4));
        $this->assertNotContains('payment', $entry);
        foreach (['guest', 'media', 'communication'] as $role) {
            $this->assertSame([], $keys($role), $role);
            $this->get('/ar/map')->assertOk()->assertDontSee('data-new-open', false)->assertDontSee('data-bottom="new"', false)->assertDontSee('id="hc-new"', false);
        }
        // The rule is the page's own, in one city: without people.manage the application form does not open and is not offered.
        $this->assertNotContains('application', $keys('data-entry', ['people.manage']));
        $this->get('/ar/applications/create')->assertForbidden();
        $this->assertNotContains('payment', $keys('financial', ['finance.manage']));
    }

    public function test_the_frame_holds_the_pins_the_bell_the_search_and_the_phone_bar(): void
    {
        $account = $this->as('administrator');
        $html = $this->get('/ar')->assertOk()->getContent();
        $this->assertStringContainsString('hcSidebar('.$account->id.')', $html);
        $this->assertSame(count(array_merge(...array_values($this->lines($account)))) - 5, substr_count($html, 'data-nav-key="'));
        $this->assertSame(1, substr_count($html, 'hc-cmdk-trigger'));
        $this->assertStringContainsString('hc-bell', $html);
        $this->assertSame(['home', 'follow', 'new', 'reports', 'more'], (function () use ($html) {
            preg_match_all('~data-bottom="([a-z]+)"~', $html, $slots);

            return $slots[1];
        })());
        // The number beside the follow-up item is drawn when it is given (it is wired in with the follow-up screen).
        $item = ['key' => 'follow', 'icon' => 'path', 'url' => '/x', 'current' => false, 'hidden' => false, 'readonly' => false, 'badge' => 7];
        $line = view('partials.nav-link', ['item' => $item, 'pin' => false])->render();
        $this->assertStringContainsString('aria-label="'.__('hc.badge_waiting', ['count' => 7]).'"', $line);
        $this->assertStringNotContainsString('hc-nav-badge', view('partials.nav-link', ['item' => ['badge' => null] + $item, 'pin' => false])->render());
    }

    public function test_the_number_beside_the_follow_up_is_the_last_known_one_and_the_menu_computes_nothing(): void
    {
        $account = $this->as('legal');
        $badge = fn () => collect(Navigation::for($account)['main'])->firstWhere('key', 'follow')['badge'];
        $this->assertNull($badge());
        app(MySteps::class)->remember($account, 4);
        $this->assertSame(4, $badge());
        $this->assertNull(collect(Navigation::for($this->as('financial'))['main'])->firstWhere('key', 'follow')['badge']);
    }

    public function test_an_account_without_notices_has_neither_the_old_line_nor_the_bell(): void
    {
        $this->as('guest');
        $this->get('/ar/map')->assertOk()->assertDontSee('hc-bell', false);
        $this->get('/ar/notifications')->assertForbidden();
    }
}
