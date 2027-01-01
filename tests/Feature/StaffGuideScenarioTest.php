<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\Search\GlobalSearch;
use App\Support\StaffGuide;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

/** The staff guide on the site: every signed-in role reads it, and it only leads to screens that role may open. */
class StaffGuideScenarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_role_reads_the_guide_and_its_links_open(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->get('/ar/guide')->assertRedirect();

        foreach (['administrator', 'financial', 'legal', 'data-entry', 'logistics', 'media', 'guest', 'national_viewer', 'monitoring', 'communication'] as $role) {
            $account = WebAccount::where('username', 'role.'.$role)->firstOrFail();
            $this->actingAs($account);
            foreach (['ar', 'en'] as $locale) {
                $page = $this->get("/$locale/guide")->assertOk()->assertSee('data-guide-link', false)->assertDontSee('guide.');
                $this->assertSame(count(__('guide.tasks')), substr_count($page->getContent(), 'data-guide-task='));
            }
            $screens = StaffGuide::screens($account);
            $this->assertNotEmpty($screens, $role);
            foreach ($screens as $screen) {
                $this->assertLessThan(400, $this->get($screen['url'])->getStatusCode(), $role.' '.$screen['old']);
            }
        }

        $guest = array_column(StaffGuide::screens(WebAccount::where('username', 'role.guest')->firstOrFail()), 'old');
        $this->assertNotContains('Users', $guest);
        $this->assertNotContains('Loans & Payments', $guest);
        $this->assertContains('Users', array_column(StaffGuide::screens(WebAccount::where('username', 'role.administrator')->firstOrFail()), 'old'));
    }

    public function test_the_search_box_finds_the_guide(): void
    {
        $this->seed(DatabaseSeeder::class);
        $account = WebAccount::where('username', 'role.guest')->firstOrFail();
        $this->actingAs($account);
        app()->setLocale('ar');
        $found = app(GlobalSearch::class)->search($account, 'دليل');
        $this->assertStringContainsString('/ar/guide', json_encode($found, JSON_UNESCAPED_SLASHES));
    }

    public function test_both_languages_hold_the_same_entries(): void
    {
        $keys = fn (string $locale) => array_keys(Arr::dot(Arr::except(require lang_path($locale.'/guide.php'), ['try'])));
        $this->assertSame($keys('ar'), $keys('en'));
    }
}
