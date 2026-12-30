<?php

namespace Tests\Feature;

use App\Livewire\AdminAccountsList;
use App\Livewire\AdminAuditDesktopList;
use App\Livewire\AdminAuditList;
use App\Livewire\AttachmentsIndex;
use App\Livewire\ChecklistList;
use App\Livewire\ComplaintsPage;
use App\Livewire\ExecutiveFilesList;
use App\Livewire\FamiliesIndex;
use App\Livewire\FundingPage;
use App\Livewire\KoboIndex;
use App\Livewire\NotificationList;
use App\Livewire\ProfessionMeetingList;
use App\Livewire\SpecialCaseList;
use App\Livewire\StrengthList;
use App\Livewire\VisitorStatistics;
use App\Livewire\VisitResults;
use App\Livewire\VisitSchedule;
use App\Models\WebAccount;
use App\Support\CityContext;
use App\Support\TableTools\PickedRows;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

/** X17.7 (owner, 30 Dec 2026): every table can be ticked, and what is offered for the ticked rows works on those rows only. */
class PickedRowsScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        $this->actingAs(WebAccount::where('username', 'role.administrator')->firstOrFail());
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    private function rowsOf(string $url): int
    {
        $response = $this->get($url)->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'pick');
        file_put_contents($file, $response->streamedContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file) === true);
        $rows = preg_match_all('/<row[ >]/', (string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        unlink($file);

        return (int) $rows;
    }

    /** One of each kind of row the seeders leave out. */
    private function moreRows(): void
    {
        $me = (int) auth()->id();
        $city = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $donor = (int) DB::table('donors')->value('id');
        foreach (DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')->orderBy('id')->limit(3)->get() as $project) {
            DB::table('executive_files')->insert(['city_id' => $city, 'project_id' => $project->id, 'file_number' => 'EF-'.$project->id, 'begin_on' => '2026-01-01', 'current_on' => '2026-01-01', 'months' => 60,
                'impound_type' => 'Land', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('project_strength_assessments')->insert(['profession_type' => 'specialized', 'experience' => 'strong', 'market_demand' => 'actual', 'currency' => 'USD', 'annual_rent' => '1200',
                'setup_cost' => '3000', 'monthly_operating' => '200', 'monthly_salaries' => '100', 'monthly_revenue' => '1000', 'place_status' => 'rent', 'dedication' => 'full', 'employment' => 'one',
                'marketing' => 'simple', 'license' => 'have_or_no_need', 'competition' => 'medium', 'debt' => 'no_need', 'debt_amount' => '0', 'city_id' => $city, 'project_id' => $project->id,
                'lock_version' => 1, 'rules_version' => (string) config('strength.rules_version'), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('web_notices')->insert(['city_id' => $city, 'project_id' => $project->id, 'project_number' => $project->project_number, 'account_id' => null, 'kind' => 'visit', 'notice_date' => now()->addDays(3)->toDateString(),
                'title' => 'الزيارة الأولى', 'body' => 'x', 'seen' => 0, 'created_at' => now()]);
        }
        foreach ([1, 2, 3] as $n) {
            DB::table('complaints')->insert(['city_id' => $city, 'body' => 'نص '.$n, 'received_on' => '2026-01-0'.$n, 'status' => 'new', 'created_by_account_id' => $me, 'created_at' => now()]);
            DB::table('funding_tranches')->insert(['city_id' => $city, 'donor_id' => $donor, 'tranche_number' => 'T'.$n, 'amount' => 100, 'currency' => 'USD', 'created_at' => now()]);
            DB::table('web_notices')->insert(['city_id' => $city, 'account_id' => $me, 'kind' => 'message', 'notice_date' => '2026-01-0'.$n, 'title' => 't'.$n, 'body' => 'x', 'seen' => 0, 'created_at' => now()]);
            DB::table('desktop_activity_log')->insert(['city_id' => $city, 'legacy_id' => $n, 'logged_at' => now(), 'log_type' => 'x', 'on_table' => 'project', 'user_name' => 'u']);
        }
    }

    public function test_the_excel_of_ticked_rows_holds_those_rows_only_on_every_list(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // many files in one minute
        $this->moreRows();
        $lists = [AdminAccountsList::class => [], AdminAuditList::class => [], AdminAuditDesktopList::class => [], AttachmentsIndex::class => [], ChecklistList::class => [], ComplaintsPage::class => [], ExecutiveFilesList::class => [],
            FamiliesIndex::class => [], FundingPage::class => [], KoboIndex::class => ['tab' => 'results', 'mode' => 'answers'], NotificationList::class => [], ProfessionMeetingList::class => [],
            SpecialCaseList::class => [], StrengthList::class => [], VisitResults::class => ['view' => 'answers'], VisitSchedule::class => [], VisitorStatistics::class => ['from' => '2015-01-01', 'to' => '2030-01-01']];
        $empty = [];
        foreach ($lists as $list => $state) {
            $page = Livewire::test($list);
            foreach ($state as $property => $value) {
                $page->set($property, $value);
            }
            $html = $page->html();
            preg_match('/data-total="(\d+)"/', $html, $total);
            preg_match_all('/data-row="([0-9-]+)"/', $html, $ids);
            if ((int) $total[1] < 2) {
                $empty[] = class_basename($list);

                continue;
            }
            $this->assertStringContainsString('data-pick-shown', $html, $list);
            $this->assertStringContainsString('data-picked-action="excel"', $html, $list);
            $this->assertSame(count($ids[1]), preg_match_all('/data-pick[ >]/', $html), $list);

            if ($list === AdminAuditList::class) { // every export is written there: the list grows under the test
                $page->set('picked', [$ids[1][0]])->call('exportTable', 'xlsx');
                $this->assertSame(2, $this->rowsOf($page->effects['redirect']), $list);

                continue;
            }
            $page->call('exportTable', 'xlsx');
            $whole = $this->rowsOf($page->effects['redirect']);
            $page->set('picked', [$ids[1][0]])->call('exportTable', 'xlsx');
            $this->assertSame($whole - (int) $total[1] + 1, $this->rowsOf($page->effects['redirect']), $list.': one row');
            $page->set('pickedAll', true)->call('exportTable', 'xlsx');
            $this->assertSame($whole - 1, $this->rowsOf($page->effects['redirect']), $list.': all but one');
        }
        $this->assertSame([], $empty, 'lists without rows to tick');
    }

    public function test_ticks_are_dropped_when_the_conditions_change(): void
    {
        $page = Livewire::test(AdminAccountsList::class);
        $page->set('picked', ['1'])->assertSet('picked', ['1'])->call('sortTo', '-username')->assertSet('picked', ['1'], 'the order is not a condition');
        $page->set('search', 'role')->assertSet('picked', [])->assertSet('pickedAll', false);
    }

    public function test_an_account_that_may_not_export_gets_no_tick_boxes(): void
    {
        DB::table('account_city_capabilities')->where('account_id', auth()->id())->where('capability', 'reports.export')->update(['revoked_at' => now()]);
        $this->moreRows();
        Livewire::test(ComplaintsPage::class)->assertDontSeeHtml('data-pick-shown')->assertDontSeeHtml('data-export="list"');
    }

    public function test_a_pick_that_cannot_be_read_gives_nothing_and_never_the_whole_list(): void
    {
        $count = fn (mixed $picked) => PickedRows::narrow(DB::table('cities'), 'id', ['picked' => $picked])->count();
        $all = DB::table('cities')->count();
        $this->assertSame($all, PickedRows::narrow(DB::table('cities'), 'id', [])->count());
        $this->assertSame(0, $count('x'));
        $this->assertSame(0, $count(['ids' => ["1' or 1=1"], 'all' => true]));
        $this->assertSame(0, $count(['ids' => range(1, 500), 'all' => false]));
        $this->assertSame(1, $count(['ids' => [(string) DB::table('cities')->value('id')], 'all' => false]));
        $this->assertSame($all, $count(['ids' => [], 'all' => true]));
    }

    public function test_seen_marks_the_ticked_notices_only(): void
    {
        $this->moreRows();
        $ids = DB::table('web_notices')->where('account_id', auth()->id())->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        Livewire::test(NotificationList::class)->call('markSeen')->set('picked', [$ids[0]])->call('markSeen')->assertSet('picked', []);
        $this->assertSame([(int) $ids[0]], DB::table('web_notices')->where('seen', 1)->pluck('id')->map(fn ($id) => (int) $id)->all());
    }
}
