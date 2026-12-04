<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\Kobo\KoboCatalog;
use App\Services\Kobo\KoboRules;
use App\Services\Kobo\KoboVisitService;
use App\Services\Kobo\OfflinePack;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Staff\ProjectNotices;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * X10 T3 user scenarios: a visit filled offline is sent with the phone's visit id and stored exactly like the online form stores it
 * (submission, visit, monitoring record, visitors, task, reminder, audit); a repeated send is answered `already_sent`; a visit somebody else
 * added meanwhile does not refuse it; real duplicates and missing answers are refused by the form's keys with nothing written and a
 * keys-only audit row; a revoked capability, another city, an old forms version, a visit deleted on the site and an id used by another
 * project each have their own answer; signed out is a 401.
 */
class OfflineSendScenarioTest extends TestCase
{
    use RefreshDatabase;

    private const OPENING = 'aFAaQVePpXeKJTGU89zGgV';

    private const MONITORING = 'aFqwLzjDcQ4gczMdfUaXNq';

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

    /** The desktop configuration of the two general forms for the project's city (as KoboVisitScenarioTest). */
    private function forms(int $city): void
    {
        DB::table('kobo_forms')->where('city_id', $city)->delete();
        foreach ([[self::OPENING, 'opening', 'visit', null], [self::MONITORING, 'monitoring', 'mevisit', '__010']] as [$uid, $type, $table, $stage]) {
            DB::table('kobo_forms')->insert(['city_id' => $city, 'form_uid' => $uid, 'form_name' => $type.' - general', 'governorate' => 'test', 'visit_type' => $type, 'visit_category' => 'general',
                'target_table' => $table, 'is_active' => true, 'project_number_field' => 'group_mo5jr41/text_fw08u96', 'visitor_choice_field' => 'group_mo5jr41/select_one_ms1dv75',
                'stage_field' => $stage, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** A financed project (loan of 2026-01-10) with tasks and visit notices, and the city's Kobo forms. */
    private function project(int $skip = 0): object
    {
        $project = DB::table('projects')->whereExists(fn ($q) => $q->selectRaw('1')->from('project_applicants as a')->whereColumn('a.project_id', 'projects.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('loans as l')->whereColumn('l.project_id', 'projects.id'))->orderBy('id')->skip($skip)->first();
        foreach (['project_state_history', 'project_tasks', 'web_notices', 'visits', 'me_visits', 'kobo_monitoring_records'] as $table) {
            DB::table($table)->where('project_id', $project->id)->delete();
        }
        DB::table('projects')->where('id', $project->id)->update([
            'project_subcategory_id' => DB::table('project_subcategories')->where('name_ar', 'Shop')->value('id'), 'donor_id' => DB::table('donors')->orderBy('id')->value('id'),
            'project_type_id' => DB::table('project_types')->where('name_ar', 'مشاريع صغيرة')->value('id'), 'fund_type_id' => DB::table('fund_types')->where('name_ar', 'قرض')->value('id'),
        ]);
        $project = DB::table('projects')->where('id', $project->id)->first();
        $lifecycle = app(LifecycleService::class);
        $lifecycle->recordInitial($project, 'Accepted');
        $lifecycle->assignTasks($project, 'f');
        DB::table('loans')->insert(['city_id' => $project->city_id, 'project_id' => $project->id, 'currency' => 'USD', 'amount' => 1000, 'taken_on' => '2026-01-10', 'created_at' => now(), 'updated_at' => now()]);
        $lifecycle->recordInitial($project, 'Financed');
        app(ProjectNotices::class)->generateVisitSchedule($project, '2026-01-10', null);
        $this->forms((int) $project->city_id);

        return $project;
    }

    private function index(string $uid, string $path): int
    {
        return (int) array_search($path, array_column(KoboCatalog::forms()[$uid]['fields'], 'path'), true);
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

    private function beneficiary(object $project): int
    {
        return (int) DB::table('project_applicants')->where('project_id', $project->id)->where('role', 'مستفيد')->value('person_id');
    }

    private function sample(array $field): mixed
    {
        $kind = KoboCatalog::kind($field);

        return match (true) {
            $kind === 'select_one' => $field['choices'] === [] ? 'x' : $field['choices'][0]['code'],
            $kind === 'select_multiple' => $field['choices'] === [] ? [] : [$field['choices'][0]['code']],
            in_array($kind, ['integer', 'decimal'], true) => '5',
            $kind === 'date' => '2026-02-02',
            default => 'x',
        };
    }

    /**
     * What the phone sends: the form prefilled from the pack like the online form, every required question answered except those in $stop.
     *
     * @return array<string, mixed>
     */
    private function body(object $project, string $uid, string $date, array $a = [], array $stop = [], array $extra = []): array
    {
        $account = auth()->user();
        foreach (app(KoboVisitService::class)->form($account, (int) $project->id, null, $uid)['auto'] as $i => $auto) {
            $auto['locked'] || array_key_exists($i, $a) || $a[$i] = $auto['value'];
        }
        foreach (KoboCatalog::forms()[$uid]['fields'] as $i => $field) {
            $rule = KoboRules::for($uid, $field['path']);
            if (! ($rule['required'] ?? false) || KoboCatalog::kind($field) === 'geopoint' || ! empty($field['repeat']) || in_array('a.'.$i, $stop, true) || ! in_array($a[$i] ?? '', ['', []], true)) {
                continue;
            }
            $a[$i] = $this->sample($field);
        }

        return [...['uuid' => (string) Str::uuid(), 'forms_version' => app(OfflinePack::class)->formsVersion($account), 'project' => (int) $project->id, 'form' => $uid, 'person' => '',
            'date' => $date, 'a' => $a, 'r' => [], 'visitors' => [$this->visitor()]], ...$extra];
    }

    private function opening(object $project, string $date = '2026-02-01', array $extra = []): array
    {
        return $this->body($project, self::OPENING, $date, [$this->index(self::OPENING, 'group_mo5jr41/Doner') => 'ACN', $this->index(self::OPENING, 'group_mo5jr41/text_qp0vk54') => 'شارع الجلاء'], [], $extra);
    }

    private function monitoring(object $project, string $stage, string $date = '2026-07-15', array $stop = []): array
    {
        return $this->body($project, self::MONITORING, $date, [$this->index(self::MONITORING, '__010') => $stage], $stop, ['person' => $this->beneficiary($project)]);
    }

    /** Sends; repeat rows the server asks for are completed like a person would (a refusal writes nothing, so the same id is sent again). */
    private function send(array &$body, string $locale = 'ar'): array
    {
        for ($n = 0; $n < 12; $n++) {
            $json = $this->postJson('/'.$locale.'/offline/visits', $body)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
            $filled = false;
            foreach ($json['result'] === 'refused' ? $json['errors'] : [] as $key => $message) {
                if ($message === __('kobo.errors.required', [], $locale) && preg_match('/^r\.(\d+)\.(\d+)\.(\d+)$/', $key, $m) === 1) {
                    $body['r'][(int) $m[1]][(int) $m[2]][(int) $m[3]] = $this->sample(KoboCatalog::forms()[$body['form']]['fields'][(int) $m[3]]);
                    $filled = true;
                }
            }
            if (! $filled) {
                return $json;
            }
        }

        return $json;
    }

    /** @return array<string, int> row counts of everything a visit writes */
    private function rows(): array
    {
        $out = [];
        foreach (['kobo_submissions', 'visits', 'me_visits', 'kobo_monitoring_records', 'kobo_visit_visitors', 'visit_visitors', 'me_visit_visitors'] as $table) {
            $out[$table] = DB::table($table)->count();
        }
        $out['saved'] = DB::table('account_audit_events')->where('event_type', 'kobo.visit_saved')->count();
        $out['tasks'] = DB::table('project_tasks')->where('state', 1)->count();
        $out['seen'] = DB::table('web_notices')->where('seen', true)->count();

        return $out;
    }

    public function test_an_offline_opening_is_stored_like_the_online_one_and_a_repeat_is_already_sent(): void
    {
        $account = $this->as('role.data-entry');
        $project = $this->project();
        $body = $this->opening($project);
        $json = $this->send($body);

        $this->assertSame('accepted', $json['result'], json_encode($json, JSON_UNESCAPED_UNICODE));
        $submission = DB::table('kobo_submissions')->where('id', $json['submission_id'])->first();
        $this->assertSame(route('kobo.visit.show', ['locale' => 'ar', 'submission' => $submission->id]), $json['url']);
        $this->assertSame(__('offline.results.accepted', [], 'ar'), $json['message']);
        $this->assertSame([$body['uuid'], 'web', 'visits', 'local_inserted', self::OPENING], [$submission->root_uuid, $submission->form_version, $submission->local_table, $submission->sync_status, $submission->form_uid]);
        $this->assertNull($submission->kobo_submission_id);
        $raw = json_decode($submission->raw_json, true);
        $this->assertSame((string) $project->project_number, $raw['group_mo5jr41/text_fw08u96']);
        $this->assertSame('Sample donor A', $raw['group_mo5jr41/Doner'], 'The donor of the project file, not what the phone sent.');
        $this->assertSame('شارع الجلاء', $raw['group_mo5jr41/text_qp0vk54']);
        $this->assertSame('2026-02-01', $raw['today']);
        $visit = DB::table('visits')->where('id', $submission->local_record_id)->first();
        $this->assertSame(['O-op', '2026-02-01', (int) $project->id], [$visit->kind, substr($visit->visit_date, 0, 10), (int) $visit->project_id]);
        $this->assertSame(1, $this->task($project->id, 'Opening Visit'));
        $this->assertSame(1, $this->notice($project->id, 'Visit Opening-O'));
        $this->assertSame(1, DB::table('visit_visitors')->where('visit_id', $visit->id)->where('account_id', $this->visitor())->count());
        $this->assertSame(1, DB::table('kobo_visit_visitors')->where('kobo_submission_id', $submission->id)->where('account_id', $this->visitor())->count());
        $this->assertSame(1, DB::table('account_audit_events')->where('event_type', 'kobo.visit_saved')->where('actor_account_id', $account->id)->where('subject_id', $project->id)->count());
        $this->get($json['url'])->assertOk();

        // The same visit sent again (the answer was lost on the way): nothing new is written.
        $before = $this->rows();
        $again = $this->postJson('/en/offline/visits', $body)->assertOk()->json();
        $this->assertSame(['already_sent', $submission->id, route('kobo.visit.show', ['locale' => 'en', 'submission' => $submission->id])], [$again['result'], $again['submission_id'], $again['url']]);
        $this->assertSame(__('offline.results.already_sent', [], 'en'), $again['message']);
        $this->assertSame($before, $this->rows());
        $this->assertSame(1, DB::table('kobo_submissions')->where('root_uuid', $body['uuid'])->count());
    }

    public function test_a_second_opening_is_refused_with_nothing_written_and_audited_without_answers(): void
    {
        $account = $this->as('role.data-entry');
        $project = $this->project();
        $first = $this->opening($project);
        $this->assertSame('accepted', $this->send($first)['result']);
        $before = $this->rows();

        $second = $this->opening($project, '2026-02-03');
        $second['a'][$this->index(self::OPENING, 'group_mo5jr41/text_qp0vk54')] = 'عنوان-سري-للتجربة';
        $json = $this->send($second);
        $this->assertSame('refused', $json['result']);
        $this->assertSame(['visit' => __('kobo.errors.opening_exists', [], 'ar')], $json['errors']);
        $this->assertSame($before, $this->rows(), 'The submission inserted before the check is rolled back.');
        $this->assertSame(0, DB::table('kobo_submissions')->where('root_uuid', $second['uuid'])->count());

        $event = DB::table('account_audit_events')->where('event_type', 'offline.visit_refused')->sole();
        $this->assertSame([$account->id, (int) $project->city_id, 'denied', 'application_entity', (int) $project->id, 'keys:visit'],
            [(int) $event->actor_account_id, (int) $event->city_id, $event->outcome, $event->subject_type, (int) $event->subject_id, $event->decision_locator]);
        $this->assertNull($event->details);
        $this->assertStringNotContainsString('عنوان-سري-للتجربة', json_encode((array) $event, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Sample donor', json_encode((array) $event, JSON_UNESCAPED_UNICODE));
    }

    public function test_an_offline_monitoring_visit_is_stored_like_the_online_one_and_the_same_number_is_refused(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $person = $this->beneficiary($project);
        $body = $this->monitoring($project, 'M&E_1');
        $json = $this->send($body);

        $this->assertSame('accepted', $json['result'], json_encode($json, JSON_UNESCAPED_UNICODE));
        $submission = DB::table('kobo_submissions')->where('id', $json['submission_id'])->first();
        $this->assertSame([$body['uuid'], 'web', 'me_visits'], [$submission->root_uuid, $submission->form_version, $submission->local_table]);
        $visit = DB::table('me_visits')->where('id', $submission->local_record_id)->first();
        $this->assertSame([$person, '1', 'o', '2026-07-15'], [(int) $visit->person_id, $visit->visit_number, $visit->kind, substr($visit->visit_date, 0, 10)]);
        $record = DB::table('kobo_monitoring_records')->where('kobo_submission_id', $submission->id)->first();
        $this->assertSame([(int) $project->id, $person, '1', (int) $visit->id], [(int) $record->project_id, (int) $record->person_id, $record->visit_number, (int) $record->me_visit_id]);
        $this->assertSame(1, $this->task($project->id, 'M1'));
        $this->assertSame(1, $this->notice($project->id, 'Visit M1-O'));
        $this->assertSame(1, DB::table('me_visit_visitors')->where('me_visit_id', $visit->id)->where('account_id', $this->visitor())->count());
        $this->assertSame(1, DB::table('kobo_visit_visitors')->where('kobo_submission_id', $submission->id)->count());

        // A second M1 of the same person (another phone, another id) is refused; M2 is accepted.
        $before = $this->rows();
        $duplicate = $this->monitoring($project, 'M&E_1', '2026-08-01');
        $json = $this->send($duplicate, 'en');
        $this->assertSame(['visit' => __('kobo.errors.number_used', ['number' => 1], 'en')], $json['errors']);
        $this->assertSame($before, $this->rows());
        $next = $this->monitoring($project, 'M&E_2', '2026-09-01');
        $this->assertSame('accepted', $this->send($next)['result']);
        $this->assertSame(1, $this->task($project->id, 'M2'));
    }

    public function test_a_visit_added_by_somebody_else_after_the_download_does_not_refuse(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $this->getJson('/ar/offline/pack/'.$project->city_id)->assertOk();
        $body = $this->monitoring($project, 'M&E_1');

        // Meanwhile the administrator records the opening online.
        $admin = $this->as('role.administrator');
        $service = app(KoboVisitService::class);
        $online = $this->opening($project);
        $online['r'] = [];
        $service->save($admin, (int) $project->id, null, $online, $service->version((int) $project->id, null));
        $this->assertSame(1, DB::table('visits')->where('project_id', $project->id)->count());
        $this->assertNotSame('', (string) DB::table('kobo_submissions')->where('local_table', 'visits')->value('root_uuid'), 'The online path still makes its own id.');

        $this->as('role.data-entry');
        $this->assertSame('accepted', $this->send($body)['result']);
        $this->assertSame(1, DB::table('me_visits')->where('project_id', $project->id)->count());
    }

    public function test_a_missing_required_answer_is_refused_at_its_key_in_the_request_language(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $form = DB::table('kobo_forms')->where('city_id', $project->city_id)->where('form_uid', self::MONITORING)->first();
        $field = collect(app(KoboVisitService::class)->spec($form)['fields'])->first(fn ($f) => $f['group'] === null && $f['role'] === null && $f['auto'] === null && $f['kind'] !== 'geopoint'
            && (KoboRules::for(self::MONITORING, $f['path'])['required'] ?? false) && empty(KoboRules::for(self::MONITORING, $f['path'])['relevant']));
        $this->assertNotNull($field, 'The monitoring form has an always-shown required question.');
        $key = 'a.'.$field['index'];

        foreach (['ar', 'en'] as $locale) {
            $body = $this->monitoring($project, 'M&E_1', '2026-07-15', [$key]);
            $json = $this->send($body, $locale);
            $this->assertSame('refused', $json['result']);
            $this->assertSame([$key => __('kobo.errors.required', [], $locale)], $json['errors']);
            $this->assertSame(__('offline.results.refused', [], $locale), $json['message']);
        }
        $this->assertSame(0, DB::table('kobo_submissions')->whereNull('kobo_submission_id')->count());
        $this->assertSame(['keys:'.$key, 'keys:'.$key], DB::table('account_audit_events')->where('event_type', 'offline.visit_refused')->pluck('decision_locator')->all());

        // A body of the wrong shape is refused at the keys the page knows.
        $body = $this->monitoring($project, 'M&E_1');
        $json = $this->postJson('/en/offline/visits', ['uuid' => 'not-a-uuid', 'visitors' => array_fill(0, 5, '1')] + $body)->assertOk()->json();
        $this->assertSame('refused', $json['result']);
        $this->assertSame(['visit', 'visitors'], array_keys($json['errors']));
    }

    public function test_a_revoked_capability_is_forbidden_and_audited_and_another_city_is_gone(): void
    {
        $account = $this->as('role.data-entry');
        $project = $this->project();
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $project->city_id)->where('capability', 'me_visits.manage')->update(['revoked_at' => now()]);
        $body = $this->monitoring($project, 'M&E_1');
        $json = $this->postJson('/ar/offline/visits', $body)->assertOk()->json();
        $this->assertSame(['result' => 'forbidden', 'message' => __('offline.results.forbidden', [], 'ar')], $json);
        $this->assertSame(1, DB::table('account_audit_events')->where('actor_account_id', $account->id)->where('event_type', 'access.denied')->where('city_id', $project->city_id)->count());
        $this->assertSame(0, DB::table('kobo_submissions')->whereNull('kobo_submission_id')->count());

        // A project of a city the account no longer reads.
        $other = (int) DB::table('cities')->where('id', '<>', $project->city_id)->value('id');
        $foreign = (int) DB::table('projects')->where('city_id', $other)->value('id');
        DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $other)->update(['revoked_at' => now()]);
        $body = $this->opening($project);
        $json = $this->postJson('/ar/offline/visits', ['project' => $foreign] + $body)->assertOk()->json();
        $this->assertSame('gone', $json['result']);
        $this->assertSame('gone', $this->postJson('/ar/offline/visits', ['project' => 99999999] + $body)->assertOk()->json('result'));
        $this->assertSame(0, DB::table('kobo_submissions')->whereNull('kobo_submission_id')->count());
    }

    public function test_old_forms_deleted_visits_and_ids_of_another_project_have_their_own_answer(): void
    {
        $this->as('role.data-entry');
        $project = $this->project();
        $body = $this->opening($project);

        // The forms changed after the download.
        $stale = ['forms_version' => str_repeat('0', 40)] + $body;
        $this->assertSame('form_changed', $this->postJson('/ar/offline/visits', $stale)->assertOk()->json('result'));
        DB::table('kobo_forms')->where('city_id', $project->city_id)->where('form_uid', self::OPENING)->update(['updated_at' => now()->addMinute()]);
        $this->assertSame('form_changed', $this->postJson('/ar/offline/visits', $body)->assertOk()->json('result'));
        $this->assertSame(0, DB::table('kobo_submissions')->whereNull('kobo_submission_id')->count());

        $body = $this->opening($project);
        $json = $this->send($body);
        $this->assertSame('accepted', $json['result']);

        // The same id for another project.
        $other = $this->project(1);
        $body2 = $this->opening($other);
        $conflict = ['uuid' => $body['uuid']] + $body2;
        $this->assertSame('uuid_conflict', $this->postJson('/ar/offline/visits', $conflict)->assertOk()->json('result'));
        $this->assertSame(0, DB::table('visits')->where('project_id', $other->id)->count());

        // Deleted on the site after it was sent: not sent again.
        $admin = $this->as('role.administrator');
        $service = app(KoboVisitService::class);
        $submission = DB::table('kobo_submissions')->where('id', $json['submission_id'])->first();
        $service->delete($admin, (int) $project->id, (int) $submission->id, $service->version((int) $project->id, $submission));
        $this->as('role.data-entry');
        $body['forms_version'] = app(OfflinePack::class)->formsVersion(auth()->user());
        $again = $this->postJson('/ar/offline/visits', $body)->assertOk()->json();
        $this->assertSame(['result' => 'deleted_on_server', 'message' => __('offline.results.deleted_on_server', [], 'ar')], $again);
        $this->assertSame(0, DB::table('visits')->where('project_id', $project->id)->whereNull('deleted_at')->count());
    }

    public function test_signed_out_is_a_json_401(): void
    {
        $project = (int) DB::table('projects')->value('id');
        $this->postJson('/ar/offline/visits', ['uuid' => (string) Str::uuid(), 'project' => $project, 'form' => self::OPENING])->assertStatus(401)->assertHeaderMissing('Location');
        $this->assertSame(0, DB::table('kobo_submissions')->whereNull('kobo_submission_id')->count());
    }
}
