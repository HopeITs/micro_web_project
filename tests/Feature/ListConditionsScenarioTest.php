<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\PivotWorkbench;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\Saved\ReportBasket;
use App\Support\CityContext;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\InstallmentsDataset;
use App\Support\Datasets\PeopleDataset;
use App\Support\Datasets\ProjectsDataset;
use App\Support\Datasets\ReportSpec;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X16: the AND / OR conditions of the analysis on the record lists too: the values inside related records, the applicant or a partner or
 * their family on the requests (never repeating a row or an amount), the same rows as a list and as totals, the rights and the cities, and
 * the conditions in saved views, the report basket and the downloads.
 */
class ListConditionsScenarioTest extends TestCase
{
    use RefreshDatabase;

    private WebAccount $admin;

    private object $project;

    /** @var array{owner: int, partners: list<int>, members: list<int>} */
    private array $people;

    private int $loss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('ar');
        $this->admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->signIn($this->admin);

        // One project with its owner, two partners and two family members of the owner; the partners and the members have the same loss.
        $this->project = DB::table('projects as p')->join('project_applicants as a', 'a.project_id', '=', 'p.id')->whereNull('p.deleted_at')
            ->where('p.city_id', $this->city('ALP'))->whereExists(fn ($q) => $q->from('loans as l')->join('loan_installments as i', 'i.loan_id', '=', 'l.id')
            ->whereColumn('l.project_id', 'p.id')->whereNull('l.deleted_at')->whereNull('i.deleted_at'))->orderBy('p.id')->first(['p.id', 'p.city_id', 'a.person_id']);
        DB::table('person_losses')->delete();
        $this->loss = (int) DB::table('loss_types')->orderBy('id')->value('id');
        $family = (int) DB::table('families')->insertGetId(['city_id' => $this->project->city_id, 'family_number' => 990001, ...$this->times()]);
        $partners = [$this->person(), $this->person()];
        $members = [$this->person(), $this->person()];
        foreach ($partners as $id) {
            DB::table('project_applicants')->insert(['city_id' => $this->project->city_id, 'project_id' => $this->project->id, 'person_id' => $id, 'role' => 'شريك', ...$this->times()]);
            $this->lose($id);
        }
        foreach ($members as $id) {
            DB::table('family_members')->insert(['city_id' => $this->project->city_id, 'family_id' => $family, 'person_id' => $id, 'provider_person_id' => $this->project->person_id, ...$this->times()]);
        }
        $this->people = ['owner' => (int) $this->project->person_id, 'partners' => $partners, 'members' => $members];
    }

    private function times(): array
    {
        return ['created_at' => now(), 'updated_at' => now()];
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function person(): int
    {
        return (int) DB::table('people')->insertGetId(['city_id' => $this->project->city_id, 'first_name' => 'تجربة', 'last_name' => 'شرط', 'sex' => 'female', ...$this->times()]);
    }

    private function lose(int $person): void
    {
        DB::table('person_losses')->insert(['person_id' => $person, 'loss_type_id' => $this->loss, 'city_id' => $this->project->city_id, ...$this->times()]);
    }

    private function signIn(WebAccount $account): void
    {
        $this->actingAs($account);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    private function account(string $username, string $role): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain($username, $username.'@hcsyria.org', Hash::make(bin2hex(random_bytes(8))), 'test:conditions');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]);
        app(AccessRoles::class)->assign($account, $this->city('ALP'), $role, 'test:conditions');

        return $account->fresh();
    }

    private function tree(array ...$items): array
    {
        return ['join' => 'and', 'groups' => [['join' => 'and', 'items' => array_values($items)]]];
    }

    private function follow($component)
    {
        $url = (string) $component->effects['redirect'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $followed = Livewire::withQueryParams($query)->test(str_contains($url, '/analyze') ? PivotWorkbench::class : ExplorePage::class);
        Livewire::withQueryParams([]);

        return $followed;
    }

    private function total($page): int
    {
        return $page->viewData('rowsPage')->total();
    }

    public function test_several_partners_or_relatives_never_repeat_a_request_or_its_amount(): void
    {
        $loss = ['relation' => 'loss', 'op' => 'has', 'values' => [$this->loss]];
        $sums = function (?array $where) {
            $table = app(ReportQuery::class)->table($this->admin, new ProjectsDataset, ReportSpec::fromArray(array_filter([
                'rows' => 'stage', 'where' => $where, 'measures' => [['key' => 'n', 'type' => 'count'], ['key' => 's', 'type' => 'sum', 'field' => 'beneficiaries']]])));
            $grand = $table->isEmpty() ? null : $table->pivot(0, true)['grand'];

            return $grand === null ? [0.0, 0.0] : [(float) $grand['n']['value'], (float) $grand['s']['value']];
        };
        $amount = (float) DB::table('project_applicants')->where('project_id', $this->project->id)->whereNull('deleted_at')->count(); // its beneficiaries

        // Two partners with the loss: one request, its number once. Nobody of the family has it yet.
        $this->assertSame([1.0, $amount], $sums($this->tree($loss)));
        $this->assertSame([0.0, 0.0], $sums($this->tree([...$loss, 'who' => 'family'])));
        array_map($this->lose(...), $this->people['members']);
        $this->assertSame([1.0, $amount], $sums($this->tree([...$loss, 'who' => 'family'])));

        // "Has not" is exactly the rest, in rows and in money; another kind of loss does not count.
        [$all, $with, $without] = [$sums(null), $sums($this->tree($loss)), $sums($this->tree([...$loss, 'op' => 'has_not']))];
        $this->assertSame($all[0], $with[0] + $without[0]);
        $this->assertEqualsWithDelta($all[1], $with[1] + $without[1], 0.01);
        $other = (int) DB::table('loss_types')->where('id', '!=', $this->loss)->value('id');
        $this->assertSame(0.0, $sums($this->tree([...$loss, 'values' => [$other]]))[0]);

        // Money: the instalments of the request, each amount once, though two partners meet the condition.
        $expected = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->where('l.project_id', $this->project->id)
            ->whereNull('i.deleted_at')->whereNull('l.deleted_at')->selectRaw('COUNT(*) n, SUM(i.amount) s')->first();
        $table = app(ReportQuery::class)->table($this->admin, new InstallmentsDataset, ReportSpec::fromArray(['rows' => 'city', 'where' => $this->tree($loss),
            'measures' => [['key' => 'n', 'type' => 'count'], ['key' => 's', 'type' => 'sum', 'field' => 'amount']]]));
        $slices = array_map(fn ($i) => $table->pivot($i, true)['grand'], array_keys($table->slices));
        $this->assertEquals($expected->n, array_sum(array_map(fn ($g) => $g['n']['value'], $slices)));
        $this->assertEqualsWithDelta((float) $expected->s, array_sum(array_map(fn ($g) => $g['s']['value'], $slices)), 0.01);

        // A deleted partner no longer answers for the request.
        DB::table('project_applicants')->whereIn('person_id', $this->people['partners'])->update(['deleted_at' => now()]);
        $this->assertSame(0.0, $sums($this->tree($loss))[0]);
    }

    public function test_the_list_and_the_summary_count_the_same_rows_with_the_same_conditions(): void
    {
        $page = Livewire::test(ExplorePage::class);
        $all = $this->total($page);
        $page->call('addConditionGroup', '@loss')->assertSee(__('pivot.who_family'))->call('toggleConditionValue', 0, 0, (string) $this->loss);
        $this->assertSame(1, $this->total($page));
        $this->assertGreaterThan(1, $all);
        $page->assertSee('data-conditions-chip', false);

        // «تلخيص», the same condition and number; back to «سجلات» the same row.
        $pivot = $this->follow($page->call('toSummary'));
        $pivot->assertSet('conditions', $page->get('conditions'));
        $this->assertSame(1, $pivot->viewData('head')['total']);
        $this->assertSame(1.0, (float) $pivot->viewData('slices')[0]['grand']['m1']['value']);
        $back = $this->follow($pivot->call('setMode', 'records'));
        $this->assertSame(1, $this->total($back));

        // The family instead of the applicant and partners: none; clearing brings every row back.
        $back->call('setConditionWho', 0, 0, 'family');
        $this->assertSame(0, $this->total($back));
        $this->assertSame($all, $this->total($back->call('clearConditions')));

        // People: a person's own records.
        $people = Livewire::test(ExplorePage::class)->set('source', 'people')->call('addConditionGroup', '@loss');
        $this->assertSame(2, $this->total($people));
        $pivot = $this->follow($people->call('toSummary'));
        $this->assertSame(2, $pivot->viewData('head')['total']);
    }

    public function test_every_relation_runs_on_requests_and_people_with_a_value_and_for_the_family(): void
    {
        foreach ([new ProjectsDataset, new PeopleDataset] as $dataset) {
            $table = $dataset->key();
            $base = DB::table($table)->whereNull('deleted_at')->count();
            foreach ($dataset->relations() as $key => $relation) {
                $values = $relation['value'] === null ? [] : ($relation['value']->hasOptions() ? array_slice(array_keys($relation['value']->options()), 0, 1) : ['10', '90']);
                foreach ($relation['who'] ? ['applicant', 'family'] : [null] as $who) {
                    $counts = [];
                    foreach (['has', 'has_not'] as $op) {
                        $where = $this->tree(array_filter(['relation' => $key, 'op' => $op, 'values' => $values, 'who' => $who]));
                        $this->assertSame([], Conditions::errors($dataset, $where), $table.' '.$key);
                        $query = $dataset->query(DB::table('cities')->pluck('id')->map(fn ($id) => (int) $id)->all());
                        Conditions::apply($query, $dataset, $where);
                        $counts[] = $query->count();
                    }
                    $this->assertSame($base, array_sum($counts), $table.' '.$key.' '.$who);
                }
            }
        }

        // An education level is found in the person's records and in their family row.
        $level = (int) DB::table('education_levels')->max('id');
        $count = fn () => $this->total(Livewire::test(ExplorePage::class)->set('source', 'people')->call('addConditionGroup', '@education')->call('toggleConditionValue', 0, 0, (string) $level));
        $before = $count();
        DB::table('family_members')->where('person_id', $this->people['members'][0])->update(['education_level_id' => $level]);
        DB::table('person_educations')->insert(['person_id' => $this->people['partners'][0], 'education_level_id' => $level, 'city_id' => $this->project->city_id, ...$this->times()]);
        $this->assertSame($before + 2, $count());
    }

    public function test_a_contact_a_name_or_a_relation_the_account_may_not_read_is_refused(): void
    {
        $dataset = new ProjectsDataset;
        foreach ([
            ['relation' => 'loan', 'op' => 'has', 'values' => [1]], ['relation' => 'loan', 'op' => 'has', 'who' => 'family'],
            ['relation' => 'person_sex', 'op' => 'has'], ['relation' => 'loss', 'op' => 'has', 'values' => ['1 OR 1=1']],
            ['relation' => 'loss', 'op' => 'has', 'who' => 'neighbour'], ['relation' => 'loss', 'op' => 'has', 'sql' => 'x'],
        ] as $item) {
            $this->assertNotSame([], Conditions::errors($dataset, $this->tree($item)), json_encode($item));
        }
        $page = Livewire::test(ExplorePage::class);
        foreach (['national_number', 'owner_mobile', 'mobile', 'beneficiary', '@national_number', 'city'] as $subject) {
            $page->call('addConditionGroup', $subject);
        }
        $this->assertSame([], $page->get('conditions')['groups']);

        // No finance rights: the loans are not offered, and a forged condition is dropped, on the screen and in the engine.
        $limited = $this->account('conditions.no.finance', 'communication');
        $this->signIn($limited);
        $this->assertArrayNotHasKey('loan', app(ReportItemEditor::class)->relations($limited, $dataset));
        $page = Livewire::test(ExplorePage::class)->call('addConditionGroup', '@loan')
            ->set('conditions', ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [['subject' => '@loan', 'op' => 'has', 'values' => [], 'from' => '', 'to' => '']]]]]);
        $this->assertSame([], $page->get('conditions')['groups']);
        $this->assertTrue(app(ReportQuery::class)->table($limited, $dataset, ReportSpec::fromArray(['rows' => 'stage', 'where' => $this->tree(['relation' => 'loan', 'op' => 'has_not'])]))->isEmpty());
    }

    public function test_another_city_stays_hidden_with_conditions(): void
    {
        $other = DB::table('projects')->whereNull('deleted_at')->where('city_id', $this->city('DAM'))->first(['id', 'city_id']);
        $owner = (int) DB::table('project_applicants')->where('project_id', $other->id)->value('person_id');
        DB::table('person_losses')->insert(['person_id' => $owner, 'loss_type_id' => $this->loss, 'city_id' => $other->city_id, ...$this->times()]);
        $count = fn () => $this->total(Livewire::test(ExplorePage::class)->call('addConditionGroup', '@loss'));
        $this->assertGreaterThanOrEqual(2, $count());

        $this->signIn($this->account('conditions.one.city', 'data-entry')); // ALP only
        $this->assertSame(1, $count());
    }

    public function test_saved_views_the_basket_and_the_downloads_keep_the_conditions(): void
    {
        $page = Livewire::test(ExplorePage::class)->call('addConditionGroup', '@loss')->call('toggleConditionValue', 0, 0, (string) $this->loss)
            ->call('saveView', 'خسائر');
        $view = SavedView::query()->where('account_id', $this->admin->id)->latest('id')->firstOrFail();
        $where = $this->tree(['relation' => 'loss', 'op' => 'has', 'values' => [(string) $this->loss]]);
        $this->assertEquals($where, $view->spec['where']);
        $opened = Livewire::test(ExplorePage::class)->call('applyView', $view->id);
        $this->assertSame(1, $this->total($opened));

        $opened->call('addToBasket')->assertDispatched('basket-added');
        $basket = json_encode(app(ReportBasket::class)->current($this->admin)?->pages ?? [], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('"relation":"loss"', $basket);

        $lines = function ($page): int {
            $body = $this->get($page->call('exportTable', 'csv')->effects['redirect'])->assertOk()->streamedContent();

            return count(array_filter(explode("\n", trim($body)))) - 1;
        };
        $this->assertSame(1, $lines($opened));
        $this->assertSame(2, $lines(Livewire::test(ExplorePage::class)->set('source', 'people')->call('addConditionGroup', '@loss')));
        $installments = Livewire::test(ExplorePage::class)->set('source', 'installments')->call('addConditionGroup', '@loss');
        $this->assertSame($this->total($installments), max(0, $lines($installments)));
    }
}
