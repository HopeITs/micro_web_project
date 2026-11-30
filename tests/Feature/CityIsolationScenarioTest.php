<?php

namespace Tests\Feature;

use App\Livewire\ApplicationForm;
use App\Livewire\PersonForm;
use App\Models\WebAccount;
use App\Support\CityContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** A form's state comes back from the browser: it can never move the account into a city it does not hold, nor mix two cities. */
class CityIsolationScenarioTest extends TestCase
{
    use RefreshDatabase;

    private int $damascus;

    private int $homs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->damascus = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $this->homs = (int) DB::table('cities')->where('code', 'HMS')->value('id');
    }

    private function dataEntry(bool $oneCity): WebAccount
    {
        $account = WebAccount::where('username', 'role.data-entry')->firstOrFail();
        if ($oneCity) {
            DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', '<>', $this->damascus)->update(['revoked_at' => now()]);
        }
        $this->actingAs($account->fresh());
        app(CityContext::class)->restrictTo(collect($oneCity ? [$this->damascus] : DB::table('cities')->pluck('id')->all()));

        return $account->fresh();
    }

    public function test_the_person_form_refuses_a_city_the_account_does_not_hold(): void
    {
        $this->dataEntry(oneCity: true);

        Livewire::test(PersonForm::class)->set('city', $this->homs)->assertForbidden();

        $person = (int) DB::table('people')->where('city_id', $this->damascus)->whereNull('deleted_at')->value('id');
        Livewire::test(PersonForm::class, ['personId' => $person])->set('city', $this->homs)->assertForbidden();
    }

    public function test_the_application_form_refuses_a_replaced_state_with_another_city(): void
    {
        $this->dataEntry(oneCity: true);
        $page = Livewire::test(ApplicationForm::class);
        $form = $page->get('form');
        $form['city'] = $this->homs;
        $form['family_number'] = (string) DB::table('families')->where('city_id', $this->homs)->value('family_number');

        $page->set('form', $form)->assertForbidden();
    }

    public function test_the_application_form_refuses_a_beneficiary_of_another_city(): void
    {
        $stranger = (int) DB::table('people')->where('city_id', $this->homs)->whereNull('deleted_at')->value('id');

        $this->dataEntry(oneCity: true);
        Livewire::test(ApplicationForm::class)->set('form.person_id', $stranger)->assertStatus(404);

        // An account holding both cities still cannot put one city's person on the other city's application.
        $this->dataEntry(oneCity: false);
        $before = DB::table('project_applicants')->where('person_id', $stranger)->count();
        Livewire::test(ApplicationForm::class)->set('form.city', $this->damascus)->set('form.person_id', $stranger)->assertStatus(404);
        $this->assertSame($before, DB::table('project_applicants')->where('person_id', $stranger)->count());
    }

    public function test_the_design_catalogue_is_for_administrators(): void
    {
        foreach (['guest', 'data-entry', 'financial'] as $role) {
            $this->actingAs(WebAccount::where('username', 'role.'.$role)->firstOrFail());
            $this->get('/ar/design')->assertForbidden();
        }
        $this->actingAs(WebAccount::where('username', 'role.administrator')->firstOrFail());
        $this->get('/ar/design')->assertOk();
    }
}
