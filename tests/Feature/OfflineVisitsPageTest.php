<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Tests\TestCase;

/**
 * X10 T6: the offline visits page. The service worker keeps a copy of it, so it holds interface strings only: no account name or
 * e-mail, no project or person, no CSRF token and no Livewire. Signed out it sends to the sign-in page.
 */
class OfflineVisitsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->withoutVite();
    }

    public function test_the_page_renders_in_both_languages_without_account_or_project_data(): void
    {
        $account = WebAccount::where('username', 'role.data-entry')->firstOrFail();
        $this->actingAs($account);
        $projects = DB::table('projects')->whereNotNull('name')->pluck('name')->map(fn ($n) => trim((string) $n))->filter(fn ($n) => mb_strlen($n) >= 4)->unique();
        $people = DB::table('people')->get(['first_name', 'last_name'])->map(fn ($p) => trim(($p->first_name ?? '').' '.($p->last_name ?? '')))->filter(fn ($n) => mb_strlen($n) >= 4)->unique();
        $this->assertNotEmpty($projects);
        $this->assertNotEmpty($people);

        // Livewire remembers "a component was rendered" for the whole test process; a real request starts clean.
        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;

        foreach (['ar' => 'rtl', 'en' => 'ltr'] as $locale => $dir) {
            $response = $this->get("/{$locale}/offline/visits")->assertOk()
                ->assertSee('dir="'.$dir.'"', false)
                ->assertSee('id="offline-strings"', false)
                ->assertSee(__('offline.page.title', [], $locale))
                ->assertSee(__('offline.page.send', [], $locale))
                ->assertSee(__('offline.page.intro', [], $locale))
                ->assertSee('class="fm-steps"', false)
                ->assertSee('data-form-bar', false);
            $html = $response->getContent();
            foreach (['username', 'email', 'display_name', 'name'] as $key) {
                $value = (string) $account->getAttribute($key);
                if ($value !== '') {
                    $this->assertStringNotContainsString($value, $html, "The page shows the account's {$key}.");
                }
            }
            $this->assertStringNotContainsStringIgnoringCase('livewire', $html);
            $this->assertStringNotContainsString('csrf-token', $html);
            $this->assertStringNotContainsString(csrf_token(), $html);
            foreach ($projects as $name) {
                $this->assertStringNotContainsString($name, $html, 'A project name is in the page.');
            }
            foreach ($people as $name) {
                $this->assertStringNotContainsString($name, $html, 'A person name is in the page.');
            }
        }
    }

    public function test_signed_out_goes_to_the_sign_in_page(): void
    {
        $this->get('/ar/offline/visits')->assertRedirect(route('auth.login', ['locale' => 'ar']));
        $this->get('/en/offline/visits')->assertRedirect(route('auth.login', ['locale' => 'en']));
    }
}
