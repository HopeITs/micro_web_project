<?php

namespace Tests\Feature;

use App\Livewire\PivotWorkbench;
use App\Models\WebAccount;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** «القروض والأقساط»: one menu item with three tabs; the analysis tab is refused to a role without finance. */
class FinanceSectionTabsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_a_finance_reader_gets_the_three_tabs_and_one_menu_item(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.financial')->firstOrFail());
        foreach (['loans', 'payments', 'finance.analysis'] as $path) {
            $url = route(str_contains($path, '.') ? $path : 'finance.'.$path, ['locale' => 'ar']);
            $html = $this->get($url)->assertOk()->assertSee(__('finance.section.title', [], 'ar'))->getContent();
            foreach (['finance.loans', 'finance.payments', 'finance.analysis'] as $tab) {
                $this->assertStringContainsString(route($tab, ['locale' => 'ar']), $html);
            }
        }
        $this->get(route('finance.analysis', ['locale' => 'en']))->assertSeeLivewire(PivotWorkbench::class);
    }

    public function test_a_role_without_finance_is_refused_the_analysis_tab(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.guest')->firstOrFail());
        $this->get(route('finance.analysis', ['locale' => 'ar']))->assertForbidden();
    }
}
