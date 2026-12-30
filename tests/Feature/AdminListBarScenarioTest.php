<?php

namespace Tests\Feature;

use App\Livewire\AdminAccountsList;
use App\Livewire\AdminAuditDesktopList;
use App\Livewire\AdminAuditList;
use App\Livewire\PaperLibraryList;
use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** X7 T10d scenarios: the administration lists (accounts, audit log, desktop history, papers) on the shared list bar with live multi-choice filters. */
class AdminListBarScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Cache::forget('audit.desktop_tables');
    }

    private function as(string $username): void
    {
        $this->actingAs(WebAccount::where('username', $username)->firstOrFail());
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    /** The address the list's Excel button redirected to, as a CSV request. */
    private function csvOf($test): string
    {
        $url = $test->effects['redirect'] ?? null;
        $this->assertIsString($url);

        return $this->get(preg_replace('/format=xlsx/', 'format=csv', $url))->assertOk()->streamedContent();
    }

    public function test_accounts_tabs_count_and_filters_are_live_and_multi_choice(): void
    {
        $this->as('super.admin');
        DB::table('web_accounts')->where('username', 'role.guest')->update(['disabled_at' => now('UTC')]);
        $total = DB::table('web_accounts')->count();

        $list = Livewire::test(AdminAccountsList::class)->assertSeeHtml('data-tab="active"')->assertSeeHtml('data-tab="disabled"')->assertSee('role.guest');
        $html = $list->html();
        $this->assertMatchesRegularExpression('/data-tab="disabled"[^>]*>.*?<b>1<\/b>/s', $html);
        $this->assertMatchesRegularExpression('/data-tab="all"[^>]*>.*?<b>'.$total.'<\/b>/s', $html);

        $list->call('selectTab', 'disabled')->assertSee('role.guest')->assertDontSee('role.financial');
        $list->call('selectTab', 'disabled')->assertSee('role.financial');
        $list->call('togglePick', 'role', 'financial')->assertSee('role.financial')->assertDontSee('role.data-entry');
        $list->call('togglePick', 'role', 'data-entry')->assertSee('role.financial')->assertSee('role.data-entry');
        $list->call('togglePick', 'role', 'not-a-role')->assertSet('roles', ['financial', 'data-entry']);
        $list->call('clearFilters')->assertSet('roles', [])->assertSee('role.guest');
        $list->set('search', 'legal')->assertSee('role.legal')->assertDontSee('role.media');
    }

    public function test_accounts_old_addresses_still_filter_and_a_non_administrator_is_refused(): void
    {
        $this->as('super.admin');
        $this->get('/ar/admin/accounts?role=financial&status=active&sort=username&dir=desc')->assertOk()->assertSee('role.financial')->assertDontSee('role.guest')->assertSee('aria-sort="descending"', false);
        $this->get('/ar/admin/accounts?city='.$this->city('DAM'))->assertOk();

        $this->as('role.financial');
        $this->get('/ar/admin/accounts')->assertForbidden();
        Livewire::test(AdminAccountsList::class)->assertStatus(403);
    }

    public function test_accounts_excel_exports_only_what_the_list_shows(): void
    {
        $this->as('super.admin');
        $csv = $this->csvOf(Livewire::test(AdminAccountsList::class)->call('togglePick', 'role', 'financial')->call('exportTable', 'xlsx'));
        $this->assertStringContainsString('role.financial', $csv);
        $this->assertStringNotContainsString('role.guest', $csv);
        $this->assertStringNotContainsString('$2y$', $csv);
        $this->assertStringNotContainsString('$argon', $csv);
        $this->assertStringNotContainsStringIgnoringCase('password', $csv);
        $this->assertStringNotContainsStringIgnoringCase('national', $csv);
        $this->assertCount(6, str_getcsv(strtok($csv, "\n")));

        $this->as('role.financial');
        $this->get('/ar/admin/accounts/export?format=csv')->assertForbidden();
    }

    public function test_audit_tabs_by_kind_with_counts_and_multi_choice_filters(): void
    {
        $dam = $this->city('DAM');
        $trail = app(AccountAuditTrail::class);
        $trail->record((int) WebAccount::where('username', 'role.data-entry')->value('id'), 'people.updated', 'succeeded', $dam, null, 'person_entity', (int) DB::table('people')->where('city_id', $dam)->value('id'));
        $trail->record((int) WebAccount::where('username', 'role.financial')->value('id'), 'people.list', 'succeeded', $dam);
        $trail->record((int) WebAccount::where('username', 'role.guest')->value('id'), 'access.denied', 'denied', $dam);
        $this->as('super.admin');

        $list = Livewire::test(AdminAuditList::class);
        foreach (['change', 'view', 'security', 'denied'] as $kind) {
            $list->assertSeeHtml('data-tab="'.$kind.'"');
        }
        $this->assertMatchesRegularExpression('/data-tab="denied"[^>]*>.*?<b>1<\/b>/s', $list->html());
        $list->call('selectTab', 'denied')->assertSee('role.guest')->assertDontSee('role.financial');
        $list->call('selectTab', 'denied')->call('togglePick', 'kind', 'change')->call('togglePick', 'kind', 'view')
            ->assertSee('role.data-entry')->assertSee('role.financial')->assertDontSee('role.guest');
        $list->call('togglePick', 'area', 'people')->assertSee('role.data-entry');
        $list->set('from', '2999-99-99')->assertSet('from', '2999-99-99'); // a nonsense date is ignored, not a crash
        $list->set('from', '')->call('clearFilters')->assertSet('kinds', [])->assertSee('role.guest');
        $this->get('/ar/admin/audit?kind=denied')->assertOk()->assertSee('role.guest')->assertDontSee('role.financial');
    }

    public function test_audit_export_follows_the_filters_and_a_non_administrator_is_refused(): void
    {
        $dam = $this->city('DAM');
        $trail = app(AccountAuditTrail::class);
        $trail->record((int) WebAccount::where('username', 'role.financial')->value('id'), 'people.list', 'succeeded', $dam);
        $trail->record((int) WebAccount::where('username', 'role.guest')->value('id'), 'access.denied', 'denied', $dam);
        $this->as('super.admin');

        $csv = $this->csvOf(Livewire::test(AdminAuditList::class)->call('selectTab', 'denied')->call('exportTable', 'xlsx'));
        $this->assertStringContainsString('role.guest', $csv);
        $this->assertStringNotContainsString('role.financial', $csv);

        $this->as('role.financial');
        $this->get('/ar/admin/audit')->assertForbidden();
        $this->get('/ar/admin/audit/desktop')->assertForbidden();
        Livewire::test(AdminAuditList::class)->assertStatus(403);
    }

    public function test_desktop_history_filters_by_several_screens_and_exports_them(): void
    {
        $dam = $this->city('DAM');
        foreach ([[1, 'Insert payment', 'Payments'], [2, 'Update person', 'Person'], [3, 'Delete image', 'Image'], [4, 'Loose line', null]] as [$legacy, $text, $table]) {
            DB::table('desktop_activity_log')->insert(['city_id' => $dam, 'legacy_id' => $legacy, 'log_type' => $text, 'on_table' => $table, 'user_name' => 'Simon', 'logged_at' => '2026-11-20 10:00:00', 'seen' => false]);
        }
        Cache::forget('audit.desktop_tables');
        $this->as('super.admin');

        $list = Livewire::test(AdminAuditDesktopList::class)->assertSee('Insert payment')->assertSee('Delete image');
        $list->call('togglePick', 'table', 'Payments')->call('togglePick', 'table', '-')->assertSee('Insert payment')->assertSee('Loose line')->assertDontSee('Update person');
        $list->call('removeFilter', 'table')->set('user', 'nobody')->assertDontSee('Insert payment');
        $list->set('user', '')->set('search', 'image')->assertSee('Delete image')->assertDontSee('Insert payment');
        $csv = $this->csvOf($list->set('search', '')->call('togglePick', 'table', 'Person')->call('exportTable', 'xlsx'));
        $this->assertStringContainsString('Update person', $csv);
        $this->assertStringNotContainsString('Insert payment', $csv);
        $this->get('/ar/admin/audit/desktop?table=Image')->assertOk()->assertSee('Delete image')->assertDontSee('Insert payment');
    }

    public function test_papers_tabs_by_kind_and_multi_choice_versions(): void
    {
        $this->as('super.admin');
        $list = Livewire::test(PaperLibraryList::class)->assertSeeHtml('data-tab="all"')->assertDontSeeHtml('data-export="xlsx"');
        $this->assertStringContainsString('data-tab="legal"', $list->html());
        $all = substr_count($list->html(), 'class="paper-id"');
        $list->call('selectTab', 'legal');
        $this->assertLessThan($all, substr_count($list->html(), 'class="paper-id"'));
        $list->call('selectTab', 'legal')->call('togglePick', 'variant', 'non_syrian')->call('togglePick', 'variant', 'syrian')->assertSet('variants', ['non_syrian', 'syrian']);
        $list->call('clearFilters')->assertSet('groups', []);
        $this->get('/en/papers?variant=non_syrian')->assertOk()->assertSee('Non-Syrian');
    }

    /** X7 T11b: «اسأل» on the administration lists reads the search box with the local plain ask. */
    public function test_ask_in_words_sets_filters_tabs_and_keeps_the_leftover_words(): void
    {
        $this->as('super.admin');
        $note = __('hc.list_bar.ask_understood');

        $list = Livewire::test(AdminAccountsList::class)->assertSeeHtml('data-ask="search"')
            ->set('search', __('admin.disabled').' legal')->call('askSearch');
        $list->assertSet('statuses', ['disabled'])->assertSet('search', 'legal')->assertSee($note);
        $list->call('clearFilters')->set('search', __('admin.bundles.financial'))->call('askSearch')->assertSet('roles', ['financial'])->assertSet('search', '');
        $list->call('clearFilters')->set('search', 'zzzqx')->call('askSearch')->assertSet('roles', [])->assertSet('statuses', [])->assertSet('search', 'zzzqx')->assertSee(__('hc.list_bar.ask_nothing'));
        $list->set('search', 'x')->assertDontSee(__('hc.list_bar.ask_nothing')); // typing drops the note

        Livewire::test(AdminAuditList::class)->assertSeeHtml('data-ask="search"')
            ->set('search', __('audit.kinds.denied'))->call('askSearch')->assertSet('kinds', ['denied'])->assertSet('search', '');
        Livewire::test(AdminAuditDesktopList::class)->assertSeeHtml('data-ask="search"')
            ->set('search', __('audit.no_table'))->call('askSearch')->assertSet('tables', ['-']);
        Livewire::test(PaperLibraryList::class)->assertSeeHtml('data-ask="search"')
            ->set('search', __('papers.groups.legal'))->call('askSearch')->assertSet('groups', ['legal'])->assertSet('search', '');
    }

    /** X17.6: the three lists take the shared list look, and the account page reads as text until something is changed. */
    public function test_approved_look_lists_and_the_account_record_page(): void
    {
        $this->as('super.admin');
        foreach ([AdminAccountsList::class, AdminAuditList::class, AdminAuditDesktopList::class] as $list) {
            Livewire::test($list)->assertSeeHtml('data-list-plain')->assertSeeHtml('hc-l-table');
        }
        // The column filter is taken off from its column menu.
        Livewire::test(AdminAccountsList::class)->call('togglePick', 'role', 'financial')->call('setColumnFilter', 'role', '')->assertSet('roles', []);

        $other = (int) WebAccount::where('username', 'role.financial')->value('id');
        $html = $this->get("/ar/admin/accounts/{$other}")->assertOk()->assertSee(__('admin.roles_perms'))->assertSee(__('admin.cap.finance.view'))->getContent();
        $this->assertStringContainsString('class="adm-edit"', $html);
        $this->assertStringNotContainsString('class="adm-edit" open', $html);
        foreach (['/name', '/email', '/role', '/capabilities', '/role/revoke', '/disable'] as $action) {
            $this->assertStringContainsString("/admin/accounts/{$other}{$action}\"", $html);
        }
        $this->assertStringContainsString('onsubmit="return confirm(', $html);

        // A refused save opens its editor and says why at the field.
        $this->from("/ar/admin/accounts/{$other}")->followingRedirects()->post("/ar/admin/accounts/{$other}/email", ['email' => 'x@example.com'])
            ->assertSee('id="email-error"', false)->assertSee(__('admin.errors.email'));

        // Its own page is read only: no form changes grants or state.
        $self = (int) WebAccount::where('username', 'super.admin')->value('id');
        $own = $this->get("/ar/admin/accounts/{$self}")->assertOk()->getContent();
        foreach (['/role', '/capabilities', '/disable', '/email'] as $action) {
            $this->assertStringNotContainsString("/admin/accounts/{$self}{$action}\"", $own);
        }
    }
}
