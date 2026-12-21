<?php

namespace Tests\Feature;

use App\Livewire\DeskViewPin;
use App\Livewire\MyDesk;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\Desk\DeskArrangement;
use App\Services\Desk\DeskSummary;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** A saved analysis on "My desk": its small table follows the account's cities, and it can be added and removed. */
class MyDeskAnalysisTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $role): WebAccount
    {
        $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function analysis(WebAccount $who, string $name, string $dataset = 'search_loans', ?array $measure = null): SavedView
    {
        return SavedView::create(['account_id' => $who->id, 'dataset' => $dataset, 'kind' => 'report', 'name' => $name, 'columns' => null, 'is_shared' => false, 'is_default' => false,
            'spec' => ['filters' => [], 'rows' => ['field' => 'city'], 'measures' => [$measure ?? ['key' => 'm1', 'type' => 'sum', 'field' => 'amount']],
                'analyze' => ['sort' => '', 'dir' => 'desc', 'top' => 0, 'chart' => false]]]);
    }

    public function test_the_card_shows_money_by_currency_from_the_accounts_cities_only(): void
    {
        $me = $this->as('administrator');
        $city = (int) DB::table('cities')->orderBy('id')->value('id');
        $project = DB::table('loans')->where('city_id', $city)->whereNull('deleted_at')->value('project_id');
        DB::table('loans')->insert(['city_id' => $city, 'project_id' => $project, 'currency' => 'USD', 'amount' => 777,
            'returned_amount' => 777, 'installment_amount' => 100, 'created_at' => now(), 'updated_at' => now()]);
        $view = $this->analysis($me, 'Loans by city');

        $card = app(DeskSummary::class)->savedCards($me)[0];
        $this->assertSame(['SYP', 'USD'], array_column($card['tables'], 'currency'));
        $this->assertSame(['777'], $card['tables'][1]['total']);
        $this->assertLessThanOrEqual(5, count($card['tables'][0]['rows']));
        $this->assertStringContainsString('/analyze?view='.$view->id, $card['href']);
        Livewire::test(MyDesk::class)->call('loadCards')->assertSeeHtml('data-desk-analysis="USD"')->assertSee(__('desk.total'));

        DB::table('account_city_capabilities')->where('account_id', $me->id)->where('city_id', '<>', $city)->update(['revoked_at' => now()]);
        $this->assertCount(1, app(DeskSummary::class)->savedCards($me)[0]['tables'][0]['rows']);
        DB::table('account_city_capabilities')->where('account_id', $me->id)->update(['revoked_at' => now()]);
        $this->assertSame([], app(DeskSummary::class)->savedCards($me)[0]['tables']);
    }

    public function test_a_view_is_removed_added_and_kept_past_the_first_items(): void
    {
        $me = $this->as('administrator');
        $views = [];
        foreach (range(1, DeskSummary::SAVED_LIMIT + 1) as $i) {
            $views[] = $this->analysis($me, "A$i", 'projects', ['key' => 'm1', 'type' => 'count']);
        }
        [$first, $last] = [$views[0]->id, end($views)->id];
        $desk = app(DeskArrangement::class);
        $this->assertTrue($desk->hasView($me, $first));
        $this->assertFalse($desk->hasView($me, $last));

        Livewire::test(DeskViewPin::class, ['viewId' => $last])->call('toggle')->assertSee(__('desk.view_full', ['count' => DeskSummary::SAVED_LIMIT]));
        Livewire::test(DeskViewPin::class, ['viewId' => $first])->assertSee(__('desk.pinned'))->call('toggle')->assertSee(__('desk.pin'));
        $this->assertFalse($desk->hasView($me, $first));
        Livewire::test(DeskViewPin::class, ['viewId' => $last])->call('toggle')->assertSee(__('desk.pinned'));
        $desk->preset($me, 'numbers');
        $this->assertTrue($desk->hasView($me, $last));
        $this->assertContains($last, array_column(app(DeskSummary::class)->savedCards($me), 'id'));
    }

    public function test_another_accounts_view_cannot_be_added(): void
    {
        $other = WebAccount::where('username', 'role.financial')->firstOrFail();
        $view = $this->analysis($other, 'Theirs');
        $me = $this->as('administrator');
        Livewire::test(DeskViewPin::class, ['viewId' => $view->id])->assertDontSeeHtml('data-desk-view-pin')->call('toggle')->assertStatus(404);
        $this->assertFalse(app(DeskArrangement::class)->addView($me, $view->id));
    }
}
