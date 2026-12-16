<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\AccountPasswords;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The owner's reviewed plan of roles per city: general viewer, city manager, stopped accounts and new logistics accounts (16 Dec 2026). */
class StaffPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function plan(string $text): string
    {
        $f = tempnam(sys_get_temp_dir(), 'plan');
        file_put_contents($f, $text);

        return $f;
    }

    private function roles(string $username, string $city): array
    {
        AccountAccess::forget();

        return app(AccessRoles::class)->roles(WebAccount::where('username', $username)->firstOrFail(), (int) DB::table('cities')->where('code', $city)->value('id'));
    }

    public function test_viewer_reads_everything_and_writes_nothing(): void
    {
        $caps = AccessRoles::capabilities('national_viewer');
        $this->assertContains('reports.export', $caps);
        $this->assertContains('projects.view', $caps);
        foreach (['people.manage', 'applications.manage', 'accounts.manage', 'finance.manage', 'funding.manage', 'complaints.confirm', 'lifecycle.accept'] as $no) {
            $this->assertNotContains($no, $caps, $no);
        }
        $this->assertSame([], array_filter($caps, fn ($c) => str_ends_with($c, '.manage') || str_ends_with($c, '.delete')));
    }

    public function test_dry_run_writes_nothing_and_apply_changes_roles_stops_and_creates(): void
    {
        $file = $this->plan("username,email,cities,role,action,name_ar\n"
            ."role.legal,,ALL,national_viewer,grant,\n"
            ."role.legal,,ALP,legal,revoke,\n"
            ."role.guest,,ALL,guest,revoke,\n"
            ."role.media,,ALL,,disable,\n"
            ."role.media,,ALL,,enable,\n"
            ."role.media,,ALL,,disable,\n"
            ."nobody.here,,ALP,legal,revoke,\n"
            ."NewLogi,new.logi@example.org,ALP|DAM,logistics,create,مثال\n");

        $this->artisan('staff:apply-plan', ['file' => $file])->assertSuccessful();
        $this->assertNotContains('national_viewer', $this->roles('role.legal', 'ALP'));
        $this->assertNull(WebAccount::where('username', 'NewLogi')->first(), 'a dry run creates nothing');

        $this->artisan('staff:apply-plan', ['file' => $file, '--apply' => true, '--decision' => 'staff-plan:test'])
            ->expectsQuestion('One-time password for the NEW accounts (hidden; they must change it at first sign-in)', 'Zq-a8Lm3-OnetimePw')
            ->expectsQuestion('Type it again', 'Zq-a8Lm3-OnetimePw')->assertSuccessful();

        foreach (['ALP', 'LAT', 'DAM'] as $city) {
            $this->assertContains('national_viewer', $this->roles('role.legal', $city));
        }
        $this->assertNotContains('legal', $this->roles('role.legal', 'ALP'));
        $this->assertNull(DB::table('web_accounts')->where('username', 'role.legal')->value('disabled_at'));
        $this->assertNotNull(DB::table('web_accounts')->where('username', 'role.media')->value('disabled_at'));
        $new = WebAccount::where('username', 'NewLogi')->firstOrFail();
        $this->assertSame('new.logi@example.org', $new->email);
        $this->assertSame('مثال', DB::table('web_accounts')->where('id', $new->id)->value('display_name_ar'));
        $this->assertContains('logistics', $this->roles('NewLogi', 'DAM'));
        $this->assertTrue(Hash::check('Zq-a8Lm3-OnetimePw', (string) $new->password_hash));
        $this->assertTrue(app(AccountPasswords::class)->mustChange($new), 'the one-time password must be replaced at first sign-in');
        foreach (['accounts.disabled', 'account.provisioned'] as $event) {
            $this->assertTrue(DB::table('account_audit_events')->where('event_type', $event)->exists(), $event);
        }
    }

    public function test_a_password_below_the_site_minimum_is_refused_and_nothing_is_written(): void
    {
        $file = $this->plan("username,email,cities,role,action,name_ar\nShort,short@example.org,ALP,logistics,create,\n");
        $this->artisan('staff:apply-plan', ['file' => $file, '--apply' => true])
            ->expectsQuestion('One-time password for the NEW accounts (hidden; they must change it at first sign-in)', 'abc')->assertFailed();
        $this->assertNull(WebAccount::where('username', 'Short')->first());
    }

    public function test_a_name_that_differs_only_in_letter_case_is_not_created_again(): void
    {
        $file = $this->plan("username,email,cities,role,action,name_ar\nROLE.LEGAL,other@example.org,ALP,logistics,create,\n");
        $this->artisan('staff:apply-plan', ['file' => $file, '--apply' => true])
            ->expectsQuestion('One-time password for the NEW accounts (hidden; they must change it at first sign-in)', 'Zq-a8Lm3-OnetimePw')
            ->expectsQuestion('Type it again', 'Zq-a8Lm3-OnetimePw')->assertFailed();
        $this->assertSame(1, DB::table('web_accounts')->whereRaw('LOWER(username) = ?', ['role.legal'])->count());
    }
}
