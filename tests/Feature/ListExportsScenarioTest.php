<?php

namespace Tests\Feature;

use App\Livewire\ChecklistList;
use App\Livewire\LoansList;
use App\Livewire\PaymentSchedule;
use App\Livewire\ProfessionMeetingList;
use App\Livewire\SpecialCaseList;
use App\Models\WebAccount;
use App\Services\Finance\PaymentScheduleService;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X7 T9a (owner, 4 Dec 2026): every converted list exports ALL the rows its search, tab, cities and drawer filters match (not only the page),
 * as one Excel button; and the payment schedule's year and month are multi-select filters of the drawer (old ?year= / ?month= links map).
 */
class ListExportsScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        return $account;
    }

    /** Follows the list's export redirect and returns [headings, rows] of the CSV (the file stays a CSV so the test can read it). */
    private function file($page, ?string $url = null): array
    {
        $url ??= $page->effects['redirect'] ?? null;
        $this->assertNotNull($url, 'the export redirected to the file');
        $body = $this->get($url)->assertOk()->streamedContent();
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, ltrim($body, "\u{FEFF}"));
        rewind($stream);
        $lines = [];
        while (($line = fgetcsv($stream, escape: '')) !== false) {
            $line !== [null] && $lines[] = $line;
        }

        return [$lines[0] ?? [], array_slice($lines, 1)];
    }

    /** The first column of every row the list holds under its filters (all pages), as the file writes it. */
    private function listedFirstColumn($list): array
    {
        $list->set('perPage', 100);
        $field = $list->viewData('table')['columns'][0]['field'];
        $values = [];
        do {
            foreach ($list->viewData('rows')->items() as $row) {
                $values[] = (string) $field->cell($row)['export'];
            }
            $more = $list->viewData('rows')->hasMorePages();
            $more && $list->call('nextPage');
        } while ($more);
        sort($values);

        return $values;
    }

    private function column(array $rows, int $index = 0): array
    {
        $values = array_map(fn ($r) => (string) $r[$index], $rows);
        sort($values);

        return $values;
    }

    private function project(int $city): ?object
    {
        return DB::table('projects as p')->join('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->where('p.city_id', $city)->whereNull('p.deleted_at')->orderBy('p.id')->first(['p.id', 'p.city_id', 'p.project_number']);
    }

    public function test_loans_export_every_row_of_the_tab_city_and_drawer_filters_with_one_excel_button(): void
    {
        $this->as('role.financial');
        foreach (DB::table('cities')->pluck('id') as $city) {
            foreach (DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')->orderBy('id')->limit(3)->pluck('id') as $project) {
                DB::table('loans')->insert(['city_id' => $city, 'project_id' => $project, 'currency' => 'USD', 'amount' => 500, 'returned_amount' => 500, 'installment_amount' => 100, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $list = Livewire::test(LoansList::class)->set('perPage', 15);
        $list->assertSeeHtml("exportTable('xlsx')")->assertDontSeeHtml("exportTable('csv')");
        $everything = $list->viewData('rows')->total();
        $this->assertGreaterThan(15, $everything, 'more than a page');
        $list->call('exportTable', 'csv');
        [, $rows] = $this->file($list);
        $this->assertCount($everything, $rows, 'all pages, not only the first');

        $stage = collect($list->viewData('listBar')['tabs'])->first(fn ($t) => $t['key'] !== 'all' && $t['count'] > 0);
        $list->call('selectTab', $stage['key'])->call('toggleCity', (int) DB::table('cities')->where('code', 'DAM')->value('id'))->call('toggleFilterValue', 'currency', 'USD');
        $expected = $list->viewData('rows')->total();
        $this->assertGreaterThan(0, $expected);
        $this->assertLessThan($everything, $expected);
        $listed = $this->listedFirstColumn($list);
        $list->call('exportTable', 'csv');
        [, $rows] = $this->file($list);
        $this->assertCount($expected, $rows);
        $this->assertSame($listed, $this->column($rows), 'the file holds exactly the filtered rows');
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'search_loans.exported')->exists());

        // Without finance.export the button is not drawn and the action and route refuse.
        $this->as('role.legal');
        Livewire::test(LoansList::class)->assertDontSeeHtml('exportTable(')->call('exportTable', 'csv')->assertForbidden();
    }

    public function test_payments_year_and_month_are_multi_select_drawer_filters_and_the_export_follows_them(): void
    {
        $account = $this->as('role.financial');
        app(CityContext::class)->restrictTo(app(PaymentScheduleService::class)->cities($account)->pluck('id'));
        $cities = app(PaymentScheduleService::class)->cities($account)->pluck('id')->all();
        $projects = DB::table('projects')->whereNull('deleted_at')->whereIn('city_id', $cities)->orderBy('city_id')->orderBy('id')->get(['id', 'city_id'])->groupBy('city_id')->map(fn ($g) => $g->first())->take(2)->values();
        $this->assertCount(2, $projects);
        foreach ($projects as $p) {
            $loan = DB::table('loans')->insertGetId(['city_id' => $p->city_id, 'project_id' => $p->id, 'currency' => 'USD', 'amount' => 1000, 'created_at' => now(), 'updated_at' => now()]);
            foreach ([['2025-03-10', 100], ['2025-04-10', 110], ['2026-03-10', 120], ['2026-05-10', 130], ['2027-03-10', 140]] as [$due, $amount]) {
                DB::table('loan_installments')->insert(['city_id' => $p->city_id, 'loan_id' => $loan, 'amount' => $amount, 'due_on' => $due, 'is_paid' => false, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $page = fn () => Livewire::test(PaymentSchedule::class)->call('show', 'all');
        // What the permitted cities hold, read straight from the table (the sample data has instalments of its own).
        $due = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('projects as p', 'p.id', '=', 'l.project_id')
            ->whereNull('i.deleted_at')->whereNull('l.deleted_at')->whereNull('p.deleted_at')->whereIn('p.city_id', $cities)->get(['p.city_id', 'i.due_on']);
        $this->assertCount($due->count(), $this->exported($page()), 'every row of every page');

        // Several years and several months at once, in the drawer (chips), not selects.
        $multi = $page()->call('toggleFilterValue', 'due_year', '2025')->call('toggleFilterValue', 'due_year', '2026')->call('toggleFilterValue', 'due_month', '3')->call('toggleFilterValue', 'due_month', '4');
        $this->assertSame(['due_year', 'due_month'], array_column($multi->viewData('listBar')['chips'], 'key'));
        $match = fn ($r) => in_array(substr((string) $r->due_on, 0, 4), ['2025', '2026'], true) && in_array((int) substr((string) $r->due_on, 5, 2), [3, 4], true);
        $this->assertSame($due->filter($match)->count(), $multi->viewData('rows')->total());
        $multi->assertDontSeeHtml('id="pay-year"')->assertDontSeeHtml('id="pay-month"');

        // + city + drawer filters: the file equals the list.
        $multi->call('toggleCity', (int) $projects[0]->city_id);
        $expected = $multi->viewData('rows')->total();
        $this->assertSame($due->filter($match)->where('city_id', (int) $projects[0]->city_id)->count(), $expected);
        $this->assertGreaterThanOrEqual(3, $expected);
        $listed = $this->listedFirstColumn($multi);
        $multi->call('exportTable', 'csv');
        [, $rows] = $this->file($multi);
        $this->assertCount($expected, $rows);
        $this->assertSame($listed, $this->column($rows));

        // Old links map to the same filters.
        $old = Livewire::withQueryParams(['view' => 'all', 'year' => '2026', 'month' => '3'])->test(PaymentSchedule::class);
        Livewire::withQueryParams([]);
        $this->assertSame(['due_year' => ['op' => 'in', 'values' => ['2026']], 'due_month' => ['op' => 'in', 'values' => ['3']]], $old->get('filters'));
        $this->assertSame($due->filter(fn ($r) => str_starts_with((string) $r->due_on, '2026-03'))->count(), $old->viewData('rows')->total());
        $old->assertSet('year', '')->assertSet('month', '');
    }

    private function exported($page): array
    {
        $page->call('exportTable', 'csv');

        return $this->file($page)[1];
    }

    public function test_special_cases_export_the_filtered_list_through_one_excel_button(): void
    {
        $this->as('role.administrator');
        $list = Livewire::test(SpecialCaseList::class);
        $list->assertSeeHtml("exportTable('xlsx')")->assertDontSeeHtml("exportTable('csv')")->assertDontSee('format=csv');
        $all = $list->viewData('rows')->total();
        $this->assertGreaterThan(15, $all);
        $list->call('exportTable', 'csv');
        [$head, $rows] = $this->file($list);
        $this->assertCount($all, $rows, 'all pages');
        $this->assertContains(__('special_cases.columns.recorder', [], 'ar'), $head);

        $type = (string) DB::table('special_case_types')->orderBy('id')->value('id');
        $hms = (int) DB::table('cities')->where('code', 'HMS')->value('id');
        $list->call('selectTab', $type)->call('toggleCity', $hms)->call('setFilterRange', 'case_date', '2000-01-01', '2100-01-01');
        $expected = $list->viewData('rows')->total();
        $this->assertSame(DB::table('special_cases')->where('city_id', $hms)->where('special_case_type_id', $type)->count(), $expected);
        $this->assertGreaterThan(0, $expected);
        $list->call('exportTable', 'csv');
        [, $rows] = $this->file($list);
        $this->assertCount($expected, $rows);
        $sample = $list->viewData('rows')->first();
        $this->assertContains((string) $sample[1], array_column($rows, 1), 'a listed project number is in the file');

        // Without reports.export: no button, the action refuses.
        $account = $this->as('role.monitoring');
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'reports.export')->update(['revoked_at' => now()]);
        Livewire::test(SpecialCaseList::class)->assertDontSeeHtml('exportTable(');
        $this->get('/ar/special-cases/export?format=csv')->assertForbidden();
    }

    public function test_meetings_export_the_filtered_list_and_respect_the_export_capability(): void
    {
        $this->as('role.administrator');
        $career = (int) DB::table('careers')->orderBy('id')->value('id');
        $cities = DB::table('cities')->orderBy('id')->pluck('id')->take(2)->all();
        $this->assertCount(2, $cities);
        $made = 0;
        foreach ($cities as $city) {
            for ($i = 1; $i <= 9; $i++) {
                DB::table('profession_meetings')->insert(['city_id' => $city, 'career_id' => $career, 'meeting_date' => sprintf('2026-%02d-10', $i), 'place' => 'قاعة '.$i, 'invited_count' => 10 + $i,
                    'attendance_count' => $i, 'absence_count' => 1, 'record_state' => $i % 3 === 0 ? 'draft' : 'final', 'created_at' => now(), 'updated_at' => now()]);
                $made++;
            }
        }
        $list = Livewire::test(ProfessionMeetingList::class);
        $list->assertSeeHtml("exportTable('xlsx')")->assertDontSeeHtml("exportTable('csv')");
        $this->assertSame($made, $list->viewData('rows')->total());
        $list->call('exportTable', 'csv');
        [$head, $rows] = $this->file($list);
        $this->assertCount($made, $rows, 'all pages');
        $this->assertCount(8, $head);

        $list->call('selectTab', 'final')->call('toggleCity', $cities[0])->call('setFilterRange', 'meeting_date', '2026-02-01', '2026-08-31');
        $expected = DB::table('profession_meetings')->where('city_id', $cities[0])->where('record_state', 'final')->whereBetween('meeting_date', ['2026-02-01', '2026-08-31'])->count();
        $this->assertGreaterThan(0, $expected);
        $this->assertSame($expected, $list->viewData('rows')->total());
        $list->call('sortBy', 'invited');
        $list->call('exportTable', 'csv');
        [, $rows] = $this->file($list);
        $this->assertCount($expected, $rows);
        $this->assertSame(array_map('strval', array_column($list->viewData('rows')->items(), 'invited_count')), array_column($rows, 4), 'same rows in the sorted order');
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'search_meetings.exported')->exists());

        // Without reports.export in any city: no button, the action and a forged token are refused.
        $account = $this->as('role.monitoring');
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'reports.export')->update(['revoked_at' => now()]);
        Livewire::test(ProfessionMeetingList::class)->assertDontSeeHtml('exportTable(')->call('exportTable', 'csv')->assertForbidden();
        $token = str_repeat('c', 40);
        Cache::put('dataset-export:'.$token, ['account' => $account->id, 'component' => ProfessionMeetingList::class, 'format' => 'csv', 'state' => [], 'columns' => ['meeting_date'], 'sort' => []], now()->addMinute());
        $this->get(route('meetings.export', ['locale' => 'ar', 'token' => $token]))->assertForbidden();
    }

    public function test_checklists_export_the_filtered_list_and_respect_the_export_capability(): void
    {
        $this->as('role.administrator');
        $made = 0;
        foreach (DB::table('cities')->pluck('id') as $city) {
            $project = $this->project((int) $city);
            if ($project === null) {
                continue;
            }
            foreach (DB::table('projects')->where('city_id', $city)->whereNull('deleted_at')->orderBy('id')->limit(5)->pluck('id') as $projectId) {
                $person = DB::table('project_applicants')->where('project_id', $projectId)->orderBy('id')->value('person_id');
                $has = DB::table('project_state_history')->where('project_id', $projectId)->where('is_current', true)->whereNull('deleted_at')->exists();
                if ($person === null || ! $has) {
                    continue;
                }
                DB::table('checklists')->insert(['city_id' => $city, 'person_id' => $person, 'project_id' => $projectId, 'team_date' => '2026-11-10', 'created_at' => now(), 'updated_at' => now()]);
                $made++;
            }
        }
        $list = Livewire::test(ChecklistList::class);
        $list->assertSeeHtml("exportTable('xlsx')")->assertDontSeeHtml("exportTable('csv')");
        $everything = $list->viewData('rows')->total();
        $this->assertSame($made, $everything);
        $this->assertGreaterThan(15, $everything, 'more than a page');
        $list->call('exportTable', 'csv');
        [, $rows] = $this->file($list);
        $this->assertCount($everything, $rows, 'all pages');

        $stage = collect($list->viewData('listBar')['tabs'])->first(fn ($t) => $t['key'] !== 'all' && $t['count'] > 0);
        $dam = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $list->call('selectTab', $stage['key'])->call('toggleCity', $dam)->call('setFilterRange', 'team_date', '2026-11-01', '2026-11-30');
        $expected = $list->viewData('rows')->total();
        $this->assertGreaterThan(0, $expected);
        $listed = $this->listedFirstColumn($list);
        $list->call('exportTable', 'csv');
        [, $rows] = $this->file($list);
        $this->assertCount($expected, $rows);
        $this->assertSame($listed, $this->column($rows));
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'search_checklists.exported')->exists());

        $account = $this->as('role.monitoring');
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('capability', 'reports.export')->update(['revoked_at' => now()]);
        Livewire::test(ChecklistList::class)->assertDontSeeHtml('exportTable(')->call('exportTable', 'csv')->assertForbidden();
    }
}
