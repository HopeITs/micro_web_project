<?php

namespace Tests\Feature;

use App\Livewire\ApplicationForm;
use App\Livewire\ExplorePage;
use App\Livewire\PersonForm;
use App\Models\WebAccount;
use App\Services\People\PeopleService;
use App\Support\Navigation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner, 21 Dec 2026: the requests list in the sidebar, and filling a form's identity fields from an ID image. */
class RequestsAndIdFillScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        config(['identity_reader.driver' => 'claude', 'identity_reader.api_key' => 'test-key', 'identity_reader.passes' => 1]);
        $input = ['document_type' => 'national_id', 'notes' => ''];
        foreach (['first_name' => 'نبيل', 'last_name' => 'زيدان', 'father_name' => 'سليمان', 'mother_name' => 'ريما', 'birth_date' => '1986-04-12',
            'registration_place' => 'حلب', 'national_number' => '01020304050', 'id_issue_text' => 'حلب', 'sex' => 'male', 'id_document_number' => null] as $field => $value) {
            $input[$field] = ['value' => $value, 'confidence' => 'high'];
        }
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'record_identity', 'input' => $input]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]);
    }

    private function admin(): WebAccount
    {
        return WebAccount::where('username', 'super.admin')->firstOrFail();
    }

    private function scan(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('id.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    }

    public function test_the_sidebar_lists_the_requests_and_the_list_offers_a_new_one(): void
    {
        $this->actingAs($this->admin());
        $items = collect(Navigation::for($this->admin())['applications']);
        $this->assertSame('requests', $items->first()['key']);
        $this->assertStringContainsString('ds=projects', $items->first()['url']);
        Livewire::withQueryParams(['ds' => 'projects'])->test(ExplorePage::class)->assertSeeHtml('data-new-request');
        Livewire::withQueryParams(['ds' => 'people'])->test(ExplorePage::class)->assertDontSeeHtml('data-new-request');
    }

    public function test_each_section_has_its_own_tabs_instead_of_every_source(): void
    {
        $this->actingAs($this->admin());
        // X16: no detail tabs under requests and people; an opened detail list shows as a tab of its section.
        $this->get('/ar/explore?s=requests&ds=projects')->assertOk()->assertSee('data-section-tab="ready"', false)->assertDontSee('data-section-tab="search_', false)->assertDontSee('data-want="top"', false);
        $this->get('/ar/explore?s=requests&ds=search_materials')->assertOk()->assertSee('data-section-tab="search_materials"', false)->assertDontSee('data-section-tab="search_attachments"', false);
        $this->get('/ar/explore?s=people&ds=search_illness')->assertOk()->assertSee('data-section-tab="families"', false)->assertSee('data-section-tab="search_illness"', false)->assertDontSee('data-want="top"', false);
        $this->get('/ar/families')->assertOk()->assertSee('data-section-tab="people"', false)->assertDontSee('data-section-tab="search_educations"', false)->assertDontSee('data-section-tab="individuals"', false);
        $this->get('/ar/explore?s=people&ds=people')->assertOk()->assertSee('data-new-person', false)->assertSee('data-project-tab="without"', false);
        $this->get('/ar/people?city[]=1')->assertRedirectContains('ds=people');
        $this->get('/ar/explore?ds=projects')->assertOk()->assertSee('data-want="top"', false);
        // Not in the sidebar any more; the phone's bottom bar keeps it.
        $this->assertDoesNotMatchRegularExpression('#class="hc-nav-link" href="[^"]*/applications/create"#', $this->get('/ar/families')->getContent());
    }

    public function test_the_data_page_left_the_menus_and_its_sources_sit_in_their_sections(): void
    {
        $this->actingAs($this->admin());
        foreach (['/ar/loans' => 'search_loans', '/ar/visits/schedule' => 'search_me_visits', '/ar/kobo' => 'search_kobo', '/ar/profession-meetings' => 'search_meetings'] as $page => $tab) {
            $html = $this->get($page)->assertOk()->assertSee('data-section-tab="'.$tab.'"', false)->getContent();
            $this->assertDoesNotMatchRegularExpression('#class="hc-nav-link" href="[^"]*/ar/explore"#', $html);
        }
        $this->get('/ar/explore?s=finance&ds=search_loans')->assertOk()->assertSee('data-section-tab="payments"', false)->assertDontSee('data-want="top"', false);
    }

    public function test_a_new_person_is_filled_from_the_image_and_the_image_is_attached_on_save(): void
    {
        $page = Livewire::actingAs($this->admin())->test(PersonForm::class)
            ->set('idUploads.person', [$this->scan()])
            ->assertSet('idReading.target', 'person')->assertSet('idReading.values.first_name', 'نبيل')
            ->assertSet('person.first_name', ''); // nothing moves before the review is accepted
        $page->set('idReading.use.mother_name', false)->call('applyIdScan')
            ->assertSet('person.first_name', 'نبيل')->assertSet('person.national_number', '01020304050')->assertSet('person.mother_name', '')
            ->assertSet('person.nationality', 'syrian');
        $this->assertDatabaseMissing('people', ['national_number' => '01020304050']);

        $page->call('save')->assertHasNoErrors();
        $person = DB::table('people')->where('national_number', '01020304050')->first();
        $this->assertNotNull($person);
        $this->assertDatabaseHas('attachments', ['person_id' => $person->id]);
    }

    public function test_front_and_back_are_both_read_and_attached(): void
    {
        $page = Livewire::actingAs($this->admin())->test(PersonForm::class)
            ->set('idUploads.person', [$this->scan()])->set('idUploads.person', [$this->scan()])
            ->assertCount('idFiles.person', 2)->call('applyIdScan')->assertSet('person.first_name', 'نبيل');
        $page->call('save')->assertHasNoErrors();
        $person = DB::table('people')->where('national_number', '01020304050')->value('id');
        $this->assertSame(2, DB::table('attachments')->where('person_id', $person)->count());
    }

    public function test_the_application_fills_the_beneficiary_and_a_family_member(): void
    {
        Livewire::actingAs($this->admin())->test(ApplicationForm::class)
            ->set('idUploads.beneficiary', [$this->scan()])->call('applyIdScan')
            ->assertSet('form.person.first_name', 'نبيل')->assertSet('form.person.mother_name', 'ريما')
            ->call('addRow', 'family')
            ->set('idUploads.family-0', [$this->scan()])->assertSet('idReading.target', 'family-0')
            ->call('applyIdScan')
            ->assertSet('form.grids.family.0.first_name', 'نبيل')->assertSet('form.grids.family.0.national_number', '01020304050');
    }

    public function test_without_a_reading_engine_the_button_is_shown_off(): void
    {
        config(['identity_reader.api_key' => null]);
        Livewire::actingAs($this->admin())->test(PersonForm::class)->assertSee(__('identity.errors.disabled'));
        Livewire::actingAs($this->admin())->test(ApplicationForm::class)->call('addRow', 'family')->assertDontSeeHtml('idUploads.family-0');
    }

    public function test_an_account_that_cannot_manage_people_cannot_read_a_scan(): void
    {
        $viewer = WebAccount::all()->first(fn (WebAccount $a) => app(PeopleService::class)->cityIds($a, 'people.manage') === []);
        if ($viewer === null) {
            $this->markTestSkipped('every seeded account manages people');
        }
        Livewire::actingAs($viewer)->test(PersonForm::class)->assertForbidden();
    }
}
