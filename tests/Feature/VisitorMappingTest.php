<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Support\AccountLabel;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RoleAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** X13.4 (v1.16): visitors match accounts, accounts carry an Arabic name, and Arabic pages show it instead of the user name. */
class VisitorMappingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_the_arabic_name_replaces_the_user_name_on_arabic_pages_only(): void
    {
        $this->assertSame('Adib', AccountLabel::of('Adib', null));
        app()->setLocale('ar');
        $this->assertSame('اديب خال', AccountLabel::of('Adib', ' اديب خال '));
        $this->assertSame('Adib', AccountLabel::of('Adib', ''));
        app()->setLocale('en');
        $this->assertSame('Adib', AccountLabel::of('Adib', 'اديب خال'));
    }

    public function test_the_administrator_writes_the_arabic_name_on_the_account_page(): void
    {
        $admin = WebAccount::where('username', 'super.admin')->firstOrFail();
        $other = WebAccount::where('username', 'role.data-entry')->firstOrFail();
        $this->post('/ar/login', ['login' => RoleAccountsSeeder::email('super.admin'), 'password' => 'password'])->assertRedirect();
        $this->get('/ar/admin/accounts/'.$other->id)->assertOk()->assertSee(__('admin.display_name_ar'))->assertSeeHtml('data-display-name');
        $this->post('/ar/admin/accounts/'.$other->id.'/name', ['display_name_ar' => '  سيلين   خوري '])->assertRedirect();
        $this->assertSame('سيلين خوري', DB::table('web_accounts')->where('id', $other->id)->value('display_name_ar'));
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'accounts.name_set')->where('subject_account_id', $other->id)->exists());
        $this->post('/ar/admin/accounts/'.$other->id.'/name', ['display_name_ar' => ''])->assertRedirect();
        $this->assertNull(DB::table('web_accounts')->where('id', $other->id)->value('display_name_ar'));
        $this->assertNotNull($admin);
    }

    public function test_the_mapping_command_matches_visitors_and_copies_names_without_overwriting(): void
    {
        $city = (int) DB::table('cities')->value('id');
        $a = WebAccount::where('username', 'role.legal')->firstOrFail();
        $b = WebAccount::where('username', 'role.media')->firstOrFail();
        DB::table('web_accounts')->where('id', $b->id)->update(['display_name_ar' => 'اسم قديم']);
        $m1 = DB::table('checklist_members')->insertGetId(['city_id' => $city, 'name_ar' => 'ميريل سعود', 'sort_order' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $m2 = DB::table('checklist_members')->insertGetId(['city_id' => $city, 'name_ar' => 'اسم جديد', 'sort_order' => 2, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $file = tempnam(sys_get_temp_dir(), 'map');
        file_put_contents($file, "member_id,account_id,note\n{$m1},{$a->id},\n{$m2},{$b->id},\n");

        $this->artisan('visitors:map', ['file' => $file])->assertSuccessful();
        $this->assertNull(DB::table('checklist_members')->where('id', $m1)->value('account_id'), 'a dry run writes nothing');

        $this->artisan('visitors:map', ['file' => $file, '--apply' => true, '--decision' => 'visitor-map:test'])->assertSuccessful();
        $this->assertSame($a->id, (int) DB::table('checklist_members')->where('id', $m1)->value('account_id'));
        $this->assertSame('ميريل سعود', DB::table('web_accounts')->where('id', $a->id)->value('display_name_ar'));
        $this->assertSame('اسم قديم', DB::table('web_accounts')->where('id', $b->id)->value('display_name_ar'), 'a different name is kept');
        $this->assertSame($b->id, (int) DB::table('checklist_members')->where('id', $m2)->value('account_id'));
        unlink($file);
    }

    public function test_the_stable_file_survives_a_fresh_transfer_and_is_written_back_from_the_mapping(): void
    {
        $city = (int) DB::table('cities')->value('id');
        $code = (string) DB::table('cities')->where('id', $city)->value('code');
        $a = WebAccount::where('username', 'role.legal')->firstOrFail();
        $m = DB::table('checklist_members')->insertGetId(['city_id' => $city, 'name_ar' => 'زائر ثابت', 'sort_order' => 1, 'is_active' => 1, 'account_id' => $a->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lookup_legacy_map')->insert(['city_id' => $city, 'lookup_table' => 'checklist_members', 'legacy_id' => 77, 'lookup_id' => $m, 'created_at' => now(), 'updated_at' => now()]);
        $file = tempnam(sys_get_temp_dir(), 'stable');
        $this->artisan('visitors:map', ['--export' => $file])->assertSuccessful();
        $this->assertStringContainsString("{$code},77,role.legal", (string) file_get_contents($file));

        // A fresh transfer: the member gets a new database id and no account.
        DB::table('checklist_members')->where('id', $m)->delete();
        $new = DB::table('checklist_members')->insertGetId(['city_id' => $city, 'name_ar' => 'زائر ثابت', 'sort_order' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lookup_legacy_map')->where('legacy_id', 77)->update(['lookup_id' => $new]);
        $this->artisan('visitors:map', ['file' => $file, '--apply' => true, '--decision' => 'visitor-map:stable'])->assertSuccessful();
        $this->assertSame($a->id, (int) DB::table('checklist_members')->where('id', $new)->value('account_id'));
        unlink($file);
    }
}
