<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Models\WebAccount;
use App\Services\Ask\LocalQueryParser;
use App\Services\Ask\ParseResult;
use App\Services\Desk\Today;
use App\Services\Reports\StatisticsService;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\QuerySpec;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X17.2.1 (owner, 28 December 2026): "funded" means every project that received money, whatever its state now, counted by the year of
 * funding, in questions, lists, statistics and the home page. "State funded only" is the state Financed alone.
 */
class FundedMeaningScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        DB::table('donors')->insert(['name_ar' => 'منظمة الأمل', 'name_en' => 'Hope Organization', 'sort_order' => 90, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(WebAccount::where('username', 'role.administrator')->firstOrFail());
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    /** @return list<string> */
    private function states(array $names): array
    {
        return DB::table('project_states')->whereIn('name_en', $names)->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
    }

    private function city(string $code): string
    {
        return (string) DB::table('cities')->where('code', $code)->value('id');
    }

    private function parse(string $question, string $dataset = 'projects'): ParseResult
    {
        $r = (new LocalQueryParser)->parse($dataset, $question, app()->getLocale(), DB::table('cities')->pluck('id')->map(fn ($id) => (int) $id)->all(), CarbonImmutable::parse('2026-12-28'));
        QuerySpec::fromArray($r->spec())->validate(DatasetRegistry::find($dataset));

        return $r;
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    private function filters(string $question, string $dataset = 'projects'): array
    {
        $out = [];
        foreach ($this->parse($question, $dataset)->filters as $f) {
            $values = array_map('strval', $f['values']);
            $f['op'] === 'between' || sort($values);
            $out[$f['field']] = [$f['op'], $values];
        }
        ksort($out);

        return $out;
    }

    public function test_funded_is_every_funded_project_in_both_languages(): void
    {
        foreach (['المشاريع الممولة', 'مشاريع ممولة', 'المشاريع الممولين', 'funded projects', 'financed projects', 'projects that are funded'] as $q) {
            $this->assertSame(['funded' => ['in', ['funded']]], $this->filters($q), $q);
            $this->assertSame([], $this->parse($q)->unknown, $q);
        }
        $this->assertSame(['city' => ['in', [$this->city('ALP')]], 'funded' => ['in', ['funded']]], $this->filters('المشاريع الممولة في حلب'));
        $this->assertSame(['city' => ['in', [$this->city('DAM')]], 'funded' => ['in', ['funded']]], $this->filters('funded projects in Damascus'));
        $this->assertSame(['funded' => ['not_in', ['funded']]], $this->filters('المشاريع غير الممولة'));
    }

    public function test_a_period_beside_funded_is_the_period_of_the_funding(): void
    {
        foreach (['المشاريع الممولة في 2024', 'المشاريع الممولة سنة 2024', 'funded projects in 2024'] as $q) {
            $this->assertSame(['fund_date' => ['between', ['2024-01-01', '2024-12-31']], 'funded' => ['in', ['funded']]], $this->filters($q), $q);
        }
        $this->assertArrayHasKey('request_date', $this->filters('مشاريع في 2024'), 'without the word the period stays the request date');
        $this->assertArrayHasKey('request_date', $this->filters('المشاريع المرفوضة في 2024'));
        $this->assertArrayHasKey('request_date', $this->filters('المشاريع حالة ممول في 2024'), 'the state alone says nothing about the year of funding');
    }

    public function test_the_word_state_beside_it_is_the_state_alone(): void
    {
        foreach (['حالة ممول فقط', 'المشاريع حالتها ممول', 'الحالة ممول', 'مشاريع حالة ممول', 'state funded only', 'projects with state funded', 'status is funded', 'funded state'] as $q) {
            $this->assertSame($this->states(['Financed']), $this->filters($q)['state'][1] ?? null, $q);
            $this->assertArrayNotHasKey('funded', $this->filters($q), $q);
            $this->assertSame([], $this->parse($q)->unknown, $q);
        }
    }

    public function test_beside_another_state_and_in_a_source_with_only_a_state_it_is_the_four_states(): void
    {
        $this->assertSame(['state' => ['in', $this->states([...StatisticsService::FUNDED, 'Rejected'])]], $this->filters('المشاريع الممولة والمرفوضة'));
        $this->assertSame(['state' => ['in', $this->states([...StatisticsService::FUNDED, 'Rejected'])]], $this->filters('rejected or funded projects'));
        $this->assertSame(['state' => ['in', $this->states(StatisticsService::FUNDED)]], $this->filters('المشاريع الممولة', 'search_loans'));
        $this->assertSame(['state' => ['in', $this->states(['Financed'])]], $this->filters('حالة ممول فقط', 'search_loans'));
    }

    public function test_funded_by_a_donor_is_unchanged(): void
    {
        $donor = (string) DB::table('donors')->where('name_en', 'Hope Organization')->value('id');
        foreach (['المشاريع الممولة من منظمة الأمل', 'projects funded by Hope Organization'] as $q) {
            $this->assertSame(['donor' => ['in', [$donor]]], $this->filters($q), $q);
        }
    }

    public function test_the_list_the_statistics_and_the_home_page_count_the_same_projects(): void
    {
        $admin = auth()->user();
        // A project of this year that was funded and then finished belongs to the count.
        $loan = DB::table('loans as l')->join('projects as p', 'p.id', '=', 'l.project_id')->whereNull('l.deleted_at')->whereNull('p.deleted_at')->orderBy('l.id')->first(['l.id', 'l.project_id']);
        DB::table('loans')->where('project_id', $loan->project_id)->update(['taken_on' => now()->startOfYear()->toDateString()]);
        DB::table('project_state_history')->where('project_id', $loan->project_id)->where('is_current', true)->update(['project_state_id' => $this->states(['Finished'])[0]]);
        $direct = fn () => DB::table('projects as p')->join('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->whereNull('p.deleted_at')->whereIn('h.project_state_id', $this->states(StatisticsService::FUNDED));

        $ask = fn (string $q) => Livewire::test(ExplorePage::class)->set('search', $q)->call('askSearch')->viewData('rowsPage')->total();
        $this->assertGreaterThan(0, $direct()->count());
        $this->assertSame($direct()->count(), $ask('المشاريع الممولة'));
        $this->assertSame($direct()->count(), app(StatisticsService::class)->summary($admin, [])['funded']);
        $this->assertSame($direct()->where('h.project_state_id', $this->states(['Financed'])[0])->count(), $ask('حالة ممول فقط'));

        $figure = collect(app(Today::class)->build($admin)['figures'] ?? [])->firstWhere('key', 'funded');
        $this->assertNotNull($figure);
        $this->assertSame((int) preg_replace('/\D/', '', $figure['value']), $ask('المشاريع الممولة في '.now()->year));
        $this->assertGreaterThan(0, (int) $figure['value']);
    }

    public function test_the_words_of_the_notice_exist_in_both_languages(): void
    {
        foreach (['funded_explain', 'funded_state_only', 'funded_all', 'got_it'] as $key) {
            foreach (['ar', 'en'] as $locale) {
                $this->assertNotSame('smart.'.$key, trans('smart.'.$key, [], $locale));
            }
        }
    }
}
