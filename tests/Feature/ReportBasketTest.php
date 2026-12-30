<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Livewire\PivotWorkbench;
use App\Livewire\ReportsPage;
use App\Models\Report;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use App\Services\Reports\Saved\ReportBasket;
use App\Services\Reports\Saved\ReportStore;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * X16 "+ to the report" and «تقريري»: results collect in the account's report basket (an ordinary saved report) without leaving the
 * analysis; the basket screen orders them, changes their shape, comments, removes, names and downloads them.
 */
class ReportBasketTest extends TestCase
{
    use RefreshDatabase;

    private WebAccount $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('ar');
        $this->admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->actingAs($this->admin);
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    private function basket(): Report
    {
        return Report::query()->where('account_id', $this->admin->id)->where('template_key', ReportBasket::KEY)->sole();
    }

    /** @return list<array> the result pages of the basket */
    private function results(): array
    {
        return array_values(ReportBasket::results($this->basket()->pages));
    }

    public function test_adding_stays_on_the_screen_and_collects_results_in_one_saved_report(): void
    {
        $pivot = Livewire::test(PivotWorkbench::class)->call('addToBasket')->assertSet('error', null)->assertNoRedirect()
            ->assertDispatched('basket-added', count: 1);
        $pivot->call('addToBasket')->assertNoRedirect()->assertDispatched('basket-added', count: 2);
        $pivot->assertSee('data-basket-link', false);
        Livewire::test(ExplorePage::class)->call('addToBasket')->assertNoRedirect()->assertDispatched('basket-added', count: 3);

        $basket = $this->basket();
        $this->assertSame('cover', $basket->pages[0]['type']);
        $this->assertCount(3, $this->results());
        $this->assertSame(3, app(ReportBasket::class)->count($this->admin));
        $this->assertSame('table', $this->results()[0]['items'][0]['type']);
        $json = json_encode($basket->pages);
        $this->assertStringNotContainsString('national', $json);
        $this->assertStringNotContainsString('mobile', $json);
        $this->assertNull(session(ExplorePage::DOCUMENT_KEY)); // nothing waits for the long editor
    }

    public function test_the_basket_screen_orders_reshapes_comments_removes_and_names(): void
    {
        $pivot = Livewire::test(PivotWorkbench::class)->call('addToBasket');
        Livewire::test(ExplorePage::class)->call('addToBasket');
        [$first, $second] = $this->results();

        $page = Livewire::test(ReportsPage::class, ['mine' => true])->assertSet('reportId', $this->basket()->id)->assertSee('data-format="docx"', false)
            ->assertSee('data-basket-new', false);
        $indexes = array_keys(ReportBasket::results($this->basket()->pages));
        $page->call('movePage', $indexes[0], 1)->assertSet('error', null);
        $this->assertSame([$second['title'], $first['title']], array_column($this->results(), 'title'));
        $page->call('reorder', [0, ...array_reverse($indexes)]);
        $this->assertSame([$first['title'], $second['title']], array_column($this->results(), 'title'));

        $page->call('setKind', $indexes[0], 0, 'pie')->assertSet('error', null);
        $this->assertSame(['chart', 'pie'], [$this->results()[0]['items'][0]['type'], $this->results()[0]['items'][0]['chart']]);
        $page->call('setKind', $indexes[0], 0, 'number')->assertSet('error', null);
        $this->assertSame('cards', $this->results()[0]['items'][0]['type']);
        $page->call('setKind', $indexes[0], 0, 'table');
        $this->assertSame('table', $this->results()[0]['items'][0]['type']);

        $page->call('setComment', $indexes[0], 0, 'زيادة واضحة هذا العام');
        $this->assertSame(['type' => 'note', 'text' => 'زيادة واضحة هذا العام'], $this->results()[0]['items'][1]);
        $page->call('setComment', $indexes[0], 0, 'الرقم 0991234567')->assertNotSet('error', null); // a mobile number is refused
        $this->assertSame('زيادة واضحة هذا العام', $this->results()[0]['items'][1]['text']);
        $page->call('setComment', $indexes[0], 0, '  ');
        $this->assertCount(1, $this->results()[0]['items']);

        $page->set('name', 'تقرير الربع الأول');
        $this->assertSame('تقرير الربع الأول', $this->basket()->name);
        $this->assertSame('تقرير الربع الأول', $this->basket()->pages[0]['title']);

        $page->call('removePage', $indexes[1]);
        $this->assertCount(1, $this->results());

        // A new basket; the old one stays among the person's reports.
        $page->call('startNew')->assertSee(__('reports_page.first_result'));
        $this->assertSame(2, Report::query()->where('account_id', $this->admin->id)->count());
        $this->assertSame(0, app(ReportBasket::class)->count($this->admin));
    }

    public function test_another_persons_basket_is_never_shown_or_changed(): void
    {
        $other = app(AccountProvisioner::class)->createPlain('other.owner', 'other.owner@hcsyria.org', Hash::make(bin2hex(random_bytes(8))), 'test:x');
        app(AccessRoles::class)->assign($other, (int) DB::table('cities')->orderBy('id')->value('id'), 'administrator', 'test:x');
        $theirs = app(ReportBasket::class)->start($other);
        DB::table('reports')->where('id', $theirs->id)->update(['is_shared' => true]);

        Livewire::test(ReportsPage::class, ['mine' => true])->assertSet('reportId', null)->assertSee(__('basket.empty_title'));
        $this->assertSame(1, Report::query()->count());
    }

    public function test_an_account_without_the_reports_permission_cannot_open_it(): void
    {
        $this->get(route('reports.basket', ['locale' => 'ar']))->assertOk()->assertSee(__('basket.empty_title'));
        $this->app->instance(ReportStore::class, new class
        {
            public function allowed(): bool
            {
                return false;
            }
        });
        $this->get(route('reports.basket', ['locale' => 'ar']))->assertForbidden();
        Livewire::test(PivotWorkbench::class)->call('addToBasket')->assertForbidden();
    }
}
