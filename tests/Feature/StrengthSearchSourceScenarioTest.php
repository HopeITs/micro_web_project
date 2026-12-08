<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountProvisioner;
use App\Services\Reports\AllDataExport;
use App\Services\Reports\WorkspaceListExport;
use App\Services\Strength\StrengthListQuery;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\QuerySpec;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * X9.5: the strength assessments are a source of the data page: listed where the account may see projects, the rows and the computed
 * score, status and profit of the Strength scores list, usable in the list's Excel and in "All data", and no national number or mobile.
 */
class StrengthSearchSourceScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'search_strength';

    private const NATIONAL = '99887766554';

    private const MOBILE = '0999123456';

    private const COLUMNS = ['number', 'beneficiary', 'city', 'score', 'status', 'profit', 'currency', 'monthly_revenue', 'experience'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('en');
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function actAs(WebAccount $account): WebAccount
    {
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(app(AccountAccess::class)->cities($account)->pluck('id'));

        return $account;
    }

    private function accountWith(string $username, array $grants): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, null, Hash::make('password'), 'test:strength-source');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'email' => $username.'@hcsyria.org']);
        foreach ($grants as $city => $capabilities) {
            foreach ($capabilities as $capability) {
                app(AccountProvisioner::class)->grant($account, $this->city($city), $capability, 'test:strength-source');
            }
        }

        return $this->actAs($account->fresh());
    }

    private function projectIn(int $city, int $skip = 0): object
    {
        return DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id')->whereNull('a.deleted_at'))
            ->orderBy('id')->skip($skip)->firstOrFail();
    }

    private function assess(object $project, array $over = []): void
    {
        DB::table('project_strength_assessments')->insert($over + [
            'profession_type' => 'specialized', 'experience' => 'strong', 'market_demand' => 'actual', 'currency' => 'USD', 'exchange_rate' => null,
            'annual_rent' => '1200', 'setup_cost' => '3000', 'monthly_operating' => '200', 'monthly_salaries' => '100', 'monthly_revenue' => '1000',
            'place_status' => 'rent', 'dedication' => 'full', 'employment' => 'one', 'marketing' => 'simple', 'license' => 'have_or_no_need',
            'competition' => 'medium', 'debt' => 'no_need', 'debt_amount' => '0',
            'city_id' => $project->city_id, 'project_id' => $project->id, 'lock_version' => 1, 'rules_version' => (string) config('strength.rules_version'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A strong and a losing assessment in DAM, one in SYP in DAM and one in another city. @return array<string, object> */
    private function sample(): array
    {
        $dam = $this->city('DAM');
        $other = (int) DB::table('cities')->where('id', '!=', $dam)->orderBy('id')->value('id');
        $p = ['strong' => $this->projectIn($dam, 0), 'risk' => $this->projectIn($dam, 1), 'syp' => $this->projectIn($dam, 2), 'other' => $this->projectIn($other, 0)];
        $this->assess($p['strong']);
        $this->assess($p['risk'], ['monthly_revenue' => '100', 'monthly_operating' => '900', 'dedication' => 'none', 'experience' => 'none']);
        $this->assess($p['syp'], ['currency' => 'SYP', 'exchange_rate' => '13000', 'monthly_revenue' => '13000000', 'annual_rent' => '12000000',
            'setup_cost' => '39000000', 'monthly_operating' => '2600000', 'monthly_salaries' => '1300000']);
        $this->assess($p['other']);
        foreach ($p as $project) {
            $person = DB::table('project_applicants')->where('project_id', $project->id)->whereNull('deleted_at')->value('person_id');
            DB::table('people')->where('id', $person)->update(['national_number' => self::NATIONAL, 'mobile' => self::MOBILE]);
        }

        return $p;
    }

    /** @return array<int, array{score: ?float, status: ?string, profit: ?float}> project id => what the Strength scores list shows */
    private function listed(WebAccount $account): array
    {
        $list = app(StrengthListQuery::class);

        return $list->all($list->cityIds($account), '')->mapWithKeys(fn ($r) => [(int) $r->project_id => ['score' => $r->score, 'status' => $r->status,
            'profit' => $r->profit === null ? null : round((float) $r->profit, 2)]])->all();
    }

    private function token(WebAccount $account, string $format, array $filters = []): string
    {
        return app(WorkspaceListExport::class)->issue($account, ['dataset' => self::KEY, 'format' => $format, 'spec' => ['filters' => $filters],
            'columns' => self::COLUMNS, 'search' => '']);
    }

    /** @return list<list<mixed>> */
    private function xlsx(string $body): array
    {
        $path = tempnam(sys_get_temp_dir(), 'strength').'.xlsx';
        file_put_contents($path, $body);
        $this->beforeApplicationDestroyed(fn () => File::delete($path));
        $reader = new Reader;
        $reader->open($path);
        $out = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $out[] = $row->toArray();
            }
            break;
        }
        $reader->close();

        return $out;
    }

    public function test_the_source_is_listed_where_the_account_may_see_projects_and_not_elsewhere(): void
    {
        $this->accountWith('qa.strength.view', ['DAM' => ['projects.view']]);
        $this->assertArrayHasKey(self::KEY, DatasetRegistry::readableBy(auth()->user()));
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $html = $this->get(route('explore.index', ['locale' => $locale]))->assertOk()->assertDontSee('data.source_', false)->getContent();
            $this->assertStringContainsString('<option value="'.self::KEY.'"', $html, $locale);
            $this->assertStringContainsString(e(__('data.source_label.search_strength')), $html, $locale);
            $this->assertNotSame('', DatasetRegistry::find(self::KEY)->description(), $locale);
            foreach (DatasetRegistry::find(self::KEY)->columns() as $field) {
                $this->assertStringNotContainsString('strength.', $field->label(), "{$locale} {$field->key}");
            }
        }
        app()->setLocale('en');

        $this->accountWith('qa.strength.none', ['DAM' => ['people.view']]);
        $this->assertArrayNotHasKey(self::KEY, DatasetRegistry::readableBy(auth()->user()));
    }

    public function test_the_rows_and_the_computed_cells_match_the_strength_list_for_the_permitted_cities(): void
    {
        $p = $this->sample();
        $account = $this->accountWith('qa.strength.dam', ['DAM' => ['projects.view']]);
        $expected = $this->listed($account);
        $this->assertCount(3, $expected);
        $this->assertSame('rejected', $expected[(int) $p['risk']->id]['status']);

        $page = Livewire::test(ExplorePage::class)->set('source', self::KEY)->call('setColumns', self::COLUMNS);
        $rows = $page->viewData('rowsPage');
        $this->assertSame(3, $rows->total());
        $html = $page->html();
        $this->assertStringNotContainsString(self::NATIONAL, $html);
        $this->assertStringNotContainsString(self::MOBILE, $html);
        $this->assertStringContainsString(route('strength.show', ['locale' => 'en', 'project' => $p['strong']->id]), $html);

        $dataset = DatasetRegistry::find(self::KEY);
        $query = $dataset->selectColumns($dataset->query()->whereIn($dataset->cityColumn(), [$this->city('DAM')]), [...self::COLUMNS, 'number']);
        foreach ($query->addSelect('project_strength_assessments.project_id as pid')->toBase()->get() as $row) {
            $want = $expected[(int) $row->pid];
            $this->assertSame($want['score'] === null ? null : (string) ($want['score'] + 0), $dataset->field('score')->cell($row)['export']);
            $this->assertSame(__('strength.status.'.$want['status']), $dataset->field('status')->cell($row)['text']);
            $this->assertSame((string) ($want['profit'] + 0), $dataset->field('profit')->cell($row)['export']);
        }
        foreach ($dataset->fields() as $field) {
            $this->assertNotContains($field->sql, ['bp.national_number', 'bp.mobile'], $field->key);
        }
    }

    public function test_a_stored_answer_filters_and_the_excel_holds_exactly_those_rows_with_numbers(): void
    {
        $p = $this->sample();
        $account = $this->accountWith('qa.strength.export', ['DAM' => ['projects.view', 'reports.export']]);
        $this->assertTrue(app(WorkspaceListExport::class)->allowed($account, DatasetRegistry::find(self::KEY)));
        $expected = $this->listed($account);

        $dataset = DatasetRegistry::find(self::KEY);
        $spec = QuerySpec::fromArray(['filters' => [['field' => 'experience', 'op' => 'in', 'values' => ['strong']]]])->validate($dataset);
        $this->assertSame(2, $spec->apply($dataset->query(), $dataset, [], false)->toBase()->count());

        $body = $this->get(route('data.list-export', ['locale' => 'en', 'token' => $this->token($account, 'xlsx')]))->assertOk()->streamedContent();
        $rows = $this->xlsx($body);
        $header = array_shift($rows);
        $this->assertSame(array_map(fn ($c) => $dataset->field($c)->label(), self::COLUMNS), $header);
        $this->assertCount(3, $rows);
        $col = array_flip(self::COLUMNS);
        $scores = array_map(fn ($r) => $r[$col['score']], $rows);
        foreach ($scores as $score) {
            $this->assertTrue(is_int($score) || is_float($score), 'the score is a number in Excel');
        }
        $this->assertEqualsCanonicalizing(array_values(array_map(fn ($e) => (float) $e['score'], $expected)), array_map('floatval', $scores));
        $this->assertEqualsCanonicalizing(array_values(array_map(fn ($e) => (float) $e['profit'], $expected)), array_map(fn ($r) => (float) $r[$col['profit']], $rows));
        $this->assertContains(__('strength.status.rejected'), array_column($rows, $col['status']));
        $this->assertContains('SYP', array_column($rows, $col['currency']));
        $this->assertStringNotContainsString(self::NATIONAL, json_encode($rows));
        $this->assertStringNotContainsString(self::MOBILE, json_encode($rows));
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'reports.exported')->where('decision_locator', 'like', 'workspace:'.self::KEY.'%')->exists());

        $filtered = $this->get(route('data.list-export', ['locale' => 'en', 'token' => $this->token($account, 'csv',
            [['field' => 'experience', 'op' => 'in', 'values' => ['strong']]])]))->assertOk()->streamedContent();
        $this->assertCount(3, array_filter(preg_split('/\r?\n/', $filtered)), 'heading and two rows');

        // Without reports.export: listed, but no file.
        $viewer = $this->accountWith('qa.strength.noexport', ['DAM' => ['projects.view']]);
        $this->assertFalse(app(WorkspaceListExport::class)->allowed($viewer, DatasetRegistry::find(self::KEY)));
        $this->get(route('data.list-export', ['locale' => 'en', 'token' => $this->token($viewer, 'xlsx')]))->assertForbidden();
    }

    public function test_all_data_puts_the_source_on_a_sheet_of_its_own(): void
    {
        $this->sample();
        $account = $this->accountWith('qa.strength.all', ['DAM' => ['projects.view', 'reports.export']]);
        $exporter = app(AllDataExport::class);
        $token = $exporter->start($account, [self::KEY => self::COLUMNS, 'projects' => ['number']], [], 'xlsx');
        for ($i = 0; $i < 100 && $exporter->step($account, $token, 0)['status'] !== 'ready'; $i++);
        $body = $this->get(route('data.all', ['locale' => 'en', 'token' => $token]))->assertOk()->streamedContent();

        $path = tempnam(sys_get_temp_dir(), 'all').'.xlsx';
        file_put_contents($path, $body);
        $this->beforeApplicationDestroyed(fn () => File::delete($path));
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[$sheet->getName()] = iterator_count($sheet->getRowIterator());
        }
        $reader->close();
        $name = mb_substr(__('data.source_label.search_strength'), 0, 31);
        $this->assertArrayHasKey($name, $sheets);
        $this->assertSame(4, $sheets[$name], 'heading and the three DAM assessments');
    }
}
