<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RoleAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Owner decision, 30 November 2026: enabling a disabled account (a migrated desktop account above all) first shows the permissions
 * that come back, and the administrator chooses to keep them or to enable the account without any. The password is never touched.
 */
class AccountEnableReviewScenarioTest extends TestCase
{
    use RefreshDatabase;

    private int $guest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->post('/ar/login', ['login' => RoleAccountsSeeder::email('super.admin'), 'password' => 'password'])->assertRedirect('/ar');
        $this->guest = (int) WebAccount::where('username', 'role.guest')->value('id');
        $this->post("/ar/admin/accounts/{$this->guest}/disable", ['disabled' => '1'])->assertSessionHasNoErrors();
    }

    private function active(string $table): int
    {
        return DB::table($table)->where('account_id', $this->guest)->whereNull('revoked_at')->count();
    }

    public function test_the_account_page_shows_what_comes_back_and_enabling_needs_a_choice(): void
    {
        $held = $this->active('account_city_capabilities');
        $this->assertGreaterThan(0, $held);

        $this->get("/ar/admin/accounts/{$this->guest}")->assertOk()
            ->assertSee(__('admin.enable_review'))->assertSee(__('admin.enable_keep'))->assertSee(__('admin.enable_clear'))
            ->assertSee('data-enable-review', false);

        $this->post("/ar/admin/accounts/{$this->guest}/disable", ['disabled' => '0'])->assertSessionHasErrors('permissions');
        $this->post("/ar/admin/accounts/{$this->guest}/disable", ['disabled' => '0', 'permissions' => 'everything'])->assertSessionHasErrors('permissions');
        $this->assertNotNull(WebAccount::find($this->guest)->disabled_at);
        $this->assertSame($held, $this->active('account_city_capabilities'));
    }

    public function test_keeping_restores_the_account_as_it_was_and_leaves_the_password_alone(): void
    {
        $held = $this->active('account_city_capabilities');
        $password = WebAccount::find($this->guest)->password_hash;

        $this->post("/ar/admin/accounts/{$this->guest}/disable", ['disabled' => '0', 'permissions' => 'keep'])->assertSessionHasNoErrors();

        $this->assertNull(WebAccount::find($this->guest)->disabled_at);
        $this->assertSame($held, $this->active('account_city_capabilities'));
        $this->assertSame($password, WebAccount::find($this->guest)->password_hash);
    }

    public function test_enabling_without_permissions_ends_every_role_and_capability_first(): void
    {
        $password = WebAccount::find($this->guest)->password_hash;

        $this->post("/ar/admin/accounts/{$this->guest}/disable", ['disabled' => '0', 'permissions' => 'clear'])->assertSessionHasNoErrors();

        $this->assertNull(WebAccount::find($this->guest)->disabled_at);
        $this->assertSame(0, $this->active('account_city_capabilities'));
        $this->assertSame(0, $this->active('account_city_roles'));
        $this->assertSame($password, WebAccount::find($this->guest)->password_hash);
        $this->assertTrue(DB::table('account_audit_events')->where('subject_account_id', $this->guest)->where('event_type', 'accounts.enabled')->exists());
    }
}
