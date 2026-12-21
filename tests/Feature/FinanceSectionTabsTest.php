<?php

namespace Tests\Feature;

use App\Livewire\PivotWorkbench;
use App\Models\WebAccount;
use App\Support\SmartSearch;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** «القروض والأقساط»: one menu item with two tabs and «تحليل» (W4: «البحث الذكي» on the open tab's source). */
class FinanceSectionTabsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_a_finance_reader_gets_the_two_tabs_and_the_analyze_button(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        foreach (['loans' => 'search_loans', 'payments' => 'installments'] as $path => $source) {
            $html = $this->get(route('finance.'.$path, ['locale' => 'ar']))->assertOk()->assertSee(__('finance.section.title', [], 'ar'))->getContent();
            foreach (['finance.loans', 'finance.payments'] as $tab) {
                $this->assertStringContainsString(route($tab, ['locale' => 'ar']), $html);
            }
            $this->assertStringContainsString(e(route('analyze', ['locale' => 'ar', 'ds' => $source])), $html);
        }
        $this->get(route('finance.analysis', ['locale' => 'en']))->assertRedirect(route('analyze', ['locale' => 'en', 'ds' => 'search_loans']));
        $this->get(route('analyze', ['locale' => 'en', 'ds' => 'search_loans']))->assertSeeLivewire(PivotWorkbench::class);
    }

    public function test_a_role_without_finance_never_reads_the_loans_in_smart_search(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.guest')->firstOrFail());
        $this->get(route('finance.loans', ['locale' => 'ar']))->assertForbidden();
        $this->assertNull(SmartSearch::analyzeUrl(auth()->user(), 'search_loans'));
    }
}
