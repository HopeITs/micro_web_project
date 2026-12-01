<?php

namespace Tests\Feature;

use App\Livewire\MeVisitForm;
use App\Livewire\ProjectVisits;
use App\Livewire\VisitForm;
use App\Models\WebAccount;
use App\Services\Field\MonitoringVisitService;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Staff\ProjectNotices;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** V-OLD: with `field.legacy_visit_entry` off (the default) the old visit forms only read; the administrator alone corrects an old visit. */
class VisitArchiveScenarioTest extends TestCase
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

    private function visitor(): int
    {
        return (int) WebAccount::where('username', 'role.monitoring')->value('id');
    }

    /** A financed project (loan of 2026-01-10) with its follow-up tasks and visit notices, of the chosen kind. */
    private function project(int $skip = 0, string $kind = 'other'): object
    {
        $project = DB::table('projects')->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('loans as l')->whereColumn('l.project_id', 'projects.id'))->orderBy('id')->skip($skip)->first();
        foreach (['project_state_history', 'project_tasks', 'web_notices', 'visits', 'me_visits'] as $table) {
            DB::table($table)->where('project_id', $project->id)->delete();
        }
        $sub = DB::table('project_subcategories')->where('name_ar', $kind === 'vehicle' ? 'Taxi' : 'Shop')->value('id');
        DB::table('projects')->where('id', $project->id)->update([
            'project_subcategory_id' => $sub, 'donor_id' => DB::table('donors')->orderBy('id')->value('id'),
            'project_type_id' => DB::table('project_types')->where('name_ar', $kind === 'rehab' ? 'ترميم' : 'مشاريع صغيرة')->value('id'),
            'fund_type_id' => DB::table('fund_types')->where('name_ar', $kind === 'rehab' ? 'منحة' : 'قرض')->value('id'),
        ]);
        $project = DB::table('projects')->where('id', $project->id)->first();
        $lifecycle = app(LifecycleService::class);
        $lifecycle->recordInitial($project, 'Accepted');
        $lifecycle->assignTasks($project, 'f');
        DB::table('loans')->insert(['city_id' => $project->city_id, 'project_id' => $project->id, 'currency' => 'USD', 'amount' => 1000, 'taken_on' => '2026-01-10', 'created_at' => now(), 'updated_at' => now()]);
        $lifecycle->recordInitial($project, 'Financed');
        app(ProjectNotices::class)->generateVisitSchedule($project, '2026-01-10', null);

        return $project;
    }

    private function state(int $projectId): ?string
    {
        return DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')->where('h.project_id', $projectId)->where('h.is_current', true)->value('s.name_en');
    }

    private function task(int $projectId, string $name): int
    {
        return (int) DB::table('project_tasks as t')->join('task_definitions as d', 'd.id', '=', 't.task_definition_id')->where('t.project_id', $projectId)->where('d.name_ar', $name)->value('t.state');
    }

    private function notice(int $projectId, string $body): ?int
    {
        $seen = DB::table('web_notices')->where('project_id', $projectId)->whereNull('account_id')->where('body', $body)->value('seen');

        return $seen === null ? null : (int) $seen;
    }

    private function opening(object $project, array $extra = [])
    {
        $street = DB::table('streets')->where('city_id', $project->city_id)->orderByDesc('id')->value('id');
        $page = Livewire::test(VisitForm::class, ['projectId' => $project->id, 'kind' => 'O-op'])->set('date', '2026-02-01')->set('q.1.value', '1')->set('q.1.text', 'افتُتح في الموعد')
            ->set('q.4.value', '3')->set('office.1.value', '2')->set('street_id', (string) $street)->set('place_note', 'شارع جديد')->set('visitors.0', (string) $this->visitor());
        foreach ($extra as $key => $value) {
            $page->set($key, $value);
        }

        return $page->call('save');
    }

    /** Fills every M&E question with its first answer. */
    private function meForm(object $project, int $person, string $profit = '100000', ?string $number = null)
    {
        $page = Livewire::test(MeVisitForm::class, ['projectId' => $project->id, 'personId' => $person, 'visitId' => null, 'suggested' => $number]);
        foreach (app(MonitoringVisitService::class)->questionnaire('o') as $section) {
            foreach ($section->questions as $q) {
                $page->set('a.'.$q->id, (string) $q->answers->first()->id);
            }
        }

        return $page->set('date', '2026-07-15')->set('profit', $profit)->set('visitors.0.account', (string) $this->visitor())->set('visitors.0.mark', 'جيد');
    }

    private function beneficiary(object $project): int
    {
        return (int) DB::table('project_applicants')->where('project_id', $project->id)->where('role', 'مستفيد')->value('person_id');
    }

    /** Old opening and M&E visits written while the old forms were still open. */
    private function archive(): array
    {
        config(['field.legacy_visit_entry' => true]);
        $this->as('role.data-entry');
        $project = $this->project();
        $this->opening($project)->assertHasNoErrors();
        $this->meForm($project, $this->beneficiary($project))->call('save')->assertHasNoErrors();
        config(['field.legacy_visit_entry' => false]);

        return [$project, DB::table('me_visits')->where('project_id', $project->id)->first()];
    }

    public function test_data_entry_and_monitoring_only_read_the_old_visits(): void
    {
        [$project, $me] = $this->archive();
        foreach (['role.data-entry', 'role.monitoring'] as $user) {
            $this->as($user);
            $this->get('/ar/applications/'.$project->id.'/visits')->assertOk()->assertSeeLivewire(ProjectVisits::class)
                ->assertSee(__('visits.done', [], 'ar'))->assertSee(__('visits.archive_note', [], 'ar'))
                ->assertSee(route('kobo.visit.create', ['locale' => 'ar', 'project' => $project->id]), false)
                ->assertDontSee('/visits/O-cl', false)->assertDontSee('/me-visits/new/', false);
            $this->get('/en/applications/'.$project->id.'/visits')->assertOk()->assertSee(__('visits.done', [], 'en'))->assertSee(__('kobo.new_visit', [], 'en'));
            $this->get('/ar/applications/'.$project->id.'/visits/O-op')->assertOk()->assertSeeLivewire(VisitForm::class);
            $this->get('/ar/applications/'.$project->id.'/me-visits/'.$me->id)->assertOk()->assertSeeLivewire(MeVisitForm::class);
            Livewire::test(VisitForm::class, ['projectId' => $project->id, 'kind' => 'O-op'])->assertDontSee(__('visits.save'))->assertDontSee(__('visits.delete'))
                ->set('q.1.value', '0')->call('save')->assertForbidden();
            Livewire::test(VisitForm::class, ['projectId' => $project->id, 'kind' => 'O-op'])->call('delete')->assertForbidden();
            Livewire::test(MeVisitForm::class, ['projectId' => $project->id, 'personId' => $me->person_id, 'visitId' => $me->id])->call('save')->assertForbidden();
            Livewire::test(MeVisitForm::class, ['projectId' => $project->id, 'personId' => $me->person_id, 'visitId' => $me->id])->call('delete')->assertForbidden();
        }
        $this->assertSame(1, DB::table('visits')->where('project_id', $project->id)->whereNull('deleted_at')->count());
        $this->assertSame(1, DB::table('me_visits')->where('project_id', $project->id)->whereNull('deleted_at')->count());
    }

    public function test_no_old_form_adds_a_visit_any_more(): void
    {
        [$project] = $this->archive();
        $this->as('role.data-entry');
        $this->get('/ar/applications/'.$project->id.'/visits/O-cl')->assertNotFound();
        $this->get('/ar/applications/'.$project->id.'/me-visits/new/'.$this->beneficiary($project))->assertNotFound();
        Livewire::test(VisitForm::class, ['projectId' => $project->id, 'kind' => 'O-cl'])->assertNotFound();
        $this->as('role.administrator');
        $this->get('/ar/applications/'.$project->id.'/visits/O-cl')->assertNotFound();
        $this->get('/ar/applications/'.$project->id.'/me-visits/new/'.$this->beneficiary($project))->assertNotFound();
        $this->assertSame(1, DB::table('visits')->where('project_id', $project->id)->count());
    }

    public function test_the_administrator_edits_and_deletes_an_old_visit(): void
    {
        [$project, $me] = $this->archive();
        $this->as('role.administrator');
        $page = Livewire::test(VisitForm::class, ['projectId' => $project->id, 'kind' => 'O-op'])->assertSee(__('visits.save'))->assertSee(__('visits.delete'));
        $page->set('q.1.text', 'صُحّح')->call('save')->assertHasNoErrors();
        $this->assertSame('صُحّح', DB::table('visit_answers')->where('visit_id', DB::table('visits')->where('project_id', $project->id)->value('id'))->where('question_number', 1)->value('answer_text'));
        Livewire::test(MeVisitForm::class, ['projectId' => $project->id, 'personId' => $me->person_id, 'visitId' => $me->id])->assertSee(__('visits.delete'))->call('delete')->assertHasNoErrors();
        Livewire::test(VisitForm::class, ['projectId' => $project->id, 'kind' => 'O-op'])->call('delete')->assertHasNoErrors();
        $this->assertSame(0, DB::table('visits')->where('project_id', $project->id)->whereNull('deleted_at')->count());
        $this->assertSame(0, DB::table('me_visits')->where('project_id', $project->id)->whereNull('deleted_at')->count());
    }

    public function test_a_guest_is_still_refused_the_page(): void
    {
        [$project] = $this->archive();
        $this->as('role.guest');
        $this->get('/ar/applications/'.$project->id.'/visits')->assertForbidden();
    }
}
