<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\LoansList;
use App\Livewire\ReportsPage;
use App\Livewire\VisitSchedule;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\Field\VisitScheduleService;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Services\Reports\Builder\ReportOutput;
use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Document\ReportDocument;
use App\Services\Reports\Saved\ReportStore;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ExplorePresets;
use App\Support\Datasets\LoansSearchDataset;
use App\Support\Datasets\ProjectsDataset;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X17.2.4 (owner, 28 December 2026): paid, left and overdue are for the accounts that manage finance in the project's city. The loan
 * amount stays with everyone who sees the project.
 */
class MoneyAccessScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const HIDDEN = ['paid', 'remaining', 'paid_installments', 'remaining_installments', 'first_due', 'last_paid', 'due_date', 'months_late', 'unpaid_installments'];

    /** role => whether it manages finance */
    private const ROLES = ['administrator' => true, 'financial' => true, 'legal' => false, 'national_viewer' => false, 'guest' => false];

    private int $first;

    private int $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        [$this->first, $this->second] = DB::table('loans as l')->join('projects as p', 'p.id', '=', 'l.project_id')->whereNull('l.deleted_at')->whereNull('p.deleted_at')
            ->distinct()->orderBy('p.city_id')->limit(2)->pluck('p.city_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @param array<int, string> $roles city => role */
    private function sign(array $roles, string $name): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($name, $name.'@hcsyria.org', Hash::make(bin2hex(random_bytes(8))), 'test:money');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]); // not a one-time password
        foreach ($roles as $city => $role) {
            app(AccessRoles::class)->assign($account, $city, $role, 'test:money');
        }

        return $this->enter($account->fresh());
    }

    private function enter(WebAccount $account): WebAccount
    {
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        return $account;
    }

    /** One loan of the city with a paid and a late instalment, so that every figure has something to show. @return object{id: int, project_id: int} */
    private function loan(int $city): object
    {
        $loan = DB::table('loans as l')->join('projects as p', 'p.id', '=', 'l.project_id')->where('p.city_id', $city)->whereNull('l.deleted_at')->whereNull('p.deleted_at')
            ->orderBy('l.id')->first(['l.id', 'l.project_id']);
        DB::table('loan_installments')->where('loan_id', $loan->id)->delete();
        DB::table('loans')->where('id', $loan->id)->update(['returned_amount' => 7000333, 'installment_amount' => 1000333, 'amount' => 8000111]);
        $row = ['city_id' => $city, 'loan_id' => $loan->id, 'amount' => 1000333, 'created_at' => now(), 'updated_at' => now()];
        DB::table('loan_installments')->insert($row + ['due_on' => now()->subMonths(5)->toDateString(), 'is_paid' => true, 'received_on' => now()->subMonths(5)->toDateString()]);
        DB::table('loan_installments')->insert($row + ['due_on' => now()->subMonths(4)->toDateString(), 'is_paid' => false]);
        $financed = DB::table('project_states')->where('name_en', 'Financed')->value('id');
        DB::table('project_state_history')->where('project_id', $loan->project_id)->where('is_current', true)->update(['project_state_id' => $financed]);

        return $loan;
    }

    public function test_the_fields_exist_only_for_the_roles_that_manage_finance(): void
    {
        foreach (self::ROLES as $role => $sees) {
            $this->sign([$this->first => $role], 'money.'.$role);
            $loans = new LoansSearchDataset;
            $this->assertSame($sees ? self::HIDDEN : [], array_values(array_intersect(self::HIDDEN, array_keys($loans->fields()))), $role);
            $this->assertSame($sees, array_key_exists('overdue_installments', (new ProjectsDataset)->fields()), $role);
            $this->assertNotNull($loans->field('amount'), $role);
            $this->assertNotNull((new ProjectsDataset)->field('loan_amount') ?? (new ProjectsDataset)->field('loan_usd'), $role);
            $this->assertSame($sees, isset(DatasetRegistry::readableBy(auth()->user())['installments']), $role);
            $this->get('/ar/payments')->assertStatus($sees ? 200 : 403);
            if (! $sees) {
                foreach (['projects', 'search_loans'] as $key) {
                    $this->assertStringNotContainsString('overdue_installments', json_encode(ExplorePresets::for($key)), $role);
                    $this->assertDoesNotMatchRegularExpression('/"(paid|remaining|months_late|unpaid_installments)"/', json_encode(ExplorePresets::for($key)), $role);
                }
            }
        }
    }

    public function test_the_list_drops_them_from_the_address_and_the_file(): void
    {
        $this->loan($this->first);
        foreach (['financial' => true, 'national_viewer' => false] as $role => $sees) {
            $this->sign([$this->first => $role], 'list.'.$role);
            $page = Livewire::withQueryParams(['cols' => ['number', 'paid', 'remaining'], 'sort' => 'remaining', 'f' => ['paid' => ['op' => 'gt', 'values' => [1]]]])->test(LoansList::class);
            $shown = array_map(fn ($c) => $c['field']->key, $page->viewData('table')['columns']);
            $this->assertSame($sees, in_array('paid', $shown, true), $role);
            $this->assertSame($sees, array_key_exists('paid', $page->get('filters')), $role);
            $sees ? $page->assertSee(__('search.columns.remaining')) : $page->assertDontSee(__('search.columns.remaining'));
            $page->call('exportTable', 'csv');
            $url = $page->effects['redirect'] ?? null;
            $this->assertNotNull($url, $role);
            $body = $this->get($url)->assertOk()->streamedContent();
            $sees ? $this->assertStringContainsString(__('search.columns.paid'), $body) : $this->assertStringNotContainsString(__('search.columns.paid'), $body);
        }
    }

    public function test_smart_search_refuses_the_filter_the_sort_the_measure_and_the_question(): void
    {
        $this->loan($this->first);
        $this->sign([$this->first => 'legal'], 'explore.legal');
        $all = Livewire::withQueryParams(['ds' => 'search_loans'])->test(ExplorePage::class)->viewData('rowsPage')->total();
        $page = Livewire::withQueryParams(['ds' => 'search_loans', 'f' => ['months_late' => ['op' => 'gt', 'values' => [0]]], 'sort' => 'paid', 'cols' => ['number', 'paid']])->test(ExplorePage::class);
        $this->assertSame([], $page->get('filters'));
        $this->assertSame($all, $page->viewData('rowsPage')->total());
        $page->assertDontSee('1,000,333')->assertDontSee('1000333.00');
        // The analysis: a sum of what was paid falls back to a measure the account may read.
        $sum = Livewire::withQueryParams(['ds' => 'search_loans', 'v' => 'report', 'rows' => 'state', 'm' => 'sum', 'mf' => 'paid'])->test(ExplorePage::class);
        $sum->assertOk()->assertDontSee('1,000,333');
        $this->assertNotSame('paid', $sum->get('measureField') ?? null);
        $question = Livewire::withQueryParams(['ds' => 'projects'])->test(ExplorePage::class)->set('search', 'المشاريع المتأخرة بالدفع')->call('askSearch');
        $this->assertArrayNotHasKey('overdue_installments', $question->get('filters'));
    }

    public function test_finance_in_one_of_two_cities_shows_the_figures_of_that_city_only(): void
    {
        [$mine, $other] = [$this->loan($this->first), $this->loan($this->second)];
        $account = $this->sign([$this->first => 'financial', $this->second => 'legal'], 'two.cities');
        $dataset = new LoansSearchDataset;
        $row = fn (int $id) => $dataset->selectColumns($dataset->query()->where('loans.id', $id), ['amount', 'paid', 'remaining', 'months_late'])->first();
        $this->assertSame(1000333.0, (float) $row($mine->id)->col_paid);
        $this->assertSame(6000000.0, (float) $row($mine->id)->col_remaining);
        $this->assertSame(8000111.0, (float) $row($other->id)->col_amount);
        foreach (['col_paid', 'col_remaining', 'col_months_late'] as $column) {
            $this->assertNull($row($other->id)->{$column}, $column);
        }
        $page = Livewire::withQueryParams(['f' => ['paid' => ['op' => 'gt', 'values' => [0]]]])->test(LoansList::class);
        $ids = collect($page->viewData('rows')->items())->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($ids->contains((int) $mine->id));
        $this->assertFalse($ids->contains((int) $other->id));
        // The project page: figures in the first city, none in the second.
        $this->get(route('projects.show', ['locale' => 'ar', 'project' => $mine->project_id]))->assertOk()->assertSee('1,000,333');
        $this->get(route('projects.show', ['locale' => 'ar', 'project' => $other->project_id]))->assertOk()->assertDontSee('1,000,333');

        $document = app(ReportOutput::class)->preview($account, [], $this->pages(), 'ar');
        $city = (string) DB::table('cities')->where('id', $this->first)->value('name_ar');
        $this->assertStringContainsString(trans('report_compute.money_cities', ['cities' => $city], 'ar'), $this->text($document));
        $paid = fn (array $cities) => round((float) DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('projects as p', 'p.id', '=', 'l.project_id')
            ->whereNull('p.deleted_at')->whereNull('l.deleted_at')->whereNull('i.deleted_at')->whereNull('i.adjustment')->where('i.is_paid', true)->whereIn('p.city_id', $cities)->sum('i.amount'), 2);
        $total = collect($document->pages)->flatMap(fn ($p) => $p instanceof ContentPage ? $p->elements : [])->first(fn ($e) => $e instanceof Table)->total;
        $this->assertSame($paid([$this->first]), round((float) end($total), 2), 'the total holds the managed city only');
        $this->assertNotSame($paid([$this->first, $this->second]), round((float) end($total), 2));
    }

    /** A saved report with a count, what was paid by state, and a table that has both. @return list<array<string, mixed>> */
    private function pages(): array
    {
        return [['type' => 'page', 'title' => 'x', 'items' => [
            ['type' => 'table', 'title' => 'both', 'data' => ['source' => 'search_loans', 'rows' => ['field' => 'state'], 'measures' => [['type' => 'count'], ['type' => 'sum', 'field' => 'paid']]]],
            ['type' => 'table', 'title' => 'late', 'data' => ['source' => 'search_loans', 'rows' => ['field' => 'state'], 'measures' => [['type' => 'count']], 'filters' => [['field' => 'months_late', 'op' => 'gt', 'values' => [0]]]]],
        ]]];
    }

    private function text(ReportDocument $document): string
    {
        $out = [];
        foreach ($document->pages as $page) {
            $page instanceof ContentPage && $out[] = json_encode($page->elements, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        return implode("\n", $out);
    }

    public function test_an_old_shared_report_still_opens_without_the_figures(): void
    {
        $this->loan($this->first);
        $admin = $this->enter(WebAccount::where('username', 'role.administrator')->firstOrFail());
        $store = app(ReportStore::class);
        $report = $store->create($admin, 'Old money report', null, ['cities' => [$this->first]], $this->pages());
        $store->share($admin, $report->id);
        $own = $this->text(app(ReportOutput::class)->preview($admin, ['cities' => [$this->first]], $this->pages(), 'ar'));
        $this->assertStringContainsString(__('search.columns.paid'), $own);

        $viewer = $this->sign([$this->first => 'national_viewer'], 'report.viewer');
        $opened = app(ReportStore::class)->open($viewer, $report->id);
        $this->assertNotNull($opened);
        $text = $this->text(app(ReportOutput::class)->preview($viewer, ['cities' => [$this->first]], $this->pages(), 'ar'));
        $this->assertStringContainsString(trans('report_compute.money_dropped', [], 'ar'), $text);
        $this->assertStringContainsString(trans('report_compute.money_hidden', [], 'ar'), $text);
        $this->assertStringNotContainsString('1000333', str_replace(',', '', $text));
        Livewire::withQueryParams(['r' => $report->id])->test(ReportsPage::class)->assertOk();

        // The editor refuses the item by name instead of dropping the figure from it.
        $item = $this->pages()[0]['items'][0];
        $draft = ['kind' => 'table', 'source' => 'search_loans', 'rows' => ['field' => 'state'], 'measures' => $item['data']['measures']];
        try {
            app(ReportItemEditor::class)->item($viewer, $draft);
            $this->fail('the editor took a hidden field');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(__('reports_page.edit_money'), implode(' ', collect($e->errors())->flatten()->all()));
        }
    }

    public function test_a_saved_view_with_a_hidden_column_and_filter_still_opens_without_them(): void
    {
        $viewer = $this->sign([$this->first => 'legal'], 'view.legal');
        $view = SavedView::create(['account_id' => $viewer->id, 'dataset' => 'projects', 'kind' => 'view', 'name' => 'Old late view', 'columns' => ['number', 'overdue_installments', 'state'],
            'spec' => ['filters' => [['field' => 'overdue_installments', 'op' => 'gt', 'values' => [0]]], 'sort' => [['field' => 'overdue_installments', 'dir' => 'desc']]], 'is_shared' => false, 'is_default' => false]);
        $page = Livewire::test(ExplorePage::class)->call('applyView', $view->id)->assertOk();
        $this->assertSame(['number', 'state'], array_column($page->viewData('table')['columns'], 'key'));
        $this->assertArrayNotHasKey('overdue_installments', $page->get('filters'));
        $this->assertGreaterThan(0, $page->viewData('rowsPage')->total());
        $this->assertSame(['number', 'overdue_installments', 'state'], $view->fresh()->columns, 'opening it changes nothing in it');
    }

    public function test_the_visit_schedule_shows_the_next_instalment_only_with_finance(): void
    {
        foreach (['administrator' => true, 'monitoring' => false] as $role => $sees) {
            $this->enter(WebAccount::where('username', 'role.'.$role)->firstOrFail());
            $label = __('visits.schedule.columns.next_due');
            Livewire::test(VisitSchedule::class)->assertOk();
            $this->assertSame($sees, in_array($label, app(VisitScheduleService::class)->export(auth()->user(), [])[0], true), $role);
        }
    }
}
