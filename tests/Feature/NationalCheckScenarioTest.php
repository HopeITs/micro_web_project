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
            'national_check.enabled' => true,
            'national_check.sources.relief' => ['connection' => 'national_check_relief', 'database' => 'relief_db', 'table' => 'people',
                'number' => 'national_number', 'names' => ['first_name', 'father_name', 'last_name']]]);
        $db = DB::connection('national_check_relief');
        $db->statement("ATTACH DATABASE ':memory:' AS relief_db");
        $db->statement('CREATE TABLE relief_db.people (first_name TEXT, father_name TEXT, last_name TEXT, national_number TEXT)');
        // Held without its leading zero.
        $db->table('relief_db.people')->insert(['first_name' => 'مستفيد', 'father_name' => 'تجريبي', 'last_name' => 'إغاثة', 'national_number' => '4012345678']);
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
