<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Models\WebAccount;
use App\Services\Finance\PaymentScheduleService;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\Field;
use App\Support\Datasets\InstallmentsDataset;
use App\Support\Datasets\QuerySpec;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X17.2.6: counts and sums leave out the joins that cannot change the number of rows (Dataset::lean()). Every number equals the one of the
 * whole joined query, for every source, whatever narrows it; and the instalments list reads its rows once for the page and once for the figures.
 */
class LeanCountScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        // Loans in two currencies in every city, with paid, late and coming instalments.
        $projects = DB::table('projects')->whereNull('deleted_at')->orderBy('id')->get(['id', 'city_id'])->groupBy('city_id')->flatMap(fn ($g) => $g->take(4))->values();
        foreach ($projects as $i => $project) {
            DB::table('projects')->where('id', $project->id)->update(['donor_group_id' => DB::table('donor_groups')->orderBy('id')->skip($i % 2)->value('id')]);
            $loan = DB::table('loans')->insertGetId(['city_id' => $project->city_id, 'project_id' => $project->id, 'currency' => $i % 2 ? 'USD' : 'SYP', 'amount' => 1000 + $i, 'returned_amount' => 1100, 'created_at' => now(), 'updated_at' => now()]);
            foreach ([-400, -40, -3, 0, 20, 200] as $n => $days) {
                $due = now()->addDays($days)->toDateString();
                DB::table('loan_installments')->insert(['city_id' => $project->city_id, 'loan_id' => $loan, 'amount' => 100 + 7 * $n + $i, 'due_on' => $due, 'is_paid' => $n % 2 === 1,
                    'received_on' => $n % 2 === 1 ? now()->toDateString() : null, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // Nothing in the schema keeps the current state single: one of these projects has two, so its instalments are two rows each.
        $state = (array) DB::table('project_state_history')->where('project_id', $projects[0]->id)->where('is_current', true)->whereNull('deleted_at')->first();
        DB::table('project_state_history')->insert(['id' => null, 'legacy_id' => null] + $state);
    }

    private function as(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    /** One condition a field takes. */
    private function filter(Field $field): array
    {
        $option = $field->hasOptions() ? array_key_first($field->options()) : null;

        return ['field' => $field->key] + match (true) {
            $option !== null => ['op' => 'in', 'values' => [(string) $option]],
            $field->type === 'date' => ['op' => 'between', 'values' => ['2020-01-01', '2026-12-31']],
            in_array($field->type, ['number', 'money'], true) => ['op' => 'gt', 'values' => ['1']],
            default => ['op' => 'not_empty', 'values' => []],
        };
    }

    /** @return array<string, \Closure(Builder): mixed> what narrows a source: nothing, each field, the search words, an AND / OR tree */
    private function cases(Dataset $dataset): array
    {
        $cases = ['nothing' => fn ($q) => $q];
        foreach ($dataset->filterable() as $key => $field) {
            $cases['field '.$key] = fn ($q) => (new QuerySpec([$this->filter($field)]))->apply($q, $dataset, [], false);
        }
        $number = DB::table('projects')->whereNull('deleted_at')->value('project_number');
        $name = (string) DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')->whereNull('a.deleted_at')->value('p.first_name');
        foreach (['search name' => $name, 'search number' => (string) $number, 'search national' => '12345678901'] as $label => $words) {
            $cases[$label] = fn ($q) => $dataset->search($q, $words);
        }
        $plain = array_values(array_filter($dataset->filterable(), fn (Field $f) => ! $f->sensitive && ! $f->contact && $f->type !== 'text'));
        $items = array_map(fn (Field $f) => $this->filter($f), array_slice($plain, 0, 4));
        foreach (Conditions::JOINS as $top) {
            $tree = ['join' => $top, 'groups' => [['join' => $top === 'and' ? 'or' : 'and', 'items' => array_slice($items, 0, 2)], ['join' => 'or', 'items' => array_slice($items, 2) ?: $items]]];
            if ($items !== [] && Conditions::errors($dataset, $tree) === []) {
                $cases['tree '.$top] = fn ($q) => Conditions::apply($q, $dataset, $tree);
            }
        }

        return $cases;
    }

    public function test_a_page_of_a_long_list_holds_the_rows_of_the_plain_page_for_every_source_and_order(): void
    {
        $byId = 0;
        foreach (['administrator', 'legal'] as $role) {
            foreach (DatasetRegistry::readableBy($this->as($role)) as $key => $dataset) {
                $keys = array_keys($dataset->columns());
                $sorts = [[]];
                foreach (array_filter($dataset->fields(), fn (Field $f) => $f->sortable) as $field) {
                    $sorts[] = [['field' => $field->key, 'dir' => 'desc']];
                }
                foreach ($sorts as $sort) {
                    foreach ([1, 2] as $number) {
                        Paginator::currentPageResolver(fn () => $number);
                        $query = fn () => $dataset->order($dataset->selectColumns($dataset->query(), $keys), new QuerySpec([], $sort));
                        $plain = $query()->toBase()->paginate(7, total: 100000);
                        $seen = 0;
                        DB::listen(function ($q) use (&$seen) {
                            $seen += (int) str_contains($q->sql, 'page_key');
                        });
                        // A total this large takes the long way round whatever the sample holds.
                        $page = $dataset->page($query(), 7, 100000);
                        $byId += $seen;
                        $label = "{$role} {$key} ".json_encode($sort)." page {$number}";
                        $this->assertEquals($plain->items(), $page->items(), $label);
                        $this->assertSame([$plain->total(), $plain->currentPage()], [$page->total(), $page->currentPage()], $label);
                    }
                }
            }
        }
        $this->assertGreaterThan(100, $byId, 'The ids were read first.');
    }

    public function test_every_count_and_sum_equals_the_whole_query_for_every_source(): void
    {
        $dropped = $filled = [];
        foreach (['administrator', 'financial', 'data-entry'] as $role) {
            $account = $this->as($role);
            foreach (DatasetRegistry::readableBy($account) as $key => $dataset) {
                foreach ($this->cases($dataset) as $case => $narrow) {
                    $query = $dataset->query();
                    $narrow($query);
                    $base = $query->toBase()->reorder();
                    $whole = (clone $base)->count();
                    $this->assertSame($whole, $dataset->countRows(clone $base), "{$role} {$key}: {$case}");
                    $filled[$key] = max($filled[$key] ?? 0, $whole);
                    $money = array_filter($dataset->measurable(), fn (Field $f) => $f->type === 'money' || $f->type === 'number');
                    if ($money === []) {
                        continue;
                    }
                    $sums = (clone $base)->select([])->selectRaw(($dataset->currencyField() === null ? "''" : $dataset->field($dataset->currencyField())->sql).' as cur, COUNT(*) as n')
                        ->groupBy('cur')->orderBy('cur');
                    foreach (array_values($money) as $i => $field) {
                        $sums->selectRaw("SUM({$field->sql}) as s{$i}");
                    }
                    $lean = $dataset->lean($sums);
                    $round = fn ($rows) => $rows->map(fn ($r) => array_map(fn ($v) => is_numeric($v) ? round((float) $v, 2) : $v, (array) $r))->all();
                    $this->assertSame($round($sums->get()), $round($lean->get()), "{$role} {$key}: sums, {$case}");
                    $dropped[$key] = max($dropped[$key] ?? 0, count($sums->joins ?? []) - count($lean->joins ?? []));
                }
            }
        }
        $this->assertGreaterThan(0, $filled['installments']);
        $this->assertGreaterThan(0, $filled['search_loans']);
        $this->assertSame(4, $dropped['installments'], 'the donor group and the three joins of the beneficiary');
        $this->assertSame(3, $dropped['search_loans'], 'the three joins of the beneficiary');
    }

    public function test_a_join_stays_when_something_reads_it_or_it_may_change_the_rows(): void
    {
        $this->as('financial');
        $dataset = new InstallmentsDataset;
        $aliases = function (Builder $query) use ($dataset): array {
            $lean = $dataset->lean($query->toBase()->select(DB::raw('COUNT(*) as n')));
            $this->assertSame(substr_count($lean->toSql(), '?'), count($lean->getBindings()));

            return array_map(fn ($j) => preg_replace('/^.* as [`"]?(\w+)[`"]?$/s', '$1', (string) (is_string($j->table) ? $j->table : $j->table->getValue($lean->getGrammar()))), $lean->joins);
        };
        $this->assertSame(['l', 'p', 'c', 'cs'], $aliases($dataset->query()));
        $this->assertSame(['l', 'p', 'c', 'ap', 'pb', 'pe', 'cs'], $aliases($dataset->search($dataset->query(), 'اسم')));
        $this->assertSame(['l', 'p', 'c', 'ap', 'cs'], $aliases($dataset->query()->whereNotNull('ap.applicant_id')));
        $this->assertSame(['l', 'p', 'c', 'g', 'cs'], $aliases($dataset->query()->whereRaw("g.name_ar <> ''")));

        // A select that could read a dropped table keeps them all.
        $all = $dataset->query()->toBase();
        $this->assertSame($all, $dataset->lean($all));
        $star = $dataset->query()->toBase()->select('pe.*');
        $this->assertSame($star, $dataset->lean($star));

        // The project with two current states: its six instalments are twelve rows, on the page and in the count.
        $plain = DB::table('loan_installments')->whereNull('deleted_at')->whereNull('adjustment')->count();
        $this->assertSame($dataset->query()->toBase()->get(['loan_installments.id'])->count(), $dataset->countRows($dataset->query()->toBase()));
        $this->assertGreaterThan($plain, $dataset->countRows($dataset->query()->toBase()));
    }

    public function test_the_instalments_list_reads_its_rows_twice_and_shows_the_same_numbers(): void
    {
        $this->as('financial');
        $dataset = new InstallmentsDataset;
        $lines = [];
        DB::listen(function ($q) use (&$lines) {
            // The read of the few rows of a page by their ids is not a read of the list (Dataset::page()).
            if (str_starts_with($q->sql, 'select') && preg_match('/from [`"]?loan_installments/', $q->sql) && ! preg_match('/loan_installments[`"]?\.[`"]?id[`"]? in \(/', $q->sql)) {
                $lines[] = $q->sql;
            }
        });
        $page = Livewire::withQueryParams(['ds' => 'installments'])->test(ExplorePage::class);
        $this->assertCount(2, $lines, 'the figures, then the page; the title, the pages and the download take the count of the figures');

        $rows = $dataset->query()->toBase();
        $this->assertSame((clone $rows)->count(), $page->viewData('rowsPage')->total());
        $this->assertSame((clone $rows)->count(), $page->viewData('downloads')['all']['rows']);
        $money = collect($page->viewData('kpis')['money']);
        $this->assertSame(['SYP', 'USD'], $money->pluck('currency')->unique()->sort()->values()->all());
        foreach ($money as $sum) {
            $this->assertEquals((clone $rows)->where('l.currency', $sum['currency'])->sum(DB::raw($dataset->field($sum['field'])->sql)), $sum['total'], $sum['field'].' '.$sum['currency']);
        }

        // Narrowed: the whole source is a third, separate count.
        $lines = [];
        $page = Livewire::withQueryParams(['ds' => 'installments', 'f' => ['currency' => ['op' => 'in', 'values' => ['USD']]]])->test(ExplorePage::class);
        $this->assertCount(3, $lines);
        $this->assertSame((clone $rows)->where('l.currency', 'USD')->count(), $page->viewData('rowsPage')->total());
        $this->assertSame((clone $rows)->count(), $page->viewData('downloads')['all']['rows']);
    }

    public function test_the_schedule_counts_its_views_together_as_it_lists_them(): void
    {
        $account = $this->as('financial');
        $schedule = app(PaymentScheduleService::class);
        $city = (int) DB::table('loan_installments')->value('city_id');
        $group = (int) DB::table('projects')->whereNotNull('donor_group_id')->value('donor_group_id');
        $spec = new QuerySpec([['field' => 'amount', 'op' => 'gt', 'values' => ['110']]]);
        foreach ([[], ['cities' => [$city]], ['group' => $group], ['currency' => 'USD'], ['year' => now()->year], ['month' => now()->month], ['year' => now()->year, 'month' => now()->month], ['spec' => $spec], ['search' => 'ا']] as $filters) {
            $label = json_encode($filters);
            $counts = $schedule->viewCounts($schedule->cityIdsFor($account, $filters), $filters);
            foreach ($counts as $view => $count) {
                [$list] = $schedule->exportList($account, ['view' => $view] + $filters);
                if ($view === 'due' && PaymentScheduleService::narrowed($filters)) {
                    continue; // the list shows every instalment then
                }
                $this->assertSame($list->toBase()->get(['loan_installments.id'])->count(), $count, "{$view} {$label}");
            }
            $overview = $schedule->overview($account, ['view' => 'unpaid'] + $filters, audit: false);
            $this->assertSame($overview['query']->toBase()->count(), $overview['totals']->sum('installments'), $label);
        }
        $this->assertGreaterThan(0, $schedule->viewCounts($schedule->cityIdsFor($account, []), [])['paid_month']);
    }
}
