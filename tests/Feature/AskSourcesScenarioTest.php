<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\Ask\AskService;
use App\Services\Ask\LocalQueryParser;
use App\Services\Ask\ParseResult;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\QuerySpec;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The typed question on every data source, not only the four main ones: filters come from each source's own registry. */
class AskSourcesScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    private function city(string $code): string
    {
        return (string) DB::table('cities')->where('code', $code)->value('id');
    }

    private function parse(string $key, string $question, ?array $cities = null): ParseResult
    {
        $cities ??= DB::table('cities')->pluck('id')->all();

        return app(LocalQueryParser::class)->parse($key, $question, app()->getLocale(), $cities, CarbonImmutable::parse('2026-12-21'));
    }

    /** @return array<string, array{0: string, 1: list<mixed>}> */
    private function filters(ParseResult $result): array
    {
        $out = [];
        foreach ($result->filters as $f) {
            $out[$f['field']] = [$f['op'], $f['values']];
        }

        return $out;
    }

    public function test_loans_by_city_lateness_and_year(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.administrator')->firstOrFail()); // paid, left and overdue need finance.manage (X17)
        $result = $this->parse('search_loans', 'قروض حلب ودمشق المتأخرة من 2024');
        $f = $this->filters($result);
        $this->assertEqualsCanonicalizing([$this->city('ALP'), $this->city('DAM')], $f['city'][1]);
        $this->assertSame(['gt', [0]], $f['months_late']);
        $this->assertSame(['between', ['2024-01-01', null]], $f['loan_date']);
        $this->assertSame([], $result->unknown);

        app()->setLocale('en');
        $f = $this->filters($this->parse('search_loans', 'remaining more than 500 USD'));
        $this->assertSame(['gt', [500]], $f['remaining']);
        $this->assertSame(['in', ['USD']], $f['currency']);

        $this->assertSame(['rows' => 'city', 'columns' => null, 'measure' => 'sum:remaining'], $this->parse('search_loans', 'مجموع المتبقي حسب المدينة')->report);
    }

    public function test_from_a_year_is_open_ended_on_the_main_sources(): void
    {
        $date = fn (string $key, string $question) => $this->filters($this->parse($key, $question))[$key === 'people' ? 'registered' : 'request_date'] ?? null;

        $this->assertSame(['between', ['2024-01-01', null]], $date('projects', 'مشاريع من 2024'));
        $this->assertSame(['between', ['2024-01-01', null]], $date('projects', 'مشاريع من عام 2024'));
        $this->assertSame(['between', ['2023-01-01', null]], $date('people', 'registered since 2023'));
        $this->assertSame(['between', ['2023-01-01', '2025-12-31']], $date('projects', 'مشاريع من 2023 إلى 2025'));
        $this->assertSame(['between', ['2024-01-01', '2024-12-31']], $date('projects', 'مشاريع سنة 2024'));
    }

    public function test_follow_up_visits(): void
    {
        $result = $this->parse('search_me_visits', 'زيارات المتابعة في حمص 2025 للسيارات الزيارة الأولى');
        $f = $this->filters($result);
        $this->assertSame([$this->city('HMS')], $f['city'][1]);
        $this->assertSame(['between', ['2025-01-01', '2025-12-31']], $f['visit_date']);
        $this->assertSame(['in', ['v']], $f['visit_kind']);
        $this->assertSame(['in', ['1']], $f['visit_number']);
        $this->assertSame([], $result->unknown);
    }

    public function test_detail_rows_by_value_name_and_negated_yes_no(): void
    {
        $f = $this->filters($this->parse('search_illness', 'إعاقة جزئية إناث بدون مساعدة طبية'));
        $this->assertSame(['in', ['female']], $f['sex']);
        $this->assertSame('in', $f['illness'][0]);
        $this->assertSame(['not_in', ['1']], $f['medical_aid']);

        $result = $this->parse('search_losses', 'خسائر مركبة 2015 زرافة');
        $this->assertSame(['contains', ['2015']], $this->filters($result)['year']);
        $this->assertArrayHasKey('loss_type', $this->filters($result));
        $this->assertSame(['زرافة'], $result->unknown);
    }

    public function test_every_source_gives_only_valid_filters_and_never_a_contact_number(): void
    {
        foreach (DatasetRegistry::keys() as $key) {
            $result = $this->parse($key, 'حلب 2024 أكثر من 5 متأخرة إناث الرقم الوطني 01020304050 موبايل 0944123456', [(int) $this->city('ALP')]);
            $dataset = DatasetRegistry::find($key);
            $spec = new QuerySpec($result->filters);
            $this->assertSame([], $spec->errors($dataset), $key);
            $this->assertSame([], array_intersect(array_column($result->filters, 'field'), ['national_number', 'mobile']), $key);
            $spec->apply($dataset->query(), $dataset)->count();
        }
    }

    public function test_a_city_outside_the_account_is_not_filtered_on(): void
    {
        $account = app(AccountProvisioner::class)->createPlain('dam.ask', 'dam.ask@hcsyria.org', Hash::make('a-long-test-password'), 'test:ask');
        app(AccessRoles::class)->assign($account->fresh(), (int) $this->city('DAM'), 'administrator', 'test:ask');
        $this->actingAs($account = WebAccount::findOrFail($account->id));
        app(CityContext::class)->restrictTo(collect([(int) $this->city('DAM')]));

        $result = app(AskService::class)->parse($account, 'search_loans', 'قروض حلب المتأخرة');

        $this->assertArrayNotHasKey('city', $this->filters($result));
        $this->assertContains('حلب', $result->unknown);
    }
}
