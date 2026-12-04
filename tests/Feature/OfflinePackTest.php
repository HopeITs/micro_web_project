<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\Lifecycle\LifecycleService;
use App\Services\ProjectNumberAllocator;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * X10 T2: the offline session check, one city's pack and the form definitions. Cities follow the visit capabilities (403 and audited
 * otherwise); the pack holds only funded, open, non-rehabilitation projects, never a mobile, national number, amount or e-mail, for any
 * role; it is built with a fixed number of queries and audited with its size; signed out is a JSON 401; the forms answer 304 by ETag.
 */
class OfflinePackTest extends TestCase
{
    use RefreshDatabase;

    private const OPENING = 'aFAaQVePpXeKJTGU89zGgV';

    private const MONITORING = 'aFqwLzjDcQ4gczMdfUaXNq';

    private int $city;

    /** @var list<int>|null projects of the city with people and no loan or visit yet */
    private ?array $free = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->city = (int) DB::table('projects')->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))->orderBy('id')->value('city_id');
    }

    private function as(string $username): WebAccount
    {
        $account = WebAccount::where('username', $username)->firstOrFail();
        $this->actingAs($account);

        return $account;
    }

    private function forms(int $city): void
    {
        DB::table('kobo_forms')->where('city_id', $city)->delete();
        foreach ([[self::OPENING, 'opening', null], [self::MONITORING, 'monitoring', '__010']] as [$uid, $type, $stage]) {
            DB::table('kobo_forms')->insert(['city_id' => $city, 'form_uid' => $uid, 'form_name' => $type, 'governorate' => 'test', 'visit_type' => $type, 'visit_category' => 'general',
                'target_table' => $type === 'opening' ? 'visit' : 'mevisit', 'is_active' => true, 'project_number_field' => 'group_mo5jr41/text_fw08u96',
                'visitor_choice_field' => 'group_mo5jr41/select_one_ms1dv75', 'stage_field' => $stage, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** A project of the test city in the given state (funded ones with a loan), of the chosen kind. */
    private function project(int $skip, string $state = 'Financed', string $kind = 'other'): object
    {
        $this->free ??= DB::table('projects')->where('city_id', $this->city)->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('loans as l')->whereColumn('l.project_id', 'projects.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('visits as v')->whereColumn('v.project_id', 'projects.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('me_visits as m')->whereColumn('m.project_id', 'projects.id'))
            ->orderBy('id')->pluck('id')->all();
        $this->assertArrayHasKey($skip, $this->free, 'Enough synthetic projects in the city.');
        $project = DB::table('projects')->where('id', $this->free[$skip])->first();
        DB::table('project_state_history')->where('project_id', $project->id)->delete();
        DB::table('projects')->where('id', $project->id)->update([
            'project_subcategory_id' => DB::table('project_subcategories')->where('name_ar', 'Shop')->value('id'),
            'project_type_id' => DB::table('project_types')->where('name_ar', $kind === 'rehab' ? 'ترميم' : 'مشاريع صغيرة')->value('id'),
            'fund_type_id' => DB::table('fund_types')->where('name_ar', $kind === 'rehab' ? 'منحة' : 'قرض')->value('id'),
            'place_address' => 'شارع الجلاء '.$skip,
        ]);
        $project = DB::table('projects')->where('id', $project->id)->first();
        $lifecycle = app(LifecycleService::class);
        if ($state === 'Waiting') {
            $lifecycle->recordInitial($project, 'Waiting');

            return $project;
        }
        $lifecycle->recordInitial($project, 'Accepted');
        DB::table('loans')->insert(['city_id' => $project->city_id, 'project_id' => $project->id, 'currency' => 'USD', 'amount' => 4321.75, 'taken_on' => '2026-01-10', 'created_at' => now(), 'updated_at' => now()]);
        $lifecycle->recordInitial($project, 'Financed');
        if ($state !== 'Financed') {
            $lifecycle->recordInitial($project, $state);
        }

        return $project;
    }

    private function pack(): array
    {
        return $this->getJson('/ar/offline/pack/'.$this->city)->assertOk()->json();
    }

    public function test_session_lists_the_cities_by_capability_and_other_cities_are_refused_and_audited(): void
    {
        $account = $this->as('role.data-entry');
        $cities = DB::table('cities')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertGreaterThanOrEqual(2, count($cities));
        [$first, $second] = array_values(array_diff($cities, [$this->city])) + [1 => null];
        // City 1: opening only; city 2: neither visits.manage nor me_visits.manage.
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $this->city)->where('capability', 'me_visits.manage')->update(['revoked_at' => now()]);
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $first)->whereIn('capability', ['visits.manage', 'me_visits.manage'])->update(['revoked_at' => now()]);

        $session = $this->getJson('/ar/offline/session')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
        $this->assertSame(['id' => $account->id, 'username' => 'role.data-entry'], $session['account']);
        $this->assertNotEmpty($session['csrf']);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $session['forms_version']);
        $byId = collect($session['cities'])->keyBy('id');
        $this->assertTrue($byId[$this->city]['opening']);
        $this->assertFalse($byId[$this->city]['monitoring']);
        $this->assertSame((string) DB::table('cities')->where('id', $this->city)->value('name_ar'), $byId[$this->city]['name']);
        $this->assertFalse($byId->has($first), 'A city without visits.manage and me_visits.manage is not offered.');
        $this->assertSame(['id', 'code', 'name', 'opening', 'monitoring'], array_keys($session['cities'][0]));
        if ($second !== null) {
            $this->assertTrue($byId[$second]['opening'] && $byId[$second]['monitoring']);
        }
        // Monitoring flag alone.
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $this->city)->where('capability', 'me_visits.manage')->update(['revoked_at' => null]);
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $this->city)->where('capability', 'visits.manage')->update(['revoked_at' => now()]);
        $city = collect($this->getJson('/en/offline/session')->json('cities'))->firstWhere('id', $this->city);
        $this->assertSame([false, true], [$city['opening'], $city['monitoring']]);
        $this->assertSame((string) DB::table('cities')->where('id', $this->city)->value('name_en'), $city['name']);

        $this->getJson('/ar/offline/pack/'.$first)->assertForbidden();
        $this->assertSame(1, DB::table('account_audit_events')->where('actor_account_id', $account->id)->where('event_type', 'access.denied')->where('city_id', $first)->count());
        $this->assertSame(0, DB::table('account_audit_events')->where('event_type', 'offline.pack_downloaded')->count());

        // A role without visit capabilities: no city, no pack.
        $financial = $this->as('role.financial');
        $this->assertSame([], $this->getJson('/ar/offline/session')->assertOk()->json('cities'));
        $this->getJson('/ar/offline/pack/'.$this->city)->assertForbidden();
        $this->assertSame(1, DB::table('account_audit_events')->where('actor_account_id', $financial->id)->where('event_type', 'access.denied')->where('city_id', $this->city)->count());
        $this->getJson('/ar/offline/pack/99999')->assertForbidden();
        // The monitoring role keeps both kinds (its role table holds visits.manage and me_visits.manage).
        $this->as('role.monitoring');
        $city = collect($this->getJson('/ar/offline/session')->json('cities'))->firstWhere('id', $this->city);
        $this->assertSame([true, true], [$city['opening'], $city['monitoring']]);
    }

    public function test_the_pack_holds_only_funded_open_projects_that_take_visits(): void
    {
        $this->as('role.data-entry');
        $financed = $this->project(0);
        $accepted = $this->project(1, 'Accepted');
        $excluded = ['waiting' => $this->project(2, 'Waiting'), 'rehab' => $this->project(3, 'Financed', 'rehab'), 'finished' => $this->project(4, 'Finished'),
            'canceled' => $this->project(5, 'Canceled'), 'closed' => $this->project(6, 'Closed')];
        $person = (int) DB::table('project_applicants')->where('project_id', $financed->id)->where('role', 'مستفيد')->value('person_id')
            ?: (int) DB::table('project_applicants')->where('project_id', $financed->id)->value('person_id');
        DB::table('visits')->insert(['city_id' => $this->city, 'project_id' => $financed->id, 'kind' => 'O-op', 'visit_date' => '2026-02-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('me_visits')->insert(['city_id' => $this->city, 'project_id' => $financed->id, 'person_id' => $person, 'kind' => 'o', 'visit_number' => '1', 'visit_date' => '2026-07-01', 'profit' => 98765, 'created_at' => now(), 'updated_at' => now()]);

        $pack = $this->pack();
        $ids = array_column($pack['projects'], 'id');
        $this->assertContains((int) $financed->id, $ids);
        $this->assertContains((int) $accepted->id, $ids);
        foreach ($excluded as $why => $project) {
            $this->assertNotContains((int) $project->id, $ids, $why.' is not in the pack.');
        }
        $this->assertSame(['id', 'code', 'name', 'opening', 'monitoring'], array_keys($pack['city']));
        $this->assertSame(now()->toDateString(), $pack['today']);
        $this->assertContains('role.monitoring', array_column($pack['visitors'], 'name'));
        $this->assertSame(['id', 'name'], array_keys($pack['visitors'][0]));

        $row = collect($pack['projects'])->firstWhere('id', $financed->id);
        $this->assertSame(['id', 'number', 'name', 'beneficiary', 'loan_date', 'vehicle', 'category', 'opened', 'people', 'used', 'known'], array_keys($row));
        $this->assertSame(ProjectNumberAllocator::display((string) DB::table('cities')->where('id', $this->city)->value('code'), (int) $financed->project_number), $row['number']);
        $this->assertSame('2026-01-10', $row['loan_date']);
        $this->assertFalse($row['vehicle']);
        $this->assertSame('general', $row['category']);
        $this->assertSame(['O-op'], $row['opened']);
        $this->assertSame([['person' => $person, 'kind' => 'o', 'number' => '1']], $row['used']);
        $this->assertSame(['id', 'name', 'role', 'beneficiary'], array_keys($row['people'][0]));
        $this->assertSame($row['people'][0]['name'], $row['beneficiary']);
        $this->assertSame(['donor', 'career', 'area', 'address', 'plate', 'car_type'], array_keys($row['known']));
        $this->assertSame(['شارع الجلاء 0'], $row['known']['address']);
    }

    public function test_the_pack_never_holds_mobile_national_number_amounts_or_email_for_any_role(): void
    {
        $this->as('role.administrator');
        $project = $this->project(0);
        $this->project(1);
        $person = (int) DB::table('project_applicants')->where('project_id', $project->id)->value('person_id');
        DB::table('people')->where('id', $person)->update(['mobile' => '0999111222', 'mobile_2' => '0988777666', 'national_number' => '05550001112', 'mother_name' => 'أمّ-سرية',
            'home_address' => 'عنوان-المنزل-السري', 'birth_date' => '1977-07-07']);
        DB::table('me_visits')->insert(['city_id' => $this->city, 'project_id' => $project->id, 'person_id' => $person, 'kind' => 'o', 'visit_number' => '1', 'profit' => 98765.5, 'created_at' => now(), 'updated_at' => now()]);
        $emails = DB::table('web_accounts')->whereNotNull('email')->pluck('email')->all();

        foreach (['role.administrator', 'role.data-entry', 'role.monitoring'] as $username) {
            $this->as($username);
            $raw = $this->get('/ar/offline/pack/'.$this->city)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
            $this->assertContains((int) $project->id, array_column(json_decode($raw, true)['projects'], 'id'));
            foreach (['0999111222', '0988777666', '05550001112', 'أمّ-سرية', 'عنوان-المنزل-السري', '1977-07-07', '4321', '98765', ...$emails] as $value) {
                $this->assertStringNotContainsString($value, $raw, $username.': '.$value);
            }
            foreach (['mobile', 'phone', 'national', 'amount', 'email', 'profit', 'currency', 'mother', 'birth'] as $key) {
                $this->assertDoesNotMatchRegularExpression('/"[a-z_0-9]*'.$key.'[a-z_0-9]*"\s*:/i', $raw, $username.': key '.$key);
            }
        }
    }

    public function test_the_pack_is_small_built_in_a_fixed_number_of_queries_and_audited(): void
    {
        $account = $this->as('role.data-entry');
        foreach (range(0, 2) as $skip) {
            $this->project($skip);
        }
        DB::enableQueryLog();
        $pack = $this->pack();
        $few = count(DB::getQueryLog());
        DB::flushQueryLog();
        $count = count($pack['projects']);
        $this->assertGreaterThanOrEqual(3, $count);
        foreach (range(3, 8) as $skip) {
            $this->project($skip);
        }
        DB::flushQueryLog();
        $raw = $this->get('/ar/offline/pack/'.$this->city)->assertOk()->getContent();
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();
        $more = count(json_decode($raw, true)['projects']);
        $this->assertGreaterThanOrEqual($count + 6, $more);
        $this->assertSame($few, $many, 'The number of queries does not grow with the number of projects.');
        $this->assertLessThanOrEqual(40, $many);
        $this->assertLessThan(1024 * $more, strlen($raw), 'Under 1 KB per project.');

        $event = DB::table('account_audit_events')->where('event_type', 'offline.pack_downloaded')->orderByDesc('id')->first();
        $this->assertSame(2, DB::table('account_audit_events')->where('event_type', 'offline.pack_downloaded')->count());
        $this->assertSame($account->id, (int) $event->actor_account_id);
        $this->assertSame($this->city, (int) $event->city_id);
        $this->assertSame('succeeded', $event->outcome);
        $details = collect(json_decode((string) $event->details, true))->pluck('after', 'field')->all();
        $this->assertEquals(['projects' => $more, 'bytes' => strlen($raw)], $details);
    }

    public function test_signed_out_gets_a_json_401_never_a_redirect(): void
    {
        foreach (['/ar/offline/session', '/en/offline/session'] as $url) {
            $this->get($url)->assertStatus(401)->assertJson(['error' => 'signed_out'])->assertHeaderMissing('Location');
            $this->getJson($url)->assertStatus(401)->assertJson(['error' => 'signed_out']);
        }
        $this->getJson('/ar/offline/pack/'.$this->city)->assertStatus(401);
        $this->getJson('/ar/offline/forms')->assertStatus(401);
        // A disabled account is signed out too.
        $account = $this->as('role.data-entry');
        DB::table('web_accounts')->where('id', $account->id)->update(['disabled_at' => now()]);
        $this->getJson('/ar/offline/session')->assertStatus(401)->assertJson(['error' => 'signed_out']);
    }

    public function test_forms_are_keyed_by_city_and_answer_304_while_unchanged(): void
    {
        $this->as('role.data-entry');
        $this->forms($this->city);
        $version = $this->getJson('/ar/offline/session')->json('forms_version');

        $response = $this->getJson('/ar/offline/forms')->assertOk()->assertHeader('ETag', '"'.$version.'"');
        $this->assertSame($version, $response->json('forms_version'));
        $forms = $response->json('forms');
        $opening = $forms[$this->city.':'.self::OPENING];
        $this->assertArrayHasKey($this->city.':'.self::MONITORING, $forms);
        $this->assertSame(['city', 'uid', 'name', 'type', 'category', 'fixed_stage', 'spec', 'rules'], array_keys($opening));
        $this->assertSame(['opening', 'general', $this->city], [$opening['type'], $opening['category'], $opening['city']]);
        $this->assertSame(['uid', 'fields', 'groups'], array_keys($opening['spec']));
        $this->assertSame('project', collect($opening['spec']['fields'])->firstWhere('path', 'group_mo5jr41/text_fw08u96')['role']);
        $this->assertNotEmpty($opening['rules']);
        foreach ($opening['rules'] as $rule) {
            $this->assertSame([], array_diff(array_keys($rule), ['required', 'relevant', 'constraint', 'message', 'hint', 'appearance']));
        }

        $this->withHeaders(['If-None-Match' => '"'.$version.'"'])->get('/ar/offline/forms')->assertStatus(304);
        // A changed form row changes the version.
        DB::table('kobo_forms')->where('city_id', $this->city)->where('form_uid', self::OPENING)->update(['updated_at' => now()->addMinute()]);
        $fresh = $this->withHeaders(['If-None-Match' => '"'.$version.'"'])->get('/ar/offline/forms')->assertOk();
        $this->assertNotSame($version, $fresh->json('forms_version'));
        $this->assertSame($fresh->json('forms_version'), $this->getJson('/ar/offline/session')->json('forms_version'));
    }
}
