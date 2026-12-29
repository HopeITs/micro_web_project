<?php

namespace Tests\Feature;

use App\Livewire\NationalCheck;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountProvisioner;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * M4.4 user scenarios: a data-entry employee checks a national number in every city and in relief. The relief database is
 * simulated with an in-memory SQLite connection whose attached schema carries the same table and column names as the real one.
 */
class NationalCheckScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '04012345678';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['database.connections.national_check_relief' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'national_check.enabled' => true, 'national_check.relief' => ['connection' => 'national_check_relief', 'database' => 'relief_db']]);
        $db = DB::connection('national_check_relief');
        $db->statement("ATTACH DATABASE ':memory:' AS relief_db");
        foreach ([
            'people (id INTEGER PRIMARY KEY, first_name TEXT, father_name TEXT, last_name TEXT, national_number TEXT, deleted_at TEXT)',
            'centers (id INTEGER PRIMARY KEY, name_ar TEXT, name_en TEXT)',
            'families (id INTEGER PRIMARY KEY, center_id INTEGER, code TEXT, deleted_at TEXT)',
            'family_members (id INTEGER PRIMARY KEY, family_id INTEGER, person_id INTEGER, relation_id INTEGER, is_receiver INTEGER, left_on TEXT, deleted_at TEXT)',
            'relations (id INTEGER PRIMARY KEY, name_ar TEXT, name_en TEXT)',
            'person_statuses (id INTEGER PRIMARY KEY, name_ar TEXT, name_en TEXT, is_active_member INTEGER)',
            'person_status_history (id INTEGER PRIMARY KEY, person_id INTEGER, family_id INTEGER, person_status_id INTEGER, is_current INTEGER, deleted_at TEXT)',
            'family_enrollments (id INTEGER PRIMARY KEY, family_id INTEGER, is_active INTEGER, activated_on TEXT, deactivated_on TEXT, deleted_at TEXT)',
        ] as $table) {
            $db->statement('CREATE TABLE relief_db.'.$table);
        }
        // Held without its leading zero; a resident member of a supported family.
        $db->table('relief_db.people')->insert(['id' => 1, 'first_name' => 'مستفيد', 'father_name' => 'تجريبي', 'last_name' => 'إغاثة', 'national_number' => '4012345678']);
        $db->table('relief_db.centers')->insert(['id' => 1, 'name_ar' => 'حلب', 'name_en' => 'Aleppo']);
        $db->table('relief_db.families')->insert(['id' => 5, 'center_id' => 1, 'code' => 'R-100']);
        $db->table('relief_db.family_members')->insert(['id' => 1, 'family_id' => 5, 'person_id' => 1, 'relation_id' => 1, 'is_receiver' => 1]);
        $db->table('relief_db.relations')->insert(['id' => 1, 'name_ar' => 'أب', 'name_en' => 'Father']);
        $db->table('relief_db.person_statuses')->insert([['id' => 1, 'name_ar' => 'مقيم', 'is_active_member' => 1], ['id' => 2, 'name_ar' => 'مسافر', 'is_active_member' => 0]]);
        $db->table('relief_db.person_status_history')->insert(['person_id' => 1, 'family_id' => 5, 'person_status_id' => 1, 'is_current' => 1]);
        $db->table('relief_db.family_enrollments')->insert(['family_id' => 5, 'is_active' => 1, 'activated_on' => '2025-03-01']);
    }

    public function test_relief_shows_whether_the_person_is_currently_a_beneficiary(): void
    {
        $this->damascusClerk();
        $db = DB::connection('national_check_relief');
        $seen = fn () => Livewire::test(NationalCheck::class)->set('number', self::NUMBER)->call('check')->assertHasNoErrors();

        $seen()->assertSee(__('national.beneficiary_active', [], 'ar'))->assertSee('R-100')->assertSee(__('national.receiver', [], 'ar'))->assertSee('2025-03-01');

        $db->table('relief_db.person_status_history')->update(['person_status_id' => 2]);
        $seen()->assertSee(__('national.beneficiary_inactive', [], 'ar'))->assertSee('مسافر')->assertDontSee(__('national.beneficiary_active', [], 'ar'));

        $db->table('relief_db.person_status_history')->update(['person_status_id' => 1]);
        $db->table('relief_db.family_enrollments')->update(['is_active' => 0, 'deactivated_on' => '2026-05-09']);
        $seen()->assertSee(__('national.beneficiary_inactive', [], 'ar'))->assertSee('2026-05-09');
    }

    public function test_micro_family_member_is_shown_with_the_beneficiary(): void
    {
        $this->damascusClerk();
        $head = DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')->where('p.city_id', $this->city('DAM'))->select('p.*')->first();
        $member = DB::table('people')->where('city_id', $this->city('DAM'))->whereNotIn('id', DB::table('project_applicants')->select('person_id'))->first();
        DB::table('people')->where('id', $member->id)->update(['national_number' => '05011112222']);
        DB::table('family_members')->where('person_id', $member->id)->delete();
        $family = DB::table('families')->insertGetId(['city_id' => $this->city('DAM'), 'family_number' => 'F-77']);
        DB::table('family_members')->insert(['city_id' => $this->city('DAM'), 'family_id' => $family, 'person_id' => $member->id, 'provider_person_id' => $head->id]);

        Livewire::test(NationalCheck::class)->set('number', '05011112222')->call('check')->assertHasNoErrors()
            ->assertSee(__('national.member_of_beneficiary', [], 'ar'))->assertSee('F-77')->assertSee($head->first_name);
    }

    private function city(string $code): int
    {
        return (int) DB::table('cities')->where('code', $code)->value('id');
    }

    private function damascusClerk(): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain('dam.clerk', 'dam.clerk@hcsyria.org', Hash::make('a-long-test-password'), 'test:dam');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]);
        app(AccessRoles::class)->assign($account->fresh(), $this->city('DAM'), 'data-entry', 'test:dam');
        $this->actingAs($account->fresh());

        return $account->fresh();
    }

    public function test_number_found_in_another_city_and_in_relief(): void
    {
        $this->damascusClerk();
        // An Aleppo beneficiary with a project carries the number with two leading zeros.
        $aleppo = DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')->where('p.city_id', $this->city('ALP'))->select('p.*')->first();
        DB::table('people')->where('id', $aleppo->id)->update(['national_number' => '0'.self::NUMBER]);

        $this->get('/ar/national-check')->assertOk()->assertSeeLivewire(NationalCheck::class);
        Livewire::test(NationalCheck::class)->set('number', '4012-345-678')->call('check')->assertHasNoErrors()
            ->assertSee(__('national.found_title', ['count' => 2], 'ar'))
            ->assertSee($aleppo->first_name)->assertSee(__('national.other_city', [], 'ar'))
            // Another city's record is named but not linked.
            ->assertDontSee(route('people.show', ['locale' => 'ar', 'person' => $aleppo->id]))
            ->assertSee('مستفيد تجريبي إغاثة')->assertDontSee('DISC')->assertDontSee('F2F');
        // The check is logged, the number is not.
        $event = DB::table('account_audit_events')->where('event_type', 'national.checked')->first();
        $this->assertNotNull($event);
        $this->assertNull($event->decision_locator);
    }

    public function test_unknown_number_and_invalid_input(): void
    {
        $this->damascusClerk();
        Livewire::test(NationalCheck::class)->set('number', '12')->call('check')->assertHasErrors('number')
            ->set('number', '99999999991')->call('check')->assertHasNoErrors()->assertSee(__('national.none_title', [], 'ar'));
    }

    public function test_unreachable_relief_is_reported_not_fatal(): void
    {
        $this->damascusClerk();
        DB::connection('national_check_relief')->statement('DROP TABLE relief_db.people');
        Livewire::test(NationalCheck::class)->set('number', self::NUMBER)->call('check')->assertHasNoErrors()
            ->assertSee(__('national.unavailable', [], 'ar'));
    }

    public function test_check_from_a_person_page_and_permitted_link(): void
    {
        $this->damascusClerk();
        $person = DB::table('people')->where('city_id', $this->city('DAM'))->whereNotNull('national_number')->first();
        $this->get('/ar/people/'.$person->id)->assertSee(route('people.national', ['locale' => 'ar', 'person' => $person->id]));
        Livewire::withQueryParams(['person' => $person->id])->test(NationalCheck::class)
            ->assertSet('number', $person->national_number)->assertSee(route('people.show', ['locale' => 'ar', 'person' => $person->id]));
        // Another city's person cannot be loaded through the link.
        $aleppo = (int) DB::table('people')->where('city_id', $this->city('ALP'))->value('id');
        Livewire::withQueryParams(['person' => $aleppo])->test(NationalCheck::class)->assertNotFound();
    }

    public function test_role_without_people_access_and_rate_limit(): void
    {
        $this->actingAs(WebAccount::where('username', 'role.communication')->firstOrFail());
        $this->get('/ar/national-check')->assertForbidden();
        $this->actingAs(WebAccount::where('username', 'role.data-entry')->firstOrFail());
        $this->assertSame(1, substr_count($this->get('/ar/national-check')->assertOk()->assertSee('class="hc-l nid"', false)->getContent(), '<h1'));

        $this->damascusClerk();
        $component = Livewire::test(NationalCheck::class)->set('number', '99999999991');
        for ($i = 0; $i < 30; $i++) {
            $component->call('check');
        }
        $component->call('check')->assertHasErrors('number');
    }

    public function test_disabled_relief_shows_not_enabled(): void
    {
        config(['national_check.enabled' => false]);
        $this->damascusClerk();
        Livewire::test(NationalCheck::class)->set('number', self::NUMBER)->call('check')->assertSee(__('national.off', [], 'ar'));
    }
}
