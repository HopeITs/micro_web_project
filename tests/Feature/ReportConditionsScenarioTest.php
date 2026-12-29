<?php

namespace Tests\Feature;

use App\Livewire\ReportsPage;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\People\Households;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Services\Reports\Builder\ReportOutput;
use App\Services\Reports\Builder\ReportTemplates;
use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\Elements\Cards;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Document\Elements\Text;
use App\Services\Reports\Document\ReportDocument;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportTable;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\PeopleDataset;
use App\Support\Datasets\ProjectsDataset;
use App\Support\Datasets\ReportSpec;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X5.7 + X5.8: several row fields with subtotals, AND / OR conditions, "has / has not" on related records, the values of value groups,
 * and number cards / live numbers, in the engine and on the Reports page; every number against a direct count, the rights of a limited
 * account, and a definition saved before these changes computing as it did.
 */
class ReportConditionsScenarioTest extends TestCase
{
    use RefreshDatabase;

    private WebAccount $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('en');
        $this->admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
    }

    private function account(string $username, string $role): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, $username.'@hcsyria.org', Hash::make(bin2hex(random_bytes(8))), 'test:reports');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]);
        app(AccessRoles::class)->assign($account, (int) DB::table('cities')->orderBy('id')->value('id'), $role, 'test:reports');

        return $account->fresh();
    }

    private function table(Dataset $dataset, array $spec, ?WebAccount $account = null): ReportTable
    {
        return app(ReportQuery::class)->table($account ?? $this->admin, $dataset, ReportSpec::fromArray($spec));
    }

    /** @return array<string, array{level: int, subtotal: bool, total: float}> row key => its level, kind and total of measure "n" */
    private function rows(ReportTable $table, string $measure = 'n'): array
    {
        return collect($table->pivot(0, true)['rows'])->mapWithKeys(fn ($r) => [$r['key'] => [
            'level' => $r['level'], 'subtotal' => $r['subtotal'], 'total' => (float) $r['total'][$measure]['value'], 'cells' => $r['cells'],
        ]])->all();
    }

    private function projects()
    {
        return DB::table('projects as p')->whereNull('p.deleted_at');
    }

    private function withLoan()
    {
        return $this->projects()->whereExists(fn ($q) => $q->from('loans as l')->whereColumn('l.project_id', 'p.id')->whereNull('l.deleted_at'));
    }

    private function elements(ReportDocument $document): array
    {
        $out = [];
        foreach ($document->pages as $page) {
            if ($page instanceof ContentPage) {
                array_push($out, ...$page->elements);
            }
        }

        return $out;
    }

    private function preview(array $pages, ?WebAccount $account = null): ReportDocument
    {
        return app(ReportOutput::class)->preview($account ?? $this->admin, [], $pages, 'en');
    }

    // ---------------------------------------------------------------- 1. several row fields

    public function test_nested_rows_add_up_to_their_subtotals_and_match_direct_counts(): void
    {
        $sep = ReportTable::SEPARATOR;
        $table = $this->table(new ProjectsDataset, ['rows' => 'stage', 'subrows' => ['donor'], 'measures' => [['key' => 'n', 'type' => 'count']]]);
        $rows = $this->rows($table);
        $direct = $this->projects()->selectRaw('application_stage as s, donor_id as d, COUNT(*) as n')->groupBy('application_stage', 'donor_id')->get();
        $this->assertGreaterThan(1, $direct->count());
        foreach ($direct as $pair) {
            $key = ($pair->s ?? '').$sep.($pair->d ?? '');
            $this->assertArrayHasKey($key, $rows);
            $this->assertSame(2, $rows[$key]['level']);
            $this->assertFalse($rows[$key]['subtotal']);
            $this->assertSame((float) $pair->n, $rows[$key]['total']);
        }
        foreach ($direct->groupBy(fn ($p) => $p->s ?? '') as $stage => $pairs) {
            $this->assertTrue($rows[(string) $stage]['subtotal']);
            $this->assertSame((float) $pairs->sum('n'), $rows[(string) $stage]['total']);
        }
        $this->assertSame((float) $this->projects()->count(), (float) $table->pivot(0, true)['grand']['n']['value']);

        // Three levels with columns: every subtotal is the sum of its children, cell by cell, and comes after them.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $table = $this->table(new ProjectsDataset, ['rows' => 'stage', 'subrows' => ['donor', 'project_type'], 'columns' => 'funded',
            'measures' => [['key' => 'n', 'type' => 'count']]]);
        $aggregates = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'g_n'))->count();
        DB::disableQueryLog();
        $this->assertSame(8, $aggregates, 'Three levels with columns: one query per grouping, eight in all.');
        $pivot = $table->pivot(0, true);
        $order = array_column($pivot['rows'], 'key');
        $byKey = collect($pivot['rows'])->keyBy('key');
        $levelOne = 0.0;
        foreach ($pivot['rows'] as $i => $row) {
            if ($row['level'] === 1) {
                $levelOne += $row['total']['n']['value'];
            }
            if (! $row['subtotal']) {
                $this->assertSame(3, $row['level']);

                continue;
            }
            $children = array_filter($pivot['rows'], fn ($r) => $r['level'] === $row['level'] + 1 && str_starts_with($r['key'], $row['key'].$sep));
            $this->assertNotEmpty($children);
            $this->assertEqualsWithDelta($row['total']['n']['value'], array_sum(array_map(fn ($r) => $r['total']['n']['value'], $children)), 0.0001);
            foreach ($pivot['cols'] as $col) {
                $this->assertEqualsWithDelta((float) ($row['cells'][$col['key']]['n']['value'] ?? 0),
                    array_sum(array_map(fn ($r) => (float) ($r['cells'][$col['key']]['n']['value'] ?? 0), $children)), 0.0001);
            }
            foreach (array_keys($children) as $c) {
                $this->assertLessThan($i, $c, 'A subtotal comes after its rows.');
            }
            $this->assertCount($row['level'], $byKey[$row['key']]['labels']);
        }
        $this->assertSame((float) $this->projects()->count(), $levelOne);
        $this->assertSame(count(array_unique($order)), count($order));
    }

    public function test_row_fields_are_checked_and_a_chart_keeps_one(): void
    {
        $projects = new ProjectsDataset;
        $refused = function (array $spec, string $why) use ($projects) {
            try {
                ReportSpec::fromArray($spec)->validate($projects);
                $this->fail("Accepted: {$why}");
            } catch (InvalidQuerySpec) {
                $this->addToAssertionCount(1);
            }
        };
        $refused(['rows' => 'stage', 'subrows' => ['stage']], 'the same field twice');
        $refused(['rows' => 'stage', 'subrows' => ['donor'], 'columns' => 'donor'], 'a row field that is the columns');
        $refused(['rows' => 'stage', 'subrows' => ['donor', 'state', 'project_type']], 'four levels');
        $refused(['rows' => 'stage', 'subrows' => ['national_number']], 'a national number as rows');
        $refused(['rows' => 'stage', 'subrows' => ['owner_years']], 'a raw number as rows');

        $data = ['source' => 'projects', 'rows' => ['field' => 'stage'], 'subrows' => [['field' => 'donor']], 'measures' => [['type' => 'count']]];
        app(ReportDefinition::class)->validate([['type' => 'page', 'title' => 'T', 'items' => [['type' => 'table', 'data' => $data]]]]);
        foreach ([['type' => 'chart', 'chart' => 'bar', 'data' => $data], ['type' => 'cards', 'data' => $data],
            ['type' => 'cards', 'cards' => [['label' => 'A', 'data' => $data]]]] as $item) {
            try {
                app(ReportDefinition::class)->validate([['type' => 'page', 'title' => 'T', 'items' => [$item]]]);
                $this->fail('Several row fields accepted outside a table: '.$item['type']);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- 2. AND / OR conditions

    public function test_and_or_conditions_match_direct_counts_and_refuse_what_may_not_be_read(): void
    {
        $donor = (int) $this->projects()->whereNotNull('donor_id')->groupBy('donor_id')->orderByRaw('COUNT(*) DESC')->value('donor_id');
        $items = [['field' => 'stage', 'op' => 'in', 'values' => ['full']], ['field' => 'donor', 'op' => 'in', 'values' => [$donor]]];
        $count = fn (array $where) => (float) $this->table(new ProjectsDataset, ['rows' => 'stage', 'where' => $where,
            'measures' => [['key' => 'n', 'type' => 'count']]])->pivot(0, true)['grand']['n']['value'];

        $and = $count(['join' => 'and', 'groups' => [['join' => 'and', 'items' => $items]]]);
        $or = $count(['join' => 'and', 'groups' => [['join' => 'or', 'items' => $items]]]);
        $this->assertSame((float) $this->projects()->where('application_stage', 'full')->where('donor_id', $donor)->count(), $and);
        $this->assertSame((float) $this->projects()->where(fn ($q) => $q->where('application_stage', 'full')->orWhere('donor_id', $donor))->count(), $or);
        $this->assertGreaterThan($and, $or, 'OR counts more than AND here.');
        // The same through two groups joined by OR / AND.
        $groups = array_map(fn ($i) => ['join' => 'and', 'items' => [$i]], $items);
        $this->assertSame($or, $count(['join' => 'or', 'groups' => $groups]));
        $this->assertSame($and, $count(['join' => 'and', 'groups' => $groups]));
        // A range of request years: (full AND from 2023) OR donor.
        $from = $this->projects()->where('application_stage', 'full')->where('request_date', '>=', '2023-01-01');
        $mixed = $count(['join' => 'or', 'groups' => [
            ['join' => 'and', 'items' => [$items[0], ['field' => 'request_date', 'op' => 'between', 'values' => ['2023-01-01', null]]]],
            ['join' => 'and', 'items' => [$items[1]]],
        ]]);
        $this->assertSame((float) $this->projects()->where(fn ($q) => $q->where(fn ($a) => $a->where('application_stage', 'full')
            ->where('request_date', '>=', '2023-01-01'))->orWhere('donor_id', $donor))->count(), $mixed);
        $this->assertGreaterThanOrEqual(0, $from->count());

        // Refused: a contact or sensitive field, free text as an operator, an unknown relation, a bad join.
        foreach ([
            ['field' => 'national_number', 'op' => 'not_empty', 'values' => []],
            ['field' => 'beneficiary', 'op' => 'empty', 'values' => []],
            ['field' => 'name', 'op' => 'contains', 'values' => ['x']],
            ['relation' => 'salary', 'op' => 'has'],
            ['relation' => 'loan', 'op' => 'maybe'],
        ] as $item) {
            try {
                ReportSpec::fromArray(['rows' => 'stage', 'where' => ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [$item]]]]])->validate(new ProjectsDataset);
                $this->fail('Accepted: '.json_encode($item));
            } catch (InvalidQuerySpec) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidQuerySpec::class);
        ReportSpec::fromArray(['rows' => 'stage', 'where' => ['join' => 'xor', 'groups' => [['join' => 'and', 'items' => [$items[0]]]]]])->validate(new ProjectsDataset);
    }

    public function test_a_report_cannot_condition_on_the_city_free_text_or_a_contact_number(): void
    {
        $definition = app(ReportDefinition::class);
        foreach ([
            ['field' => 'city', 'op' => 'in', 'values' => [1]],
            ['field' => 'name', 'op' => 'empty', 'values' => []],
            ['field' => 'requested_amount', 'op' => 'gt', 'values' => ['09912345678']],
        ] as $item) {
            $data = ['source' => 'projects', 'rows' => ['field' => 'stage'], 'measures' => [['type' => 'count']],
                'where' => ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [$item]]]]];
            try {
                $definition->validate([['type' => 'page', 'title' => 'T', 'items' => [['type' => 'table', 'data' => $data]]]]);
                $this->fail('Accepted: '.json_encode($item));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- 3. has / has not

    public function test_has_and_has_not_partition_the_total_and_match_direct_counts(): void
    {
        $tree = fn (string $relation, string $op) => ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [['relation' => $relation, 'op' => $op]]]]];
        $table = $this->table(new ProjectsDataset, ['rows' => 'stage', 'measures' => [
            ['key' => 'n', 'type' => 'count'],
            ['key' => 'with', 'type' => 'count', 'where' => $tree('loan', 'has')],
            ['key' => 'without', 'type' => 'count', 'where' => $tree('loan', 'has_not')],
        ]]);
        $pivot = $table->pivot(0, true);
        $hasLoan = $this->withLoan()->count();
        $this->assertGreaterThan(0, $hasLoan);
        $this->assertSame((float) $hasLoan, (float) $pivot['grand']['with']['value']);
        $this->assertSame((float) ($this->projects()->count() - $hasLoan), (float) $pivot['grand']['without']['value']);
        foreach ($pivot['rows'] as $row) {
            $this->assertSame((float) $row['total']['n']['value'], $row['total']['with']['value'] + $row['total']['without']['value']);
        }
        // The same as a condition of the data.
        $data = $this->table(new ProjectsDataset, ['rows' => 'stage', 'where' => $tree('loan', 'has'), 'measures' => [['key' => 'n', 'type' => 'count']]]);
        $this->assertSame((float) $hasLoan, (float) $data->pivot(0, true)['grand']['n']['value']);

        // Every relation of the projects partitions them (those that need a value: ListConditionsScenarioTest).
        $grand = function (array $where) {
            $table = $this->table(new ProjectsDataset, ['rows' => 'stage', 'where' => $where, 'measures' => [['key' => 'n', 'type' => 'count']]]);

            return $table->isEmpty() ? 0.0 : (float) $table->pivot(0, true)['grand']['n']['value'];
        };
        foreach (array_keys(array_filter((new ProjectsDataset)->relations(), fn ($r) => ! $r['required'])) as $relation) {
            $has = $grand($tree($relation, 'has'));
            $not = $grand($tree($relation, 'has_not'));
            $this->assertSame((float) $this->projects()->count(), $has + $not, $relation);
        }

        // A beneficiary with / without family members: the households they head with someone else in them.
        $beneficiary = Households::beneficiaryRelationId();
        $heads = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->whereNull('m.deleted_at')->whereNull('p.deleted_at')
            ->get(['m.person_id', 'm.provider_person_id', 'm.relation_id'])
            ->map(fn ($m) => [(int) $m->person_id, (int) ($m->provider_person_id ?: ((int) $m->relation_id === $beneficiary ? $m->person_id : 0))])
            ->filter(fn ($m) => $m[1] !== 0 && $m[0] !== $m[1])->pluck(1)->unique();
        $people = DB::table('people')->whereNull('deleted_at');
        $withFamily = (clone $people)->whereIn('id', $heads->all())->count();
        $this->assertGreaterThan(0, $withFamily);
        $people = $this->table(new PeopleDataset, ['rows' => 'sex', 'measures' => [
            ['key' => 'n', 'type' => 'count'],
            ['key' => 'with', 'type' => 'count', 'where' => $tree('family_members', 'has')],
            ['key' => 'without', 'type' => 'count', 'where' => $tree('family_members', 'has_not')],
        ]])->pivot(0, true)['grand'];
        $this->assertSame((float) $withFamily, (float) $people['with']['value']);
        $this->assertSame((float) $people['n']['value'], $people['with']['value'] + $people['without']['value']);
    }

    public function test_a_relation_the_account_may_not_read_is_neither_offered_nor_counted(): void
    {
        $limited = $this->account('report.no.finance', 'communication');
        $editor = app(ReportItemEditor::class);
        $this->assertArrayNotHasKey('loan', $editor->relations($limited, new ProjectsDataset));
        $this->assertArrayHasKey('loan', $editor->relations($this->admin, new ProjectsDataset));
        $this->assertArrayNotHasKey('national_number', $editor->conditionFields(new ProjectsDataset));
        $this->assertArrayNotHasKey('city', $editor->conditionFields(new ProjectsDataset));
        $this->assertArrayNotHasKey('name', $editor->conditionFields(new ProjectsDataset));

        // The engine covers only the cities where the loans may be read: none for this account.
        $loan = ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [['relation' => 'loan', 'op' => 'has_not']]]]];
        $this->actingAs($limited);
        $this->assertTrue($this->table(new ProjectsDataset, ['rows' => 'stage', 'where' => $loan], $limited)->isEmpty());
        $this->assertFalse($this->table(new ProjectsDataset, ['rows' => 'stage'], $limited)->isEmpty());

        // The editor refuses the relation and a contact field.
        $page = Livewire::actingAs($limited)->test(ReportsPage::class)->call('startTemplate', 'blank')
            ->set('question', 'number of projects by status')->call('ask')
            ->call('editItem', 0)->call('addCondition', 'where')
            ->set('draft.where.groups.0.items.0.subject', '@loan')->call('applyEdit')
            ->assertSet('draftError', __('reports_page.edit_not_allowed'));
        $page->set('draft.where.groups.0.items.0.subject', 'national_number')->call('applyEdit')->assertSet('draftError', __('reports_page.edit_not_allowed'));
        $this->assertArrayNotHasKey('where', $page->get('pages')[$page->get('current')]['items'][0]['data']);
    }

    // ---------------------------------------------------------------- the page: row fields and conditions

    public function test_the_page_adds_a_row_field_and_and_or_conditions_in_both_languages(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank')
            ->set('question', 'number of projects by status')->set('questionKind', 'table')->call('ask');
        $p = $page->get('current');
        $page->call('editItem', 0)->set('draft.rows.field', 'stage')->call('addSubrow')
            ->assertSee(__('reports_page.edit_subrows', ['n' => 2]))->assertSee(__('reports_page.sentence_some'));
        $page->set('draft.subrows.0.field', 'donor')
            ->call('addCondition', 'where')->set('draft.where.groups.0.items.0.subject', 'stage')
            ->assertSet('draft.where.groups.0.items.0.op', 'in')
            ->set('draft.where.groups.0.items.0.values', ['full'])
            ->assertSee(__('reports_page.sentence_some_n', ['count' => 1]))
            ->call('addCondition', 'where', 0)->set('draft.where.groups.0.items.1.subject', '@loan')
            ->assertSet('draft.where.groups.0.items.1.op', 'has')
            ->set('draft.where.groups.0.join', 'or')
            ->call('applyEdit')->assertSet('draftError', null)->assertSet('editing', null);
        $item = $page->get('pages')[$p]['items'][0];
        $this->assertSame([['field' => 'donor']], $item['data']['subrows']);
        $this->assertSame(['join' => 'and', 'groups' => [['join' => 'or', 'items' => [
            ['field' => 'stage', 'op' => 'in', 'values' => ['full']], ['relation' => 'loan', 'op' => 'has'],
        ]]]], $item['data']['where']);

        // Computed: two label columns, the subtotals, and the OR count as the total.
        $table = collect($this->elements($this->preview([$page->get('pages')[$p]])))->first(fn ($e) => $e instanceof Table);
        $this->assertSame([__('hc.stage'), __('hc.donor')], array_slice($table->headers, 0, 2));
        $expected = $this->projects()->where(fn ($q) => $q->where('application_stage', 'full')
            ->orWhereExists(fn ($l) => $l->from('loans as l')->whereColumn('l.project_id', 'p.id')->whereNull('l.deleted_at')))->count();
        $this->assertSame($expected, $table->total[2]);
        $subtotals = array_filter($table->rows, fn ($r) => $r[1] === '' && str_starts_with((string) $r[0], 'Total '));
        $this->assertNotEmpty($subtotals);
        $this->assertSame($expected, array_sum(array_map(fn ($r) => $r[2], $subtotals)));

        // A chart keeps one row field: said in the form and refused when applied.
        $page->call('editItem', 0)->set('draft.kind', 'bar')->assertSee(__('reports_page.edit_chart_one_row'))
            ->call('applyEdit')->assertSet('draftError', __('reports_page.edit_chart_one_row'));
        $page->call('removeSubrow', 0)->call('applyEdit')->assertSet('draftError', null);
        $this->assertSame('chart', $page->get('pages')[$p]['items'][0]['type']);
        $this->assertArrayNotHasKey('subrows', $page->get('pages')[$p]['items'][0]['data']);
        // The conditions stayed as they were (untouched by the edit).
        $this->assertSame($item['data']['where'], $page->get('pages')[$p]['items'][0]['data']['where']);

        // Arabic: the same form in Arabic.
        app()->setLocale('ar');
        $arabic = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        [$p, $j] = $this->itemIndex($arabic->get('pages'), fn ($i) => $i['type'] === 'table');
        $arabic->call('selectPage', $p)->call('editItem', $j)->call('addSubrow')->call('addCondition', 'where')
            ->assertSee(__('reports_page.edit_subrows', ['n' => 2]))->assertSee(__('reports_page.condition_choose'))->assertSee(__('reports_page.add_condition_group'));
    }

    // ---------------------------------------------------------------- 4. the values of value groups

    public function test_value_groups_are_edited_a_value_in_one_group_only_and_the_rest_keep_their_rows(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'blank')
            ->set('question', 'number of projects by status')->set('questionKind', 'table')->call('ask');
        $p = $page->get('current');
        $current = DB::table('project_state_history as h')->join('projects as p', 'p.id', '=', 'h.project_id')->whereNull('p.deleted_at')
            ->where('h.is_current', true)->whereNull('h.deleted_at')->whereNotNull('h.project_state_id')
            ->selectRaw('h.project_state_id as s, COUNT(*) as n')->groupBy('h.project_state_id')->orderByDesc('n')->orderBy('h.project_state_id')->pluck('n', 's');
        $this->assertGreaterThanOrEqual(3, $current->count());
        [$a, $b, $c] = array_map('strval', $current->keys()->take(3)->all());
        $labels = (new ProjectsDataset)->field('state')->options();

        $page->call('editItem', 0)->call('addGroup', 'rows')->assertSee(__('reports_page.edit_groups'))
            ->set('draft.rows.groups.0.label', 'First two')->set('draft.rows.groups.0.values', [$a, $b])
            ->call('addGroup', 'rows')->set('draft.rows.groups.1.values', [$a])
            ->call('applyEdit')
            ->assertSet('draftError', __('reports_page.edit_invalid').' '.__('reports_page.reason_group_value_twice', ['n' => 2, 'value' => $labels[$a]]));
        $page->set('draft.rows.groups.1.values', [])->call('applyEdit')
            ->assertSet('draftError', __('reports_page.edit_invalid').' '.__('reports_page.reason_group_empty', ['n' => 2]));
        $page->set('draft.rows.groups.1.values', [$c])->set('draft.rows.groups.1.label', 'Third')->call('applyEdit')->assertSet('draftError', null);
        $groups = $page->get('pages')[$p]['items'][0]['data']['rows']['groups'];
        $this->assertSame([['label' => 'First two', 'values' => [(int) $a, (int) $b]], ['label' => 'Third', 'values' => [(int) $c]]], $groups);

        $table = collect($this->elements($this->preview([$page->get('pages')[$p]])))->first(fn ($e) => $e instanceof Table);
        $byLabel = collect($table->rows)->mapWithKeys(fn ($r) => [$r[0] => $r[1]]);
        $this->assertSame((int) ($current[$a] + $current[$b]), $byLabel['First two']);
        $this->assertSame((int) $current[$c], $byLabel['Third']);
        foreach ($current->keys()->slice(3) as $other) {
            $this->assertSame((int) $current[$other], $byLabel[$labels[(string) $other]], 'A value in no group keeps its own row.');
        }
        $this->assertFalse($byLabel->has($labels[$a]));

        // Editing the values again: one group fewer, the value back on its own row.
        $page->call('editItem', 0)->call('removeGroup', 'rows', 1)->call('applyEdit')->assertSet('draftError', null);
        $this->assertCount(1, $page->get('pages')[$p]['items'][0]['data']['rows']['groups']);
    }

    // ---------------------------------------------------------------- 5. number cards and live numbers

    private function itemIndex(array $pages, \Closure $accept): array
    {
        foreach ($pages as $p => $page) {
            foreach ($page['items'] ?? [] as $j => $item) {
                if ($accept($item)) {
                    return [$p, $j];
                }
            }
        }
        $this->fail('No such item.');
    }

    public function test_live_numbers_keep_their_keys_and_one_still_in_the_text_cannot_be_removed(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        [$p, $j] = $this->itemIndex($page->get('pages'), fn ($i) => $i['type'] === 'text' && array_column($i['numbers'] ?? [], 'key') === ['projects', 'partners']);
        $page->call('selectPage', $p)->call('editNumbers', $j)->assertSet('draft.mode', 'numbers')->assertSee(__('reports_page.numbers_edit_hint'));
        $this->assertSame(['projects', 'partners'], array_column($page->get('draft')['entries'], 'key'));

        // {{n:projects}} is in the text: refused, nothing removed.
        $page->call('removeEntry', 0)->assertSet('draftError', __('reports_page.number_in_use', ['key' => '{{n:projects}}']));
        $this->assertCount(2, $page->get('draft')['entries']);

        // A new number: the projects without a loan, with a key of its own; the old keys stay.
        $page->call('addEntry')->assertSet('draft.entries.2.key', 'n3')
            ->call('addCondition', 'entries.2.where')->set('draft.entries.2.where.groups.0.items.0.subject', '@loan')
            ->set('draft.entries.2.where.groups.0.items.0.op', 'has_not')
            ->call('applyEdit')->assertSet('draftError', null)->assertSet('editing', null);
        $item = $page->get('pages')[$p]['items'][$j];
        $this->assertSame(['projects', 'partners', 'n3'], array_column($item['numbers'], 'key'));
        $template = ReportTemplates::make('city_statistical', 'en')['pages'][$p]['items'][$j];
        $this->assertSame($template['numbers'][0], $item['numbers'][0], 'An untouched number is written back as it was.');

        // The text shows it.
        // X8.5b: written in the page (the text item takes the blocks shape), and shown there with its value.
        $page->call('setBlocks', $p, $j, [['kind' => 'p', 'text' => 'Without a loan: {{n:n3}}.']])->assertSet('error', null);
        $value = number_format($this->projects()->count() - $this->withLoan()->count());
        // Only the text changed: the page is not drawn again until the next request; its numbers are computed after the page.
        for ($i = 0; $i < 300 && preg_match('/data-fig="([a-f0-9]{32})"/', $page->html(), $m) === 1; $i++) {
            $page->call('loadFigure', $m[1])->call('$refresh');
        }
        $page->call('$refresh')->assertSee('data-key="n3">'.$value.'</span>', false);
        $text = collect($this->elements($this->preview([$page->get('pages')[$p]])))->first(fn ($e) => $e instanceof Text);
        $this->assertSame('Without a loan: '.$value.'.', $text->blocks[0]['text']);
        // Now {{n:n3}} is used and {{n:projects}} is not: the first may go, the new one may not.
        $page->call('editNumbers', $j)->call('removeEntry', 0)->assertSet('draftError', null);
        $page->call('removeEntry', 1)->assertSet('draftError', __('reports_page.number_in_use', ['key' => '{{n:n3}}']));
        $page->call('applyEdit')->assertSet('draftError', null);
        $this->assertSame(['partners', 'n3'], array_column($page->get('pages')[$p]['items'][$j]['numbers'], 'key'));
        $page->set('name', 'numbers')->call('save')->assertSet('error', null);
    }

    public function test_number_cards_are_added_renamed_measured_with_conditions_and_removed(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ReportsPage::class)->call('startTemplate', 'city_statistical');
        [$p, $j] = $this->itemIndex($page->get('pages'), fn ($i) => $i['type'] === 'cards' && count($i['cards'] ?? []) === 4);
        $before = $page->get('pages')[$p]['items'][$j]['cards'];
        $page->call('selectPage', $p)->call('editNumbers', $j)->assertSee(__('reports_page.edit_cards'))
            ->set('draft.entries.0.label', 'With a loan')
            ->call('addCondition', 'entries.0.where')->set('draft.entries.0.where.groups.0.items.0.subject', '@loan')
            ->call('removeEntry', 3)
            ->call('addEntry')->set('draft.entries.3.label', 'Beneficiaries in all')->set('draft.entries.3.type', 'sum')
            ->assertSet('draft.entries.3.field', 'beneficiaries')
            ->call('applyEdit')->assertSet('draftError', null);
        $cards = $page->get('pages')[$p]['items'][$j]['cards'];
        $this->assertSame(['With a loan', $before[1]['label'], $before[2]['label'], 'Beneficiaries in all'], array_column($cards, 'label'));
        $this->assertSame($before[1], $cards[1]);

        $values = collect($this->elements($this->preview([$page->get('pages')[$p]])))->filter(fn ($e) => $e instanceof Cards)
            ->flatMap(fn (Cards $e) => $e->cards)->mapWithKeys(fn ($c) => [$c->label => $c->value]);
        $this->assertSame($this->withLoan()->count(), $values['With a loan']);
        $applicants = DB::table('project_applicants as a')->join('projects as p', 'p.id', '=', 'a.project_id')->whereNull('p.deleted_at')->whereNull('a.deleted_at')->count();
        $this->assertSame($applicants, $values['Beneficiaries in all']);

        // A cards block keeps at least one card.
        $page->call('editNumbers', $j);
        foreach ([3, 2, 1] as $i) {
            $page->call('removeEntry', $i);
        }
        $page->call('removeEntry', 0)->assertSet('draftError', __('reports_page.cards_count', ['max' => ReportDefinition::MAX_CARDS]));

        // Someone else's shared report: no editing of its numbers.
        $report = app(ReportStore::class)->create($this->admin, 'shared numbers', 'city_statistical', [], $page->get('pages'));
        app(ReportStore::class)->share($this->admin, $report->id);
        $reader = $this->account('report.numbers.reader', 'data-entry');
        Livewire::actingAs($reader)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)
            ->assertSet('own', false)->call('selectPage', $p)->assertDontSee(__('reports_page.edit_cards'))
            ->call('editNumbers', $j)->assertSet('editing', null);
    }

    // ---------------------------------------------------------------- a definition saved before these changes

    public function test_an_old_shape_definition_still_loads_computes_and_survives_an_untouched_edit(): void
    {
        $funded = ['field' => 'funded', 'op' => 'in', 'values' => ['funded']];
        $old = [
            ['type' => 'cover', 'title' => 'Old report'],
            ['type' => 'page', 'title' => 'Old page', 'items' => [
                ['type' => 'text', 'paragraphs' => ['Funded: {{n:f}}.'], 'numbers' => [['key' => 'f', 'data' => ['source' => 'projects', 'measures' => [['type' => 'count']], 'filters' => [$funded]]]]],
                ['type' => 'cards', 'cards' => [['label' => 'Full applications', 'data' => ['source' => 'projects', 'measures' => [['type' => 'count']], 'filters' => [['field' => 'stage', 'op' => 'in', 'values' => ['full']]]]]]],
                ['type' => 'table', 'title' => 'By stage', 'data' => ['source' => 'projects', 'rows' => ['field' => 'stage'],
                    'measures' => [['key' => 'all', 'type' => 'count'], ['key' => 'funded', 'type' => 'count', 'filters' => [$funded]]]]],
            ]],
        ];
        $report = app(ReportStore::class)->create($this->admin, 'old shape', null, [], $old);
        $this->assertSame($old, $report->fresh()->pages, 'Stored as given.');

        $page = Livewire::actingAs($this->admin)->withQueryParams(['r' => (string) $report->id])->test(ReportsPage::class)->assertSet('pages', $old);
        $document = $this->preview($page->get('pages'));
        $elements = collect($this->elements($document));
        $fundedCount = (int) $this->table(new ProjectsDataset, ['rows' => 'stage', 'filters' => [$funded], 'measures' => [['key' => 'n', 'type' => 'count']]])
            ->pivot(0, true)['grand']['n']['value'];
        $this->assertGreaterThan(0, $fundedCount);
        $this->assertSame('Funded: '.number_format($fundedCount).'.', $elements->first(fn ($e) => $e instanceof Text)->paragraphs[0]);
        $this->assertSame($this->projects()->where('application_stage', 'full')->count(), $elements->first(fn ($e) => $e instanceof Cards)->cards[0]->value);
        $table = $elements->first(fn ($e) => $e instanceof Table);
        $this->assertSame($this->projects()->count(), $table->total[1]);
        $this->assertSame($fundedCount, $table->total[2]);
        $this->assertSame(['By stage'], [$table->title]);
        $direct = $this->projects()->selectRaw('application_stage as s, COUNT(*) as n')->groupBy('application_stage')->pluck('n', 's');
        $stages = (new ProjectsDataset)->field('stage')->options();
        foreach ($direct as $stage => $n) {
            $label = $stage === '' ? __('report_builder.not_set') : ($stages[$stage] ?? $stage);
            $this->assertSame((int) $n, collect($table->rows)->firstWhere(0, $label)[1]);
        }

        // Opening every editor and applying without a change writes every item back exactly as it was.
        $page->call('selectPage', 1)->call('editItem', 2)->call('applyEdit')->assertSet('draftError', null)
            ->call('editNumbers', 0)->call('applyEdit')->assertSet('draftError', null)
            ->call('editNumbers', 1)->call('applyEdit')->assertSet('draftError', null);
        $this->assertSame($old[1]['items'][2], $page->get('pages')[1]['items'][2]);
        $this->assertSame(['f'], array_column($page->get('pages')[1]['items'][0]['numbers'], 'key'));
        $this->assertSame($old[1]['items'][0]['numbers'][0]['data']['filters'], $page->get('pages')[1]['items'][0]['numbers'][0]['data']['filters']);
        $this->assertSame($old[1]['items'][1]['cards'][0]['label'], $page->get('pages')[1]['items'][1]['cards'][0]['label']);
        $this->assertSame($old[1]['items'][1]['cards'][0]['data']['filters'], $page->get('pages')[1]['items'][1]['cards'][0]['data']['filters']);
        $this->assertSame($document->pages[1]->elements[0]->paragraphs ?? null, $this->preview($page->get('pages'))->pages[1]->elements[0]->paragraphs ?? null);
    }
}
