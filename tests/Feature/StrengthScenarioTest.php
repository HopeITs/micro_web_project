<?php

namespace Tests\Feature;

use App\Livewire\StrengthForm;
use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\AccountProvisioner;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Strength\StrengthScoring;
use App\Services\Strength\StrengthService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** X9.3 / X9.4 user scenarios: staff enter the strength score of a project, edit it, print the report and read the appendix. */
class StrengthScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    /** A project of Aleppo with a trade and a neighbourhood. */
    private function project(): object
    {
        $project = DB::table('projects')->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))->orderBy('id')->first();
        $this->tag((int) $project->id, (int) DB::table('careers')->orderBy('id')->value('id'), (int) DB::table('streets')->where('city_id', $project->city_id)->orderBy('id')->value('id'));

        return DB::table('projects')->where('id', $project->id)->first();
    }

    private function tag(int $project, int $career, int $street): void
    {
        DB::table('projects')->where('id', $project)->update(['career_id' => $career, 'street_id' => $street]);
    }

    /** Valid answers: a specialised, healthy project in US dollars. */
    private function answers(array $over = []): array
    {
        return $over + [
            'profession_type' => 'specialized', 'experience' => 'strong', 'market_demand' => 'actual', 'currency' => 'USD', 'exchange_rate' => '',
            'annual_rent' => '1200', 'setup_cost' => '3000', 'monthly_operating' => '200', 'monthly_salaries' => '100', 'monthly_revenue' => '1000',
            'place_status' => 'rent', 'dedication' => 'full', 'employment' => 'one', 'marketing' => 'simple', 'license' => 'have_or_no_need',
            'competition' => 'medium', 'debt' => 'no_need', 'debt_amount' => '0',
        ];
    }

    private function fill($component, array $answers)
    {
        return $component->set('form', array_merge($component->get('form'), $answers));
    }

    private function setState(int $project, string $state): void
    {
        DB::table('project_state_history')->where('project_id', $project)->delete();
        $city = (int) DB::table('projects')->where('id', $project)->value('city_id');
        DB::table('project_state_history')->insert(['city_id' => $city, 'project_id' => $project, 'project_state_id' => DB::table('project_states')->where('name_en', $state)->value('id'),
            'is_current' => 1, 'changed_on' => '2026-11-01', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function damascusDataEntry(): WebAccount
    {
        $account = app(AccountProvisioner::class)->createPlain('test.dam.strength', 'test.dam.strength@hcsyria.org', Hash::make('a-long-test-password'), 'test:strength');
        DB::table('web_accounts')->where('id', $account->id)->update(['password_changed_at' => now()]);
        app(AccessRoles::class)->assign($account->fresh(), (int) DB::table('cities')->where('code', 'DAM')->value('id'), 'data-entry', 'test:strength');

        return $account->fresh();
    }

    public function test_writer_fills_saves_edits_and_a_stale_save_is_refused(): void
    {
        $account = $this->as('role.data-entry');
        $project = $this->project();
        $this->get('/ar/projects/'.$project->id)->assertOk()->assertSee(route('strength.show', ['locale' => 'ar', 'project' => $project->id]))->assertSee('لا يوجد مؤشر قوة بعد');
        $this->get('/ar/projects/'.$project->id.'/strength')->assertOk()->assertSeeLivewire(StrengthForm::class)->assertSee('مؤشر قوة المشروع');
        // Never the national number or the mobile of the owner.
        $person = DB::table('people')->where('id', DB::table('project_applicants')->where('project_id', $project->id)->value('person_id'))->first();
        $this->assertNotEmpty($person->national_number);
        $this->get('/ar/projects/'.$project->id.'/strength')->assertDontSee($person->national_number);

        $form = Livewire::test(StrengthForm::class, ['projectId' => $project->id])->assertSet('form.lock_version', '0');
        $this->fill($form, $this->answers())->call('save')->assertHasNoErrors()->assertSet('form.lock_version', '1');
        $row = DB::table('project_strength_assessments')->where('project_id', $project->id)->first();
        $this->assertSame(1, (int) $row->lock_version);
        $this->assertSame(config('strength.rules_version'), $row->rules_version);
        $this->assertSame($account->id, (int) $row->created_by_account_id);
        $this->assertSame($account->id, (int) $row->updated_by_account_id);
        $this->assertSame((int) $project->city_id, (int) $row->city_id);
        $this->assertNull($row->exchange_rate);
        $created = DB::table('account_audit_events')->where('event_type', 'strength.saved')->first();
        $this->assertSame($project->id, (int) $created->subject_id);

        // A second tab opened on version 1; the first tab edits the revenue.
        $other = Livewire::test(StrengthForm::class, ['projectId' => $project->id]);
        $this->fill($form, ['monthly_revenue' => '1500'])->call('save')->assertHasNoErrors()->assertSet('form.lock_version', '2');
        $this->assertSame(2, (int) DB::table('project_strength_assessments')->where('project_id', $project->id)->value('lock_version'));
        $events = DB::table('account_audit_events')->where('event_type', 'strength.saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $details = json_decode($events[1]->details, true);
        $this->assertSame([['field' => 'monthly_revenue', 'before' => '1000', 'after' => '1500']], $details);

        // The stale tab is refused and nothing is overwritten; showing the saved version clears it.
        $this->fill($other, ['monthly_revenue' => '9'])->call('save')->assertHasErrors('form.lock_version');
        $this->assertEquals(1500, DB::table('project_strength_assessments')->where('project_id', $project->id)->value('monthly_revenue'));
        $this->assertCount(2, DB::table('account_audit_events')->where('event_type', 'strength.saved')->get());
        $other->call('reload')->assertHasNoErrors()->assertSet('form.lock_version', '2')->assertSet('form.monthly_revenue', '1500');

        // The project page now shows the current score and status.
        $total = StrengthScoring::fixed(StrengthScoring::compute($this->answers(['monthly_revenue' => '1500']))['total'], 1);
        $this->get('/ar/projects/'.$project->id)->assertSee($total.' / 100');
    }

    public function test_view_only_role_reads_and_prints_but_cannot_save(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $this->fill(Livewire::test(StrengthForm::class, ['projectId' => $project->id]), $this->answers())->call('save')->assertHasNoErrors();

        $this->as('role.guest');
        $this->get('/ar/projects/'.$project->id.'/strength')->assertOk()->assertSee('يمكنك قراءة هذا التقييم وطباعته دون تعديله');
        $guest = Livewire::test(StrengthForm::class, ['projectId' => $project->id]);
        $this->fill($guest, ['monthly_revenue' => '5000'])->call('save')->assertForbidden();
        $this->assertSame(1, (int) DB::table('project_strength_assessments')->where('project_id', $project->id)->value('lock_version'));
        $this->get('/ar/projects/'.$project->id.'/strength/print')->assertOk();
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'strength.printed')->exists());
        $this->assertTrue(DB::table('account_audit_events')->where('event_type', 'access.denied')->exists());
        $this->get('/ar/projects/'.$project->id.'/strength/appendix')->assertOk();
    }

    public function test_monitoring_may_write_through_visits_and_an_account_without_the_city_is_refused(): void
    {
        $project = $this->project();
        $this->as('role.monitoring');
        $this->fill(Livewire::test(StrengthForm::class, ['projectId' => $project->id]), $this->answers())->call('save')->assertHasNoErrors();
        $this->assertSame(1, DB::table('project_strength_assessments')->where('project_id', $project->id)->count());

        $this->actingAs($this->damascusDataEntry());
        $this->assertNotSame('DAM', DB::table('cities')->where('id', $project->city_id)->value('code'));
        foreach (['', '/print', '/appendix'] as $suffix) {
            $this->get('/ar/projects/'.$project->id.'/strength'.$suffix)->assertNotFound();
        }
        $this->assertSame(1, DB::table('project_strength_assessments')->where('project_id', $project->id)->count());
    }

    public function test_validation_rules(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $form = Livewire::test(StrengthForm::class, ['projectId' => $project->id]);

        $this->fill($form, $this->answers(['debt' => 'needs', 'debt_amount' => '']))->call('save')->assertHasErrors('form.debt_amount');
        $this->fill($form, $this->answers(['debt' => 'needs', 'debt_amount' => '0']))->call('save')->assertHasErrors('form.debt_amount');
        $this->fill($form, $this->answers(['currency' => 'SYP', 'exchange_rate' => '']))->call('save')->assertHasErrors('form.exchange_rate');
        $this->fill($form, $this->answers(['currency' => 'EUR']))->call('save')->assertHasErrors('form.currency');
        $this->fill($form, $this->answers(['monthly_revenue' => '0']))->call('save')->assertHasErrors('form.monthly_revenue');
        $this->fill($form, $this->answers(['annual_rent' => '-5']))->call('save')->assertHasErrors('form.annual_rent');
        $this->fill($form, $this->answers(['experience' => '']))->call('save')->assertHasErrors('form.experience');
        $this->fill($form, $this->answers(['competition' => 'bogus']))->call('save')->assertHasErrors('form.competition');
        $this->assertSame(0, DB::table('project_strength_assessments')->count());

        // No need for debt forces zero even when an amount is sent; a non-USD currency with a rate is stored with it.
        $this->fill($form, $this->answers(['debt' => 'no_need', 'debt_amount' => '500', 'currency' => 'SYP', 'exchange_rate' => '13000', 'monthly_revenue' => '20000000']))->call('save')->assertHasNoErrors();
        $row = DB::table('project_strength_assessments')->first();
        $this->assertEquals(0, $row->debt_amount);
        $this->assertSame('SYP', $row->currency);
        $this->assertSame(13000.0, (float) $row->exchange_rate);

        // Back to USD clears the rate.
        $this->fill($form, ['currency' => 'USD', 'exchange_rate' => '13000', 'monthly_revenue' => '1000'])->call('save')->assertHasNoErrors();
        $this->assertNull(DB::table('project_strength_assessments')->value('exchange_rate'));
    }

    public function test_suggestions_prefill_a_new_assessment_without_touching_the_project(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $service = app(StrengthService::class);
        $asset = fn (string $name) => (int) (DB::table('asset_types')->where('name_ar', $name)->value('id') ?: DB::table('asset_types')->insertGetId(['name_ar' => $name, 'sort_order' => 0, 'is_active' => 1]));
        $applicant = DB::table('project_applicants')->where('project_id', $project->id)->orderBy('id')->first();

        foreach (['ملك' => 'owned', 'إيجار' => 'rent', 'إعارة' => 'loan', 'فروغ' => 'furoogh'] as $name => $status) {
            DB::table('projects')->where('id', $project->id)->update(['place_type_id' => $asset($name)]);
            $this->assertSame($status, $service->suggestions($project->id)['place_status']);
        }
        DB::table('projects')->where('id', $project->id)->update(['place_type_id' => $asset('شيء آخر')]);
        $this->assertArrayNotHasKey('place_status', $service->suggestions($project->id));

        DB::table('project_applicants')->where('id', $applicant->id)->update(['has_debts' => 1, 'debts_amount' => '1,500']);
        $this->assertSame(['debt' => 'needs', 'debt_amount' => '1500'], $service->suggestions($project->id));
        DB::table('project_applicants')->where('id', $applicant->id)->update(['debts_amount' => 'about a million, to relatives']);
        $this->assertSame(['debt' => 'needs'], $service->suggestions($project->id));
        DB::table('project_applicants')->where('id', $applicant->id)->update(['has_debts' => 0]);
        $this->assertSame(['debt' => 'no_need'], $service->suggestions($project->id));
        DB::table('project_applicants')->where('id', $applicant->id)->update(['has_debts' => 1, 'debts_amount' => '2500']);
        DB::table('projects')->where('id', $project->id)->update(['place_type_id' => $asset('ملك')]);

        $before = DB::table('projects')->where('id', $project->id)->first();
        $beforeApplicant = DB::table('project_applicants')->where('id', $applicant->id)->first();
        $form = Livewire::test(StrengthForm::class, ['projectId' => $project->id])->assertSet('form.place_status', 'owned')->assertSet('form.debt', 'needs')->assertSet('form.debt_amount', '2500');
        $this->fill($form, $this->answers(['place_status' => 'rent', 'debt' => 'no_need', 'debt_amount' => '0']))->call('save')->assertHasNoErrors();
        $this->assertEquals($before, DB::table('projects')->where('id', $project->id)->first());
        $this->assertEquals($beforeApplicant, DB::table('project_applicants')->where('id', $applicant->id)->first());

        // Once saved, the stored answers win over the suggestions.
        Livewire::test(StrengthForm::class, ['projectId' => $project->id])->assertSet('form.place_status', 'rent')->assertSet('form.debt', 'no_need');
    }

    public function test_similar_funded_projects_are_counted_in_the_same_city_trade_and_neighbourhood(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $service = app(StrengthService::class);
        $others = DB::table('projects')->where('city_id', $project->city_id)->where('id', '!=', $project->id)->orderBy('id')->limit(4)->pluck('id')->all();
        $this->assertCount(4, $others);
        $streets = DB::table('streets')->where('city_id', $project->city_id)->orderBy('id')->pluck('id');
        $this->assertGreaterThan(1, $streets->count());

        $this->assertSame(0, $service->similarFunded($project));
        foreach ($others as $id) {
            $this->tag((int) $id, (int) $project->career_id, (int) $project->street_id);
        }
        $this->setState($others[0], LifecycleService::ACCEPTED);
        $this->setState($others[1], LifecycleService::FINANCED);
        $this->setState($others[2], LifecycleService::REJECTED);
        $this->setState($project->id, LifecycleService::ACCEPTED); // the project itself is never counted
        $this->assertSame(2, $service->similarFunded($project));

        // Another neighbourhood does not count; a project with no trade or no neighbourhood counts none.
        DB::table('projects')->where('id', $others[1])->update(['street_id' => $streets->first(fn ($id) => $id !== (int) $project->street_id)]);
        $this->assertSame(1, $service->similarFunded($project));
        $this->assertSame(0, $service->similarFunded((object) array_merge((array) $project, ['street_id' => null])));
        $this->assertSame(0, $service->similarFunded((object) array_merge((array) $project, ['career_id' => null])));
    }

    public function test_only_the_administrator_deletes_and_a_new_assessment_takes_the_deleted_row_back(): void
    {
        $writer = $this->as('role.data-entry');
        $project = $this->project();
        $page = '/ar/projects/'.$project->id.'/strength';
        $this->fill(Livewire::test(StrengthForm::class, ['projectId' => $project->id]), $this->answers())->call('save')->assertHasNoErrors();
        $row = DB::table('project_strength_assessments')->where('project_id', $project->id)->first();

        // A writer without strength.delete: no button, and the action is refused with nothing changed.
        $this->assertFalse(app(AccountAccess::class)->check($writer, (int) $project->city_id, 'strength.delete'));
        $this->get($page)->assertOk()->assertDontSee(__('strength.ui.delete', [], 'ar'));
        Livewire::test(StrengthForm::class, ['projectId' => $project->id])->call('delete')->assertForbidden();
        $this->assertNull(DB::table('project_strength_assessments')->where('id', $row->id)->value('deleted_at'));
        $this->assertFalse(DB::table('account_audit_events')->where('event_type', 'strength.deleted')->exists());

        // The administrator sees the button, deletes, and lands on the project page with the message.
        $admin = $this->as('super.admin');
        $this->assertContains('strength.delete', AccessRoles::capabilities('administrator'));
        $this->get($page)->assertOk()->assertSee(__('strength.ui.delete', [], 'ar'))->assertSee(__('strength.ui.delete_confirm', [], 'ar'));
        Livewire::test(StrengthForm::class, ['projectId' => $project->id])->call('delete')->assertHasNoErrors()
            ->assertRedirect(route('projects.show', ['locale' => 'ar', 'project' => $project->id]));
        $deleted = DB::table('project_strength_assessments')->where('id', $row->id)->first();
        $this->assertNotNull($deleted->deleted_at);
        $event = DB::table('account_audit_events')->where('event_type', 'strength.deleted')->first();
        $this->assertSame($admin->id, (int) $event->actor_account_id);
        $this->assertSame($project->id, (int) $event->subject_id);
        $details = collect(json_decode($event->details, true))->keyBy('field');
        $this->assertSame('1000', (string) $details['monthly_revenue']['before']);
        $this->assertNull($details['monthly_revenue']['after']);
        $this->assertSame('rent', $details['place_status']['before']);

        // Gone from the report, the list and the project page.
        $this->get($page.'/print')->assertNotFound();
        $this->get('/ar/strength')->assertOk()->assertDontSee(route('strength.show', ['locale' => 'ar', 'project' => $project->id]), false);
        $this->get('/ar/projects/'.$project->id)->assertOk()->assertSee('لا يوجد مؤشر قوة بعد');
        $this->get($page)->assertOk()->assertDontSee(__('strength.ui.delete', [], 'ar'));

        // A new assessment reuses the row: fresh answers, a new author, the lock version going on.
        $this->as('role.data-entry');
        $form = Livewire::test(StrengthForm::class, ['projectId' => $project->id])->assertSet('form.lock_version', '0');
        $this->fill($form, $this->answers(['monthly_revenue' => '2000', 'place_status' => 'owned']))->call('save')->assertHasNoErrors()->assertSet('form.lock_version', '2');
        $this->assertSame(1, DB::table('project_strength_assessments')->where('project_id', $project->id)->count());
        $back = DB::table('project_strength_assessments')->where('project_id', $project->id)->first();
        $this->assertSame($row->id, $back->id);
        $this->assertNull($back->deleted_at);
        $this->assertSame(2, (int) $back->lock_version);
        $this->assertSame('owned', $back->place_status);
        $this->assertEquals(2000, $back->monthly_revenue);
        $this->assertSame($writer->id, (int) $back->created_by_account_id);
        $this->get($page.'/print')->assertOk();

        // A stale page (loaded before an edit) cannot delete the newer version.
        $this->as('super.admin');
        $stale = Livewire::test(StrengthForm::class, ['projectId' => $project->id]);
        $this->as('role.data-entry');
        $this->fill(Livewire::test(StrengthForm::class, ['projectId' => $project->id]), ['monthly_revenue' => '2500'])->call('save')->assertHasNoErrors();
        $this->as('super.admin');
        $stale->call('delete')->assertHasErrors('form.lock_version');
        $this->assertNull(DB::table('project_strength_assessments')->where('id', $row->id)->value('deleted_at'));
    }

    public function test_the_form_shows_a_provisional_total_until_every_answer_is_given(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $form = Livewire::test(StrengthForm::class, ['projectId' => $project->id]);
        $this->fill($form, ['profession_type' => 'specialized', 'experience' => 'strong', 'place_status' => '', 'debt' => '', 'debt_amount' => '']);
        $form->assertSee(__('strength.ui.provisional', [], 'ar'))->assertSee(__('strength.ui.pending', [], 'ar'))->assertDontSee('hc-badge-danger', false);
        $this->assertGreaterThan(0, $form->viewData('progress')['missing']);
        $this->assertFalse($form->viewData('progress')['axes']['financial']);
        $this->assertTrue($form->viewData('progress')['axes']['experience']);

        $this->fill($form, $this->answers());
        $this->assertSame(0, $form->viewData('progress')['missing']);
        $status = StrengthScoring::compute($this->answers())['status'];
        $form->assertDontSee(__('strength.ui.pending', [], 'ar'))->assertSee(__('strength.status.'.$status, [], 'ar'));
    }

    public function test_report_shows_the_engine_total_and_the_appendix_the_config_values_in_both_languages(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $this->tag((int) $project->id, (int) $project->career_id, (int) $project->street_id);
        $answers = $this->answers(['experience' => 'none', 'license' => 'needs_wont']); // risk project
        $this->fill(Livewire::test(StrengthForm::class, ['projectId' => $project->id]), $answers)->call('save')->assertHasNoErrors();
        $engine = StrengthScoring::compute($answers);
        $this->assertSame('rejected', $engine['status']);
        $total = StrengthScoring::fixed($engine['total'], 1);

        $page = $this->get('/ar/projects/'.$project->id.'/strength/print')->assertOk()->assertSee($total.' / 100')->assertSee('مؤشر قوة المشروع')->assertSee('أسباب خطورة المشروع')
            ->assertSee(StrengthScoring::render($engine['reject_reasons'][0], 'ar'))->assertSee(__('strength.axes.debt', [], 'ar'))->assertSee('رقم المشروع');
        $page->assertSee(route('strength.appendix', ['locale' => 'ar', 'project' => $project->id]), false);
        $this->get('/ar/projects/'.$project->id.'/strength/appendix')->assertOk()->assertSee('المعايير والمعادلات الحسابية')->assertSee('300')->assertSee((string) config('strength.reject.payback_months'));

        $this->get('/en/projects/'.$project->id.'/strength')->assertOk()->assertSee('Project strength score')->assertSee('Profession and experience');
        $this->get('/en/projects/'.$project->id.'/strength/print')->assertOk()->assertSee('Project strength index')->assertSee('Why the project is at risk')->assertSee($total.' / 100')
            ->assertSee(StrengthScoring::render($engine['reject_reasons'][0], 'en'));
        $this->get('/en/projects/'.$project->id.'/strength/appendix')->assertOk()->assertSee('Criteria and formulas')->assertSee('Monthly net profit of $300 or more');

        // A project without an assessment has no report.
        $other = DB::table('projects')->where('id', '!=', $project->id)->where('city_id', $project->city_id)->orderBy('id')->value('id');
        $this->get('/ar/projects/'.$other.'/strength/print')->assertNotFound();
    }

    /** X17.5: one page of five sections; a writer has every field and one save bar, a reader reads the same values as text. */
    public function test_the_page_holds_every_field_in_sections_and_a_reader_reads_text(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $form = Livewire::test(StrengthForm::class, ['projectId' => $project->id])->assertSeeHtml('x-data="formPage()"')->assertSeeHtml('data-form-bar');
        foreach (StrengthForm::STEPS as $step => $fields) {
            $form->assertSeeHtml('id="step-'.$step.'"');
        }
        $this->fill($form, $this->answers(['debt' => 'needs', 'debt_amount' => '500']))->call('save')->assertHasNoErrors()->assertDispatched('form-saved');
        foreach (['profession_type', 'experience', 'market_demand', 'place_status', 'dedication', 'employment', 'marketing', 'license', 'competition', 'debt'] as $field) {
            $form->assertSeeHtml('wire:model.live="form.'.$field.'"');
        }
        foreach (['currency', 'annual_rent', 'setup_cost', 'monthly_operating', 'monthly_salaries', 'monthly_revenue', 'debt_amount'] as $field) {
            $form->assertSeeHtml('form.'.$field.'"');
        }

        $this->as('role.guest');
        Livewire::test(StrengthForm::class, ['projectId' => $project->id])->assertSee(__('strength.ui.read_only'))->assertSee(__('strength.fields.debt_amount'))
            ->assertSee('500')->assertDontSeeHtml('wire:model')->assertDontSeeHtml('data-form-bar');
    }
}
