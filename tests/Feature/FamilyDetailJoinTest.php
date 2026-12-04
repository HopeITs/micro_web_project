<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Search\SearchModes;
use App\Support\CityContext;
use App\Support\Datasets\DatasetRegistry;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * X8.5d: the person detail sources (search_illness and its siblings) reach the project through the family's provider with index-friendly
 * joins (no derived table for the state in force, the application's project pinned behind the person). This proves the rows did not
 * change: the report's grouped figure, the workspace rows and the Search page rows equal a plain PHP walk over the tables, on seeded rows
 * covering an applicant, a member with a provider, a member without one, deleted members, people and illnesses, a person in two
 * projects, a person with two family rows, a project with two current state rows, one without a state in force and a deleted project.
 */
class FamilyDetailJoinTest extends TestCase
{
    use RefreshDatabase;

    private array $illness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        $this->illness = DB::table('illnesses')->orderBy('id')->limit(3)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->edgeCases();
    }

    private function admin(): WebAccount
    {
        $admin = WebAccount::where('username', 'role.administrator')->firstOrFail();
        $this->actingAs($admin);
        app(CityContext::class)->restrictTo(DB::table('cities')->pluck('id'));

        return $admin;
    }

    private function edgeCases(): void
    {
        $city = (int) DB::table('cities')->orderBy('id')->value('id');
        $now = now();
        $stamp = ['city_id' => $city, 'created_at' => $now, 'updated_at' => $now];
        $states = DB::table('project_states')->orderBy('id')->limit(2)->pluck('id')->all();
        $person = fn (array $extra = []) => DB::table('people')->insertGetId(['first_name' => 'X', 'last_name' => 'Y', 'sex' => 'female'] + $extra + $stamp);
        $family = DB::table('families')->insertGetId(['family_number' => 'X85D-1'] + $stamp);
        $member = fn (int $who, ?int $provider, array $extra = []) => DB::table('family_members')->insertGetId(['family_id' => $family, 'person_id' => $who, 'provider_person_id' => $provider] + $extra + $stamp);
        $number = 90000;
        $project = function (array $history, array $extra = []) use (&$number, $stamp) {
            $id = DB::table('projects')->insertGetId(['project_number' => $number++, 'application_stage' => 'full'] + $extra + $stamp);
            foreach ($history as [$state, $current, $deleted]) {
                DB::table('project_state_history')->insert(['project_id' => $id, 'project_state_id' => $state, 'is_current' => $current, 'deleted_at' => $deleted ? now() : null] + $stamp);
            }

            return $id;
        };
        $apply = fn (int $who, int $to, array $extra = []) => DB::table('project_applicants')->insert(['project_id' => $to, 'person_id' => $who, 'role' => 'مستفيد'] + $extra + $stamp);
        $ill = fn (int $who, int $n, array $extra = []) => DB::table('person_illnesses')->insert(['person_id' => $who, 'illness_id' => $this->illness[$n % count($this->illness)]] + $extra + $stamp);

        // Two current state rows (the later one is in force) and a deleted later one; a plain project; one with no state in force; a deleted one.
        $a = $project([[$states[0], true, false], [$states[1], true, false], [$states[0], true, true]]);
        $b = $project([[$states[0], false, false], [$states[1], true, false]]);
        $none = $project([[$states[0], false, false]]);
        $gone = $project([[$states[0], true, false]], ['deleted_at' => $now]);

        $applicant = $person();           // an applicant without a family row, in two projects
        $apply($applicant, $a);
        $apply($applicant, $b);
        $ill($applicant, 0);
        $ill($applicant, 1, ['deleted_at' => $now]); // a deleted illness

        $second = $person();              // an applicant with their own family row (no provider), in a project without a state and a deleted one
        $member($second, null);
        $apply($second, $none);
        $apply($second, $gone);
        $apply($second, $b, ['deleted_at' => $now]); // a deleted application
        $ill($second, 1);

        $withProvider = $person();        // a member whose family row names the provider: the provider's two projects
        $member($withProvider, $applicant);
        $ill($withProvider, 1);
        $ill($withProvider, 2);

        $withoutProvider = $person();     // a member without a provider and no application of their own: no row
        $member($withoutProvider, null);
        $ill($withoutProvider, 0);

        $deletedRow = $person();          // a deleted family row naming the provider, and a live one without: no row
        $member($deletedRow, $applicant, ['deleted_at' => $now]);
        $member($deletedRow, null);
        $ill($deletedRow, 2);

        $twoRows = $person();             // two live family rows (the provider's, and one of their own with an application): once for each
        $member($twoRows, $applicant);
        $member($twoRows, null);
        $apply($twoRows, $b);
        $ill($twoRows, 0);

        $deletedPerson = $person(['deleted_at' => $now]); // a deleted person: no row
        $member($deletedPerson, $applicant);
        $ill($deletedPerson, 0);
    }

    /**
     * The rows as the desktop joins them, walked in PHP: [detail id, family row id|null, application id, project id, state row in force].
     *
     * @return list<array{0: int, 1: ?int, 2: int, 3: int, 4: int}>
     */
    private function expectedRows(): array
    {
        $people = DB::table('people')->get()->keyBy('id');
        $members = DB::table('family_members')->whereNull('deleted_at')->orderBy('id')->get()->groupBy('person_id');
        $applications = DB::table('project_applicants')->whereNull('deleted_at')->orderBy('id')->get()->groupBy('person_id');
        $projects = DB::table('projects')->whereNull('deleted_at')->get()->keyBy('id');
        $inForce = [];
        foreach (DB::table('project_state_history')->where('is_current', true)->whereNull('deleted_at')->get() as $h) {
            $inForce[$h->project_id] = max($inForce[$h->project_id] ?? 0, (int) $h->id);
        }
        $rows = [];
        foreach (DB::table('person_illnesses')->whereNull('deleted_at')->orderBy('id')->get() as $d) {
            $pe = $people[$d->person_id] ?? null;
            if ($pe === null || $pe->deleted_at !== null) {
                continue;
            }
            foreach ($members[$pe->id] ?? [null] as $fm) {
                foreach ($applications[$fm?->provider_person_id ?? $pe->id] ?? [] as $a) {
                    if (isset($projects[$a->project_id], $inForce[$a->project_id])) {
                        $rows[] = [(int) $d->id, $fm === null ? null : (int) $fm->id, (int) $a->id, (int) $a->project_id, $inForce[$a->project_id]];
                    }
                }
            }
        }

        return $rows;
    }

    private static function sorted(array $rows): array
    {
        $lines = array_map(fn ($r) => implode('|', array_map(fn ($v) => $v ?? '-', $r)), $rows);
        sort($lines);

        return $lines;
    }

    public function test_the_illness_figure_equals_a_php_walk_over_the_tables(): void
    {
        $admin = $this->admin();
        $expected = $this->expectedRows();
        $illnessOf = DB::table('person_illnesses')->pluck('illness_id', 'id');
        $personOf = DB::table('person_illnesses')->pluck('person_id', 'id');
        $count = [];
        $persons = [];
        foreach ($expected as [$detail]) {
            $key = (string) $illnessOf[$detail];
            $count[$key] = ($count[$key] ?? 0) + 1;
            $persons[$key][(int) $personOf[$detail]] = true;
        }
        $this->assertGreaterThan(10, count($expected), 'the seeded rows reach projects');

        $dataset = DatasetRegistry::find('search_illness');
        $spec = ReportDefinition::spec($dataset, ['source' => 'search_illness', 'rows' => ['field' => 'illness'],
            'measures' => [['key' => 'n', 'type' => 'count'], ['key' => 'p', 'type' => 'persons']]]);
        $table = app(ReportQuery::class)->table($admin, $dataset, $spec);
        $actual = [];
        foreach ($table->pivot(0, true)['rows'] as $row) {
            $actual[$row['key']] = [(int) $row['total']['n']['value'], (int) $row['total']['p']['value']];
        }
        $wanted = [];
        foreach ($count as $key => $n) {
            $wanted[$key] = [$n, count($persons[$key])];
        }
        ksort($actual);
        ksort($wanted);
        $this->assertSame($wanted, $actual, 'rows and persons per illness');
        $this->assertSame((float) count($expected), $table->number('n'), 'the grand total counts every row');
    }

    public function test_the_workspace_rows_and_the_search_page_rows_equal_the_php_walk(): void
    {
        $this->admin();
        $expected = $this->expectedRows();
        $cities = DB::table('cities')->pluck('id')->all();

        $dataset = DatasetRegistry::find('search_illness');
        $rows = $dataset->query()->whereIn($dataset->cityColumn(), $cities)->toBase()->reorder()
            ->select(['person_illnesses.id as d', 'fm.id as f', 'a.id as a', 'pr.id as p', 'cs.id as s'])->get()
            ->map(fn ($r) => [(int) $r->d, $r->f === null ? null : (int) $r->f, (int) $r->a, (int) $r->p, (int) $r->s])->all();
        $this->assertSame(self::sorted($expected), self::sorted($rows), 'workspace: every detail row once per family row and application, with the state in force');

        $page = SearchModes::make('illness')->query($cities, [])->get()->map(fn ($r) => [(int) $r->detail_id, (int) $r->project_id])->all();
        $this->assertSame(self::sorted(array_map(fn ($r) => [$r[0], $r[3]], $expected)), self::sorted($page), 'Search page: the same rows');
    }

    public function test_the_educations_rows_equal_the_php_walk(): void
    {
        $this->admin();
        $cities = DB::table('cities')->pluck('id')->all();
        $people = DB::table('people')->get()->keyBy('id');
        $educations = DB::table('person_educations')->whereNull('deleted_at')->orderBy('id')->get()->groupBy('person_id');
        $applications = DB::table('project_applicants')->whereNull('deleted_at')->orderBy('id')->get()->groupBy('person_id');
        $projects = DB::table('projects')->whereNull('deleted_at')->get()->keyBy('id');
        $inForce = [];
        foreach (DB::table('project_state_history')->where('is_current', true)->whereNull('deleted_at')->get() as $h) {
            $inForce[$h->project_id] = true;
        }
        $expected = [];
        foreach (DB::table('family_members')->whereNull('deleted_at')->orderBy('id')->get() as $fm) {
            $pe = $people[$fm->person_id] ?? null;
            if ($pe === null || $pe->deleted_at !== null) {
                continue;
            }
            $own = $fm->provider_person_id === null || (int) $fm->provider_person_id === (int) $fm->person_id;
            foreach ($own ? ($educations[$fm->person_id] ?? [null]) : [null] as $ed) {
                foreach ($applications[$fm->provider_person_id ?? $fm->person_id] ?? [] as $a) {
                    if (isset($projects[$a->project_id], $inForce[$a->project_id])) {
                        $expected[] = [(int) $fm->id, $ed === null ? null : (int) $ed->id, (int) $a->id, (int) $a->project_id];
                    }
                }
            }
        }
        $this->assertNotSame([], $expected);

        $dataset = DatasetRegistry::find('search_educations');
        $rows = $dataset->query()->whereIn($dataset->cityColumn(), $cities)->toBase()->reorder()
            ->select(['family_members.id as f', 'ed.id as e', 'a.id as a', 'pr.id as p'])->get()
            ->map(fn ($r) => [(int) $r->f, $r->e === null ? null : (int) $r->e, (int) $r->a, (int) $r->p])->all();
        $this->assertSame(self::sorted($expected), self::sorted($rows));

        $page = SearchModes::make('educations')->query($cities, [])->get()->map(fn ($r) => [(int) $r->member_id, (int) $r->project_id])->all();
        $this->assertSame(self::sorted(array_map(fn ($r) => [$r[0], $r[3]], $expected)), self::sorted($page));
    }
}
