<?php

namespace Tests\Feature;

use App\Livewire\ChecklistForm;
use App\Livewire\ProjectFollowPath;
use App\Livewire\StepConfirm;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\FollowUp\FollowBoard;
use App\Services\FollowUp\FollowPath;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** X13.11 (owner, 23 Dec 2026): a step is done when its record is complete and a person answered "yes, it is done"; earlier done steps are kept. */
class StepConfirmScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = ['checklists', 'skills_tests', 'price_quotes', 'disbursement_requests', 'equipment_receipts', 'partnership_contracts', 'visits', 'me_visits', 'website_stories', 'attachments'];

    private int $project;

    private int $city;

    private int $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app()->setLocale('ar');
        $p = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'ALP')->whereNull('p.deleted_at')->orderBy('p.id')->first(['p.id', 'p.city_id']);
        [$this->project, $this->city] = [(int) $p->id, (int) $p->city_id];
        $this->person = (int) DB::table('project_applicants')->where('project_id', $p->id)->whereNull('deleted_at')->orderBy('id')->value('person_id');
        $this->state('Accepted');
        foreach (self::TABLES as $table) {
            DB::table($table)->update(['deleted_at' => now()]);
        }
        DB::table('checklist_member_opinions')->update(['deleted_at' => now()]);
        DB::table('account_audit_events')->where('event_type', 'assessments.printed')->delete();
        DB::table('project_follow_steps')->delete();
    }

    private function state(string $name): void
    {
        DB::table('project_state_history')->where('project_id', $this->project)->update(['is_current' => false]);
        DB::table('project_state_history')->insert(['city_id' => $this->city, 'project_id' => $this->project, 'project_state_id' => DB::table('project_states')->where('name_en', $name)->value('id'),
            'changed_on' => '2026-12-01', 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function account(string $name): WebAccount
    {
        return WebAccount::query()->where('username', $name)->firstOrFail();
    }

    private function add(string $table, array $values): int
    {
        return (int) DB::table($table)->insertGetId($values + ['city_id' => $this->city, 'project_id' => $this->project, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function step(string $proof): int
    {
        return (int) DB::table('follow_steps')->where('proof', $proof)->value('id');
    }

    /** @return ?list<string> what the record of a proof misses */
    private function missing(string $proof): ?array
    {
        return app(FollowPath::class)->records([$this->project])[$proof][$this->project] ?? null;
    }

    private function now(string $proof): array
    {
        AccountAccess::forget();

        return collect(app(FollowPath::class)->paths(DB::table('projects')->where('id', $this->project)->get())[$this->project]['steps'])->firstWhere('proof', $proof);
    }

    private function member(string $type, string $name): int
    {
        $position = DB::table('checklist_positions')->where('type', $type)->value('id')
            ?? DB::table('checklist_positions')->insertGetId(['type' => $type, 'name_ar' => $type, 'created_at' => now(), 'updated_at' => now()]);

        return (int) DB::table('checklist_members')->insertGetId(['city_id' => $this->city, 'checklist_position_id' => $position, 'name_ar' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function attach(string $type): void
    {
        static $n = 0;
        $n++;
        $this->add('attachments', ['attachment_type_id' => DB::table('attachment_types')->where('name_en', $type)->value('id'), 'original_name' => "x{$n}.jpg", 'stored_path' => "t/x{$n}.jpg", 'extension' => 'jpg', 'legacy_source' => 'image']);
    }

    public function test_the_checklist_records_are_complete_with_the_parts_of_the_approved_table(): void
    {
        $visitor = $this->member('t', 'زائر');
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();
        $sender = $this->account('role.administrator')->id;
        $row = $this->add('checklists', ['person_id' => $this->person]);
        $table = [
            'checklist_shop_visit' => ['project_visit_date', ['project_visitor_1_id' => [$visitor, 'visitor']]],
            'checklist_home_visit' => ['home_visit_date', ['home_visitor_1_id' => [$visitor, 'visitor']]],
            'skills_test' => ['professional_test_date', ['professional_test_note' => ['حرفي', 'examiner'], 'professional_tester_id' => [$visitor, 'tester']]],
            'team_meeting' => ['team_date', []], 'checklist_committee' => ['committee_date', []],
            'notified' => ['rejection_message_date', ['rejection_message_sender_account_id' => [$sender, 'sender']]],
            'checklist_management_training' => ['management_training_date', ['management_trainer' => ['مدرّب', 'trainer'], 'management_training_place' => ['المركز', 'place']]],
        ];
        foreach ($table as $proof => [$date, $parts]) {
            $this->assertNull($this->missing($proof), $proof);
            DB::table('checklists')->where('id', $row)->update([$date => $today]);
            $this->assertSame(array_column($parts, 1), $this->missing($proof), $proof);
            DB::table('checklists')->where('id', $row)->update(array_map(fn ($p) => $p[0], $parts) + [$date => $tomorrow]);
            $this->assertSame(['past_date'], $this->missing($proof), $proof);
            DB::table('checklists')->where('id', $row)->update([$date => $today]);
            $this->assertSame([], $this->missing($proof), $proof);
        }

        // The opinions: the church needs its text; a key person is named beside the opinion.
        $opinion = fn (int $member, array $values) => DB::table('checklist_member_opinions')->insert($values + ['city_id' => $this->city, 'person_id' => $this->person, 'checklist_member_id' => $member, 'location' => 'k', 'created_at' => now(), 'updated_at' => now()]);
        $church = $this->member('k', FollowPath::CHURCH_MEMBER);
        $mayor = $this->member('k', 'المختار');
        $opinion($church, ['notes' => ' ']);
        $opinion($mayor, ['notes' => 'جيد']);
        $this->assertSame([['text'], ['name']], [$this->missing('church_opinion'), $this->missing('key_people')]);
        $opinion($church, ['notes' => 'موافقة']);
        $opinion($mayor, ['notes' => '', 'name_notes' => 'أبو سمير']);
        $this->assertSame([[], ['name']], [$this->missing('church_opinion'), $this->missing('key_people')], 'the name and the opinion belong to one person');
        $opinion($mayor, ['notes' => 'جيد', 'name_notes' => 'أبو سمير']);
        $this->assertSame([], $this->missing('key_people'));
    }

    public function test_the_other_records_are_complete_with_the_parts_of_the_approved_table(): void
    {
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        // The test form counts in place of the checklist's fields; the result is optional.
        $test = $this->add('skills_tests', []);
        $this->assertSame(['date', 'examiner', 'tester'], $this->missing('skills_test'));
        DB::table('skills_tests')->where('id', $test)->update(['tested_on' => $today, 'tradesperson_name' => 'حرفي', 'volunteer_name' => 'متطوع']);
        $this->assertSame([], $this->missing('skills_test'));

        // The price belongs to the same quote.
        $priced = $this->add('price_quotes', []);
        $item = fn (int $quote, ?int $price) => DB::table('price_quote_items')->insert(['city_id' => $this->city, 'price_quote_id' => $quote, 'item_name' => 'براد', 'unit_price' => $price, 'created_at' => now(), 'updated_at' => now()]);
        $item($priced, 100);
        $this->assertSame(['date', 'supplier'], $this->missing('price_quote'));
        $named = $this->add('price_quotes', ['supplier_name' => 'مورد', 'quoted_on' => $today]);
        $item($named, null);
        $this->assertSame(['priced_item'], $this->missing('price_quote'));
        $item($named, 100);
        $this->assertSame([], $this->missing('price_quote'));

        $order = $this->add('disbursement_requests', ['requested_on' => $today]);
        $this->assertSame(['request_number'], $this->missing('disbursement'));
        DB::table('disbursement_requests')->where('id', $order)->update(['request_number' => '12', 'requested_on' => $tomorrow]);
        $this->assertSame(['past_date'], $this->missing('disbursement'));
        DB::table('disbursement_requests')->where('id', $order)->update(['requested_on' => $today]);
        $this->assertSame([], $this->missing('disbursement'));

        $contract = $this->add('partnership_contracts', []);
        $this->assertNull($this->missing('contract'));
        DB::table('partnership_contracts')->where('id', $contract)->update(['signed_on' => $tomorrow]);
        $this->assertSame(['past_date'], $this->missing('contract'));
        DB::table('partnership_contracts')->where('id', $contract)->update(['signed_on' => $today]);
        $this->assertSame([], $this->missing('contract'));

        $this->attach('Trust Deed');
        $this->assertSame(['contracts'], $this->missing('attachment_legal'));
        $this->attach('Contracts and Approvals');
        $this->assertSame([], $this->missing('attachment_legal'));
        $this->assertNull($this->missing('attachment_hold'));
        $this->attach('Detention');
        $this->assertSame([], $this->missing('attachment_hold'));

        $this->add('equipment_receipts', ['received_on' => $today]);
        $this->assertSame(['delivery_protocol'], $this->missing('equipment_receipt'));
        $this->attach('Delivery Protocol');
        $this->assertSame([], $this->missing('equipment_receipt'));
        $this->assertSame(['invoice'], $this->missing('attachment_financial'));
        $this->attach('Invoice');
        $this->assertSame([], $this->missing('attachment_financial'));

        // The saved visit form is the record of a visit.
        $visit = $this->add('visits', ['kind' => 'mp-op', 'visit_date' => $tomorrow]);
        $this->assertSame(['past_date'], $this->missing('visit_opening'));
        DB::table('visits')->where('id', $visit)->update(['visit_date' => null]);
        $this->assertSame([], $this->missing('visit_opening'));
        $this->add('me_visits', ['person_id' => $this->person, 'visit_number' => '1', 'visit_date' => $today]);
        $this->assertSame([[], null], [$this->missing('me_visit_1'), $this->missing('me_visit_2')]);

        // Every missing part has its name in both languages.
        foreach (array_keys(trans('follow.missing', [], 'ar')) as $key) {
            $this->assertTrue(trans()->has('follow.missing.'.$key, 'en', false), $key);
        }
    }

    public function test_the_question_is_asked_where_the_record_is_saved_and_its_answer_decides(): void
    {
        $admin = $this->account('role.administrator');
        $this->actingAs($admin);
        $contract = $this->step('contract');
        $this->add('partnership_contracts', ['signed_on' => now()->toDateString()]);
        $urls = ["projects/{$this->project}", "applications/{$this->project}/checklist", "applications/{$this->project}/purchases", "applications/{$this->project}/visits",
            "applications/{$this->project}/paper-data", "applications/{$this->project}/purchase-data"];
        foreach ($urls as $url) {
            $this->get('/ar/'.$url)->assertOk()->assertSeeHtml('data-ask-step="'.$contract.'"');
        }
        $this->get('/en/'.$urls[0])->assertOk()->assertSee('Is the step done?');
        app()->setLocale('ar');
        Livewire::test(ProjectFollowPath::class, ['projectId' => $this->project])->assertSee(__('follow.awaiting'))->assertSeeHtml('data-record="complete"');

        // «No» hides the question for this session only: nothing is stored and the step keeps waiting.
        $params = ['projectId' => $this->project, 'cityId' => $this->city];
        Livewire::test(StepConfirm::class, $params)->call('no', $contract)->assertSee(__('follow.ask.left'))->assertDontSeeHtml('data-ask-step="'.$contract.'"');
        Livewire::test(StepConfirm::class, $params)->assertDontSeeHtml('data-ask-step="'.$contract.'"');
        $this->assertSame(0, DB::table('project_follow_steps')->count());
        $this->assertTrue($this->now('contract')['ask']);
        session()->flush();
        $this->actingAs($admin);

        // «Yes» makes it done and tells the rest of the page; a second answer changes nothing.
        $page = Livewire::test(StepConfirm::class, $params)->assertSeeHtml('data-ask-step="'.$contract.'"')->call('yes', $contract)->assertDispatched('project-progress')
            ->assertSee(__('follow.ask.done', ['step' => 'توقيع العقد']))->assertDontSeeHtml('data-ask-step="'.$contract.'"');
        $row = DB::table('project_follow_steps')->first();
        $this->assertSame(['done', 'auto', $admin->id, now()->toDateString()], [$row->status, $row->source, (int) $row->done_by_account_id, substr((string) $row->done_on, 0, 10)]);
        $page->call('yes', $contract)->assertSee(__('follow.board.stale'));
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'follow.step_set')->count());

        // The answer holds while any record exists, and goes with the last one.
        DB::table('partnership_contracts')->where('project_id', $this->project)->whereNull('deleted_at')->update(['signed_on' => now()->addDay()->toDateString()]);
        $this->assertSame('done', $this->now('contract')['status']);
        DB::table('partnership_contracts')->where('project_id', $this->project)->update(['deleted_at' => now()]);
        $this->assertSame(['open', 'none'], [$this->now('contract')['status'], $this->now('contract')['record']]);
    }

    public function test_saving_the_checklist_asks_and_a_partial_record_says_what_is_missing(): void
    {
        $this->actingAs($this->account('role.data-entry'));
        Livewire::test(ChecklistForm::class, ['projectId' => $this->project])->set('form.header.committee_date', now()->toDateString())->call('save')->assertHasNoErrors()->assertDispatched('project-progress');
        $this->assertTrue($this->now('checklist_committee')['ask']);

        $this->add('disbursement_requests', ['requested_on' => now()->toDateString()]);
        $admin = $this->account('role.administrator');
        $this->actingAs($admin);
        $hint = __('follow.partial', ['missing' => __('follow.missing.request_number')]);
        Livewire::test(ProjectFollowPath::class, ['projectId' => $this->project])->assertSee($hint)->assertSeeHtml('data-record="partial"');
        Livewire::test(StepConfirm::class, ['projectId' => $this->project, 'cityId' => $this->city])->assertDontSeeHtml('data-ask-step="'.$this->step('disbursement').'"');
        $board = app(FollowBoard::class);
        $row = collect($board->files($admin, []))->firstWhere('id', $this->project);
        $cell = collect($board->cells($admin, $row, 'accepted'))->firstWhere('id', $this->step('disbursement'));
        $this->assertSame(['partial', true, $hint], [$cell['mark'], $cell['can'], $cell['hint']]);
    }

    public function test_an_account_that_may_not_tick_is_not_asked_and_costs_nothing(): void
    {
        $this->add('partnership_contracts', ['signed_on' => now()->toDateString()]);
        $params = ['projectId' => $this->project, 'cityId' => $this->city];

        // A role that ticks, but not this step (the contract is the lawyer's).
        $this->actingAs($this->account('role.financial'));
        Livewire::test(StepConfirm::class, $params)->assertDontSeeHtml('data-ask-step="'.$this->step('contract').'"')->call('yes', $this->step('contract'));
        $this->assertSame(0, DB::table('project_follow_steps')->count());

        $guest = $this->account('role.guest');
        $this->actingAs($guest);
        app(AccountAccess::class)->check($guest, $this->city);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $this->assertSame([], app(FollowPath::class)->waiting($guest, $this->project, $this->city));
        $this->assertSame(0, $queries);
    }

    /** The output of the command with single spaces. */
    private function keepDone(bool $write = false): string
    {
        Artisan::call('follow:keep-done', $write ? ['--write' => true] : []);

        return (string) preg_replace('/\s+/u', ' ', Artisan::output());
    }

    public function test_the_steps_done_before_stay_done_once(): void
    {
        // Partial (no visitor), complete, taken back before, said «not done» before, not needed, carried over from the old board.
        $this->add('checklists', ['person_id' => $this->person, 'home_visit_date' => '2026-12-01', 'team_date' => '2026-12-01', 'committee_date' => '2026-12-01', 'project_visit_date' => '2026-12-01',
            'rejection_message_date' => '2026-12-01']);
        $this->add('partnership_contracts', ['signed_on' => '2026-12-01']);
        $decided = [['team_meeting', 'open', 'manual', now()], ['checklist_committee', 'open', 'manual', null], ['checklist_shop_visit', 'not_needed', 'manual', null], ['notified', 'done', 'seeded', null], ['price_quote', 'done', 'manual', null]];
        foreach ($decided as [$proof, $status, $source, $deleted]) {
            $this->add('project_follow_steps', ['follow_step_id' => $this->step($proof), 'status' => $status, 'source' => $source, 'done_by_account_id' => $this->account('role.administrator')->id, 'deleted_at' => $deleted]);
        }
        $rows = fn () => DB::table('project_follow_steps')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $before = $rows();

        $this->assertStringContainsString('Would keep 3 step(s) as done: 2 new, 1 used again; 1 of them with an incomplete record.', $this->keepDone());
        $this->assertSame($before, $rows(), 'a report writes nothing');
        $this->assertStringContainsString('Kept 3 step(s)', $this->keepDone(true));
        $after = $rows();
        $this->assertCount(7, $after);
        $this->assertSame(array_slice($before, 1), array_slice($after, 1, 4), 'a live decision is never changed');
        foreach (['checklist_home_visit', 'team_meeting', 'contract'] as $proof) {
            $row = DB::table('project_follow_steps')->where('follow_step_id', $this->step($proof))->first();
            $this->assertSame(['done', 'auto', null, null, null], [$row->status, $row->source, $row->done_on, $row->done_by_account_id, $row->deleted_at], $proof);
            $this->assertSame('done', $this->now($proof)['status'], $proof);
        }
        $this->assertStringContainsString('Kept 0 step(s)', $this->keepDone(true));
        $this->assertSame($after, $rows());

        // The old «not done» decides nothing any more, a tick without a record stays, a carried-over tick stays.
        $this->assertSame(['open', true], [$this->now('checklist_committee')['status'], $this->now('checklist_committee')['ask']]);
        $this->assertSame(['done', 'done', 'not_needed'], [$this->now('price_quote')['status'], $this->now('notified')['status'], $this->now('checklist_shop_visit')['status']]);

        // A record deleted later takes the kept step with it.
        DB::table('partnership_contracts')->where('project_id', $this->project)->update(['deleted_at' => now()]);
        $this->assertSame('open', $this->now('contract')['status']);
    }

    public function test_many_projects_cost_the_same_queries_as_one(): void
    {
        $projects = DB::table('projects')->whereNull('deleted_at')->orderBy('id')->limit(20)->get();
        $path = app(FollowPath::class);
        $path->steps();
        $count = function ($rows) use ($path) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $path->paths($rows);

            return count(DB::getQueryLog());
        };
        $path->paths($projects);
        $this->assertSame($count($projects->take(1)), $count($projects));
    }
}
