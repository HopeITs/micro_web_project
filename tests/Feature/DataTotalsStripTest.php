<?php

namespace Tests\Feature;

use App\Livewire\ExplorePage;
use App\Models\WebAccount;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** 11 Dec 2026 (owner): each source shows only its own figures, and ticked rows can be added up. */
class DataTotalsStripTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        $this->actingAs(WebAccount::where('username', 'role.administrator')->firstOrFail());
        app()->forgetInstance(CityContext::class);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));
    }

    public function test_the_projects_page_shows_project_figures_and_no_loan_money(): void
    {
        $page = Livewire::test(ExplorePage::class)->set('source', 'projects')
            ->assertSeeHtml('data-figures')->assertSeeHtml('data-reach="projects"')->assertSeeHtml('data-reach="beneficiaries"')
            ->assertDontSeeHtml('data-loan-totals');
        $this->assertStringNotContainsString(__('data.loans_in_usd'), $page->html());
        $this->assertStringNotContainsString(__('data.loans_unrated'), $page->html());
    }

    public function test_a_loan_list_shows_its_money_and_lets_rows_be_ticked_with_their_amounts(): void
    {
        $page = Livewire::test(ExplorePage::class)->set('source', 'search_loans')->assertSeeHtml('data-figures')->assertSeeHtml('data-pick>')->assertSeeHtml('data-picked');
        $html = $page->html();
        $this->assertDoesNotMatchRegularExpression('/data-reach="/', $html);
        // X17.2: the money of the ticked rows comes from the list's own query, by currency.
        $row = $page->viewData('rowsPage')->items()[0];
        $page->set('picked', [(string) $row->id])->call('pickedFigures');
        $this->assertMatchesRegularExpression('/SYP|USD|ل\.س/u', json_encode($page->effects['returns'][0], JSON_UNESCAPED_UNICODE));
    }
}
