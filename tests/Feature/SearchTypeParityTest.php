<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Models\WebAccount;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\Search\SearchModes;
use App\Services\Reports\Search\SearchService;
use App\Support\CityContext;
use App\Support\DataHub;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use App\Support\Datasets\SearchTypeDataset;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X4 W2b part 2: the desktop's search types as workspace sources. For every type offered here, the workspace holds exactly the rows of the
 * Search page's export, and every column both have shows the same value on the same row (the Search page works its cells out in PHP; the
 * workspace in SQL). Then: the sources are offered only where the type is, the list export keeps the type's export rule, and a pivot runs.
 */
class SearchTypeParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class); // the detail rows of every search type
        $this->varyLoans();
        DB::table('checklists')->update(['has_social_media_training' => true, 'social_media_trainer' => 'مدرب', 'social_media_training_place' => 'المركز',
            'social_media_training_date' => '2025-03-01', 'social_media_training_result' => 'جيد']);
    }

    /** Paid and unpaid instalments, a loan in dollars, one without a rate and a closed project, so every loan figure is exercised. */
    private function varyLoans(): void
    {
        $closed = DB::table('project_states')->where('name_en', 'Closed')->value('id');
        foreach (DB::table('loans')->orderBy('id')->get(['id', 'project_id']) as $i => $loan) {
            DB::table('loans')->where('id', $loan->id)->update(match ($i % 3) {
                0 => ['currency' => 'USD', 'amount' => 1500, 'returned_amount' => 1650, 'installment_amount' => 150, 'rate' => 110, 'exchange_rate' => 13000],
                1 => ['currency' => 'SYP', 'amount' => 20000000, 'returned_amount' => 22000000, 'installment_amount' => 0, 'exchange_rate' => null],
                default => ['currency' => 'SP', 'amount' => 9000000, 'returned_amount' => 9900000, 'installment_amount' => 900000, 'rate' => 110, 'exchange_rate' => 12500],
            });
            $n = 0;
            foreach (DB::table('loan_installments')->where('loan_id', $loan->id)->orderBy('id')->pluck('id') as $id) {
                DB::table('loan_installments')->where('id', $id)->update(['is_paid' => $n < $i % 4, 'due_on' => now()->subMonths(6 - $n)->toDateString(),
                    'received_on' => $n < $i % 4 ? now()->subMonths(6 - $n)->toDateString() : null]);
                $n++;
            }
            if ($i % 5 === 4 && $closed !== null) {
                DB::table('project_state_history')->where('project_id', $loan->project_id)->where('is_current', true)->update(['project_state_id' => $closed]);
            }
        }
    }

    private function admin(): WebAccount
    {
        $admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->actingAs($admin);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        return $admin;
    }

    private static function norm(mixed $value): string
    {
        $text = trim((string) $value);
        if (preg_match('/^-?[\d,]+(\.\d+)?$/', $text) === 1) {
            $text = str_replace(',', '', $text); // the workspace groups thousands, the Search page does not
        }
        if ($text !== '' && is_numeric($text)) {
            return rtrim(rtrim(number_format((float) $text, 2, '.', ''), '0'), '.');
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $text) === 1 ? substr($text, 0, 10) : $text;
    }

    /** @return list<SearchTypeDataset> */
    private function sources(WebAccount $admin): array
    {
        return array_values(array_filter(DatasetRegistry::readableBy($admin), fn ($d) => $d instanceof SearchTypeDataset && ! in_array($d->key(), ['search_kobo', 'search_strength'], true)));
    }

    public function test_every_search_type_source_has_the_search_page_rows_and_values(): void
    {
        $admin = $this->admin();
        $sources = $this->sources($admin);
        $this->assertCount(22, $sources, 'all 22 search types');
        $this->assertSame(SearchModes::keys(), array_map(fn ($d) => $d->mode(), $sources), 'in the Search page order');
        $cities = DB::table('cities')->pluck('id')->all();

        foreach ($sources as $dataset) {
            $mode = $dataset->searchMode();
            [, $rows] = app(SearchService::class)->export($admin, $mode->key(), []);
            $keys = ['city', ...$mode->columns()];
            $fields = $dataset->columns();
            $common = array_values(array_filter($keys, fn ($k) => isset($fields[$k])));
            $this->assertContains($mode->columns()[0], $common, $mode->key().': the lead column (project, person or meeting)');
            $this->assertGreaterThan(3, count($common), $mode->key().': the type\'s columns are fields');

            $expected = [];
            foreach ($rows as $cells) {
                $named = array_combine($keys, $cells);
                // A loan without a rate: the Search page writes 0, the workspace leaves it empty (so "is empty" finds it).
                $named['exchange_rate'] ??= null;
                $named['exchange_rate'] === '0' && $named['exchange_rate'] = '';
                $expected[] = implode(' | ', array_map(fn ($k) => self::norm($named[$k]), $common));
            }
            $query = $dataset->selectColumns($dataset->query()->whereIn($dataset->cityColumn(), $cities), $common)->toBase();
            $actual = [];
            foreach ($query->get() as $row) {
                $actual[] = implode(' | ', array_map(fn ($k) => self::norm($fields[$k]->cell($row)['text']), $common));
            }
            $this->assertNotSame([], $expected, $mode->key().' has rows in the invented data');
            sort($expected);
            sort($actual);
            $missing = array_values(array_diff($expected, $actual));
            $extra = array_values(array_diff($actual, $expected));
            $this->assertSame([[], []], [array_slice($missing, 0, 2), array_slice($extra, 0, 2)], $mode->key().': '.implode(', ', $common));
            $this->assertSame($expected, $actual, $mode->key());

            // every visible name is translated, and the count tile and the pivot agree with the rows
            foreach ($fields as $field) {
                $this->assertNotSame($field->label, $field->label(), $mode->key().'.'.$field->key);
            }
            $this->assertSame(count($expected), (int) $dataset->query()->whereIn($dataset->cityColumn(), $cities)->toBase()->count());
            $pivot = app(ReportQuery::class)->run($admin, $dataset, new ReportSpec('city', null, null, null, 'count', null, new QuerySpec))->pivot();
            $this->assertEquals(count($expected), $pivot['grand'], $mode->key().' pivot by city');
        }
    }

    public function test_the_sources_follow_the_search_page_rights_and_export_rule(): void
    {
        $this->admin();
        $damascus = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $entry = WebAccount::where('username', 'role.data-entry')->firstOrFail();
        $types = fn (WebAccount $a) => array_map(fn ($d) => $d->mode(), $this->sources($a));
        $search = fn (WebAccount $a) => array_keys(app(SearchService::class)->available($a));
        // offered exactly where the Search page offers the type
        foreach (['role.administrator', 'role.data-entry', 'role.finance', 'role.guest'] as $username) {
            $account = WebAccount::where('username', $username)->first();
            if ($account !== null) {
                $this->assertSame([], array_diff($types($account), $search($account)), $username);
            }
        }

        // loans need the finance export as well (the Search page's rule): data entry may read but not download them
        $this->actingAs($entry);
        app(CityContext::class)->restrictTo([$damascus]);
        $loans = DatasetRegistry::find('search_loans');
        $this->assertSame(['reports.export', 'finance.export'], $loans->exportCapabilities());

        $this->admin();
        $page = Livewire::test(ExplorePage::class)->set('source', 'search_special_cases')->call('setShow', 'list')
            ->assertSee(__('search.columns.case_type'))->assertSee(__('data.more_sources'));
        $this->assertTrue($page->instance()->canExportTable());
        $page->call('exportTable', 'csv')->assertRedirectContains('/data/list-export/');
        $token = basename(parse_url($page->effects['redirect'], PHP_URL_PATH));
        $file = $this->get(route('data.list-export', ['locale' => 'ar', 'token' => $token]));
        $file->assertOk();
        $lines = array_values(array_filter(preg_split('/\r\n|\n/', preg_replace('/^\xEF\xBB\xBF/', '', $file->streamedContent()))));
        $this->assertCount(DB::table('special_cases')->whereNull('deleted_at')->count() + 1, $lines, 'a heading and every case');
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'reports.exported')->where('decision_locator', 'like', '%workspace:search_special_cases%')->count());
        $this->get(route('data.list-export', ['locale' => 'ar', 'token' => $token]))->assertNotFound(); // single use
        $this->assertNull(Cache::get('workspace-list-export:'.$token));
        $admin = WebAccount::where('username', 'role.administrator')->first();
        $this->assertTrue(DataHub::allows($admin, 'data'));
        $this->assertContains('reports', array_column(DataHub::tabs($admin), 'key'));
    }
}
