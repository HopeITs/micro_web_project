<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * X10 T8: what the page carries for the phone's hand-off: the sign-out wipe (account id and confirm text on the logout form), the account-qualified
 * draft key of the online Kobo visit form, "Continue offline" on that form's banner, and the link from the Kobo page to the offline page.
 */
class OfflineHandoffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->withoutVite();
    }

    public function test_the_kobo_page_links_to_the_offline_page_in_both_languages(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.data-entry')->firstOrFail());
        foreach (['ar', 'en'] as $locale) {
            $this->get("/{$locale}/kobo")->assertOk()
                ->assertSee('href="'.route('offline.visits', ['locale' => $locale]).'"', false)
                ->assertSee(__('offline.page.link', [], $locale));
        }
    }

    public function test_the_layout_carries_what_the_sign_out_wipe_needs(): void
    {
        $account = WebAccount::where('username', 'role.data-entry')->firstOrFail();
        $this->actingAs($account);
        foreach (['ar', 'en'] as $locale) {
            $html = $this->get("/{$locale}/kobo")->assertOk()->getContent();
            $this->assertStringContainsString('data-offline-wipe', $html);
            $this->assertStringContainsString('data-account="'.(int) $account->id.'"', $html);
            $this->assertStringContainsString(e(__('offline.page.signout_confirm', [], $locale)), $html);
        }
    }

    public function test_the_new_visit_form_uses_the_account_qualified_draft_key_and_offers_continue_offline(): void
    {
        $account = WebAccount::where('username', 'role.data-entry')->firstOrFail();
        $this->actingAs($account);
        $project = (int) DB::table('projects')->orderBy('id')->value('id');
        $this->assertGreaterThan(0, $project);

        foreach (['ar', 'en'] as $locale) {
            $html = $this->get("/{$locale}/kobo/visits/new/{$project}")->assertOk()
                ->assertSee('data-draft-act="offline"', false)
                ->assertSee(__('offline.page.continue_offline', [], $locale))
                ->getContent();
            $this->assertStringContainsString('kobo-draft:'.(int) $account->id.':'.$project.':new', $html);
        }
    }
}
