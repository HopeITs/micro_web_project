<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\KoboIndex;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\AccountProvisioner;
use App\Services\Reports\WorkspaceListExport;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\QuerySpec;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X7 T12d scenarios: the Kobo forms are one more source of the general search ("Data"), listed only for accounts that may open the Kobo
 * screen and only for their cities, with the screen's rows and columns, usable as filters and in the Excel export, and no national number
 * or mobile field.
 */
class KoboSearchSourceScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'search_kobo';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();

        return $this->actAs($account);
    }

    private function actAs(WebAccount $account): WebAccount
    {
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(app(AccountAccess::class)->cities($account)->pluck('id'));

        return $account;
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    /** @return list<list<string>> */
    private function csv(string $token): array
    {
        $body = $this->get(route('data.list-export', ['locale' => 'en', 'token' => $token]))->assertOk()->streamedContent();
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body);

        return array_map('str_getcsv', array_values(array_filter(preg_split('/\r?\n/', $body))));
    }

    private function token(WebAccount $account, array $filters = [], string $format = 'csv'): string
    {
        return app(WorkspaceListExport::class)->issue($account, ['dataset' => self::KEY, 'format' => $format, 'spec' => ['filters' => $filters],
            'columns' => ['date', 'form', 'number', 'status', 'city'], 'search' => '']);
    }

    public function test_the_source_is_listed_for_accounts_that_may_open_the_kobo_screen_and_not_for_the_others(): void
    {
        foreach (['role.administrator', 'role.monitoring'] as $username) {
            $account = $this->as($username);
            $this->assertArrayHasKey(self::KEY, DatasetRegistry::readableBy($account), $username);
            $this->assertSame(['visits.manage'], DatasetRegistry::find(self::KEY)->viewCapabilities());
            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                $html = $this->get(route('explore.index', ['locale' => $locale]))->assertOk()->assertDontSee('data.source_', false)->getContent();
                $this->assertStringContainsString('<option value="'.self::KEY.'"', $html, "{$username} {$locale}");
                $this->assertStringContainsString(__('data.source_label.search_kobo'), $html);
                $this->assertNotSame('', DatasetRegistry::find(self::KEY)->description(), $locale);
            }
        }
        app()->setLocale('en');
        foreach (['role.financial', 'role.legal', 'role.guest', 'role.media'] as $username) {
            $account = $this->as($username);
            $this->assertArrayNotHasKey(self::KEY, DatasetRegistry::readableBy($account), $username);
            $response = $this->get(route('explore.index', ['locale' => 'en']));
            $response->status() === 200 && $this->assertStringNotContainsString('<option value="'.self::KEY.'"', $response->getContent(), $username);
            $this->assertFalse(app(WorkspaceListExport::class)->allowed($account, DatasetRegistry::find(self::KEY)), $username);
            $this->get(route('data.list-export', ['locale' => 'en', 'token' => $this->token($account)]))->assertForbidden();
        }
    }

    public function test_it_shows_the_rows_the_kobo_screen_lists_and_a_one_city_account_sees_only_its_city(): void
    {
        $this->as('role.administrator');
        $dataset = DatasetRegistry::find(self::KEY);
        $all = DB::table('kobo_submissions')->whereNull('deleted_at')->count();
        $this->assertGreaterThan(0, $all);
        $this->assertSame($all, $dataset->query()->toBase()->count());
        $this->assertSame($all, Livewire::test(KoboIndex::class)->viewData('submissions')->total());

        $account = app(AccountProvisioner::class)->createPlain('only.hms.kobo', 'only.hms.kobo@hcsyria.org', Hash::make('password'), 'test:kobo-search');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        app(AccessRoles::class)->assign($account->fresh(), $this->city('HMS'), 'monitoring', 'test:kobo-search');
        $account = $this->actAs($account->fresh());
        $hms = DB::table('kobo_submissions')->where('city_id', $this->city('HMS'))->whereNull('deleted_at')->count();
        $this->assertLessThan($all, $hms);
        $this->assertSame($hms, DatasetRegistry::find(self::KEY)->query()->toBase()->count());
        $rows = $this->csv($this->token($account));
        $this->assertCount($hms + 1, $rows);
        $header = array_shift($rows);
        $city = array_search(__('search.columns.city'), $header, true);
        $this->assertNotFalse($city);
        $this->assertCount(1, array_unique(array_column($rows, $city)), 'one city only');
        $this->assertStringNotContainsString('DAM-', implode(' ', array_column($rows, array_search(__('hc.number'), $header, true))));
    }

    public function test_a_filter_narrows_the_rows_and_the_export_holds_exactly_them(): void
    {
        $account = $this->as('role.administrator');
        $dataset = DatasetRegistry::find(self::KEY);
        $errors = DB::table('kobo_submissions')->whereNull('deleted_at')->where('sync_status', 'local_error')->where('is_deleted_in_kobo', false)->count();
        $this->assertGreaterThan(0, $errors);
        $spec = QuerySpec::fromArray(['filters' => [['field' => 'status', 'op' => 'in', 'values' => ['error']]]])->validate($dataset);
        $this->assertSame($errors, $spec->apply($dataset->query(), $dataset, [], false)->toBase()->count());
        $page = Livewire::test(KoboIndex::class)->set('statuses', ['error']);
        $this->assertSame($errors, $page->viewData('submissions')->total());

        $rows = $this->csv($this->token($account, [['field' => 'status', 'op' => 'in', 'values' => ['error']]]));
        $this->assertCount($errors + 1, $rows);
        $status = array_search(__('kobo.status'), $rows[0], true);
        foreach (array_slice($rows, 1) as $row) {
            $this->assertSame(__('kobo.statuses.error'), $row[$status]);
        }

        // The type filter and the form filter hold too.
        $opening = DB::table('kobo_submissions as s')->join('kobo_forms as f', fn ($j) => $j->on('f.form_uid', '=', 's.form_uid')->on('f.city_id', '=', 's.city_id'))
            ->whereNull('s.deleted_at')->where('f.visit_type', 'opening')->count();
        $byType = QuerySpec::fromArray(['filters' => [['field' => 'visit_type', 'op' => 'in', 'values' => ['opening']]]])->validate($dataset);
        $this->assertSame($opening, $byType->apply($dataset->query(), $dataset, [], false)->toBase()->count());
    }

    public function test_the_source_opens_in_the_workspace_with_the_screens_columns_and_no_contact_fields(): void
    {
        $this->as('role.monitoring');
        $dataset = DatasetRegistry::find(self::KEY);
        $this->assertSame(['date', 'form', 'number', 'beneficiary', 'stage', 'visitors', 'status', 'city'], $dataset->defaultColumns());
        foreach ($dataset->fields() as $field) {
            $this->assertFalse($field->contact, $field->key);
            $this->assertDoesNotMatchRegularExpression('/national|mobile/i', $field->key.$field->sql);
        }
        $page = Livewire::withQueryParams(['ds' => self::KEY])->test(ExplorePage::class)->assertSet('source', self::KEY);
        $this->assertSame($dataset->query()->toBase()->count(), $page->viewData('rowsPage')->total());
        $this->assertTrue($page->instance()->canExportTable() || ! app(AccountAccess::class)->citiesWithAll(auth()->user(), ['visits.manage', 'reports.export'])->isNotEmpty());
    }
}
