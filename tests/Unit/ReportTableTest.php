<?php

namespace Tests\Unit;

use App\Models\WebAccount;
use App\Services\AccountProvisioner;
use App\Services\People\Households;
use App\Services\Reports\ProjectReportFilters;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportTable;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DetailRowsDataset;
use App\Support\Datasets\FamilyMembersDataset;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\MeetingsSearchDataset;
use App\Support\Datasets\PeopleDataset;
use App\Support\Datasets\ProjectsDataset;
use App\Support\Datasets\ReportSpec;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticSearchSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * X6.3 R1: the statistical report engine (ReportQuery::table()) on the synthetic data — several measures with their own conditions and
 * percents, named groups, number bands, the applicant's education / work / home type, distinct beneficiaries and families, and the
 * city and contact rules for a limited account.
 */
class ReportTableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(SyntheticSearchSeeder::class);
        app()->setLocale('ar');
    }

    private function account(string $username): WebAccount
    {
        return WebAccount::where('username', $username)->firstOrFail();
    }

    private function table(string $username, Dataset $dataset, array $spec): ReportTable
    {
        return app(ReportQuery::class)->table($this->account($username), $dataset, ReportSpec::fromArray($spec));
    }

    /** @return array<string, float|null> row key => total of one measure */
    private function totals(ReportTable $table, string $measure): array
    {
        return collect($table->pivot(0, true)['rows'])->mapWithKeys(fn ($r) => [$r['key'] => $r['total'][$measure]['value']])->all();
    }

    /** The owner person of every live project, as the statistics page reads it (else its first applicant). */
    private function owners(bool $fallback = true): array
    {
        $out = [];
        foreach (DB::table('projects')->whereNull('deleted_at')->get(['id', 'city_id']) as $project) {
            $applicants = DB::table('project_applicants')->where('project_id', $project->id)->whereNull('deleted_at')->orderBy('id')->get(['person_id', 'role']);
            $owner = $applicants->firstWhere('role', ProjectReportFilters::BENEFICIARY_ROLE)?->person_id ?? ($fallback ? $applicants->min('person_id') : null);
            $out[$project->id] = ['city' => (int) $project->city_id, 'person' => $owner === null ? null : (int) $owner];
        }

        return $out;
    }

    public function test_several_measures_side_by_side_with_their_own_conditions_and_percents(): void
    {
        $table = $this->table('role.administrator', new ProjectsDataset, ['rows' => 'city', 'columns' => 'stage', 'measures' => [
            ['key' => 'applicants', 'type' => 'count', 'percent' => 'column', 'label' => 'المتقدمون'],
            ['key' => 'funded', 'type' => 'count', 'filters' => [['field' => 'funded', 'op' => 'in', 'values' => ['funded']]], 'percent' => 'row'],
            ['key' => 'beneficiaries', 'type' => 'persons'],
            ['key' => 'families', 'type' => 'families'],
        ]]);
        $pivot = $table->pivot(0, true);
        $this->assertSame(['applicants', 'funded', 'beneficiaries', 'families'], array_column($pivot['measures'], 'key'));
        $this->assertSame('المتقدمون', $pivot['measures'][0]['label']);

        // "Applicants" is exactly the single-measure count; "funded" is the count of the report filtered on funded.
        $admin = $this->account('role.administrator');
        $all = app(ReportQuery::class)->run($admin, new ProjectsDataset, ReportSpec::fromArray(['rows' => 'city', 'columns' => 'stage']))->pivot(0, true);
        $funded = app(ReportQuery::class)->run($admin, new ProjectsDataset, ReportSpec::fromArray(['rows' => 'city',
            'filters' => [['field' => 'funded', 'op' => 'in', 'values' => ['funded']]]]))->pivot(0, true);
        $byRow = collect($pivot['rows'])->keyBy('key');
        foreach ($all['rows'] as $row) {
            $this->assertSame((int) $row['total'], (int) $byRow[$row['key']]['total']['applicants']['value']);
            foreach ($row['cells'] as $col => $value) {
                $this->assertSame((int) ($value ?? 0), (int) ($byRow[$row['key']]['cells'][$col]['applicants']['value'] ?? 0));
            }
        }
        $this->assertGreaterThan(0, (int) $funded['grand']);
        foreach ($funded['rows'] as $row) {
            $this->assertSame((int) $row['total'], (int) $byRow[$row['key']]['total']['funded']['value']);
        }
        $this->assertSame(DB::table('projects')->whereNull('deleted_at')->count(), (int) $pivot['grand']['applicants']['value']);
        $this->assertSame((int) $funded['grand'], (int) $pivot['grand']['funded']['value']);

        // Percent of the column: each column adds up to 100; percent of the row: each row adds up to 100.
        foreach ($pivot['cols'] as $col) {
            $sum = array_sum(array_map(fn ($r) => $r['cells'][$col['key']]['applicants']['pct'] ?? 0, $pivot['rows']));
            $this->assertEqualsWithDelta(100.0, $sum, 0.0001);
        }
        foreach ($pivot['rows'] as $row) {
            if ((int) $row['total']['funded']['value'] > 0) {
                $this->assertEqualsWithDelta(100.0, array_sum(array_map(fn ($c) => $c['funded']['pct'] ?? 0, $row['cells'])), 0.0001);
                $this->assertEqualsWithDelta(100.0, $row['total']['funded']['pct'], 0.0001);
            }
        }
        $this->assertNull($pivot['grand']['beneficiaries']['pct']);

        // Beneficiaries: each owner once; families: each owner's household once.
        $owners = collect($this->owners())->pluck('person')->filter()->unique();
        $this->assertSame($owners->count(), (int) $pivot['grand']['beneficiaries']['value']);
        $households = $owners->map(function (int $person) {
            $first = Households::membershipsOf($person)->first();

            return $first === null ? 'p'.$person : $first->family_id.'-'.$first->head_id;
        })->unique();
        $this->assertSame($households->count(), (int) $pivot['grand']['families']['value']);
        // A live number for a report's text.
        $this->assertSame((float) $pivot['grand']['funded']['value'], $table->number('funded'));
    }

    public function test_named_groups_keep_other_values_and_not_set_visible_unless_excluded(): void
    {
        $donors = DB::table('projects')->whereNull('deleted_at')->whereNotNull('donor_id')->distinct()->orderBy('donor_id')->pluck('donor_id')->all();
        $this->assertGreaterThanOrEqual(3, count($donors), 'The sample data has projects of at least three donors.');
        [$a, $b] = $donors;
        $count = fn (?array $ids) => DB::table('projects')->whereNull('deleted_at')->when($ids === null, fn ($q) => $q->whereNull('donor_id'), fn ($q) => $q->whereIn('donor_id', $ids))->count();

        $table = $this->table('role.administrator', new ProjectsDataset, ['rows' => ['field' => 'donor', 'groups' => [['label' => 'الجهة الأولى', 'values' => [$a, (string) $b]]]]]);
        $rows = $table->pivot(0, true)['rows'];
        $this->assertSame('#g:0', $rows[0]['key']);
        $this->assertSame('الجهة الأولى', $rows[0]['label']);
        $this->assertSame($count([$a, $b]), (int) $rows[0]['total']['m1']['value']);
        // Donors in no group stay their own row; "not set" stays visible, last.
        $keys = array_column($rows, 'key');
        $this->assertContains((string) $donors[2], $keys);
        $this->assertNotContains((string) $a, $keys);
        $this->assertSame('', end($rows)['key']);
        $this->assertSame($count(null), (int) end($rows)['total']['m1']['value']);

        $excluded = $this->table('role.administrator', new ProjectsDataset, ['rows' => ['field' => 'donor', 'empty' => 'exclude',
            'groups' => [['label' => 'الجهة الأولى', 'values' => [$a, $b]]]]])->pivot(0, true);
        $this->assertNotContains('', array_column($excluded['rows'], 'key'));
        $this->assertSame($count($donors), (int) $excluded['grand']['m1']['value']);

        // Groups on the columns too (states: "ongoing" vs the rest), and the cells add up to the row totals.
        $states = DB::table('project_states')->whereIn('name_en', ['Financed', 'Finished'])->pluck('id')->all();
        $crossed = $this->table('role.administrator', new ProjectsDataset, ['rows' => 'city', 'columns' => ['field' => 'state', 'groups' => [['label' => 'Funded', 'values' => $states]]]])->pivot(0, true);
        $this->assertSame('#g:0', $crossed['cols'][0]['key']);
        foreach ($crossed['rows'] as $row) {
            $this->assertSame((int) $row['total']['m1']['value'], (int) array_sum(array_map(fn ($c) => $c['m1']['value'] ?? 0, $row['cells'])));
        }
    }

    public function test_number_bands_over_family_member_ages(): void
    {
        $spec = ['rows' => ['field' => 'age', 'bands' => [['from' => 0, 'to' => 18, 'label' => 'أطفال'], ['from' => 18, 'to' => 60]]],
            'measures' => [['key' => 'members', 'type' => 'count'], ['key' => 'families', 'type' => 'families']]];
        $table = $this->table('role.administrator', new FamilyMembersDataset, $spec);
        $totals = $this->totals($table, 'members');

        $count = function (array $filter) {
            $result = app(ReportQuery::class)->run($this->account('role.administrator'), new FamilyMembersDataset, ReportSpec::fromArray(['rows' => 'city', 'filters' => [$filter]]));

            return $result->isEmpty() ? 0 : (int) $result->pivot(0, true)['grand'];
        };
        $this->assertSame($count(['field' => 'age', 'op' => 'between', 'values' => [0, 17]]), (int) ($totals['#b:0'] ?? 0));
        $this->assertSame($count(['field' => 'age', 'op' => 'between', 'values' => [18, 59]]), (int) ($totals['#b:1'] ?? 0));
        $this->assertGreaterThan(0, (int) ($totals['#b:0'] ?? 0) + (int) ($totals['#b:1'] ?? 0));
        $all = $count(['field' => 'age', 'op' => 'not_empty', 'values' => []]) + $count(['field' => 'age', 'op' => 'empty', 'values' => []]);
        $this->assertSame($all, (int) $table->pivot(0, true)['grand']['members']['value']);
        $labels = $table->rowLabels;
        $this->assertSame('أطفال', $labels['#b:0']);
        $this->assertStringContainsString('18', $labels['#b:1']);
        $this->assertSame(array_values(array_filter(['#b:0', '#b:1', '#b:out', ''], fn ($k) => isset($totals[$k]))), array_keys($totals));
        // Families are never more than the members.
        $this->assertLessThanOrEqual((int) $table->pivot(0, true)['grand']['members']['value'], (int) $table->number('families'));
    }

    public function test_applicant_education_work_and_home_type(): void
    {
        $project = DB::table('projects as p')->join('project_applicants as a', 'a.project_id', '=', 'p.id')->whereNull('p.deleted_at')->whereNull('a.deleted_at')
            ->where('a.role', ProjectReportFilters::BENEFICIARY_ROLE)->orderBy('a.id')->first(['p.id', 'p.city_id', 'p.project_number', 'a.id as applicant', 'a.person_id']);
        $this->assertNotNull($project);
        $home = DB::table('asset_types')->orderBy('id')->value('id') ?? DB::table('asset_types')->insertGetId(['name_ar' => 'ملك', 'name_en' => 'Owned']);
        $level = DB::table('education_levels')->orderByDesc('id')->value('id');
        DB::table('people')->where('id', $project->person_id)->update(['home_ownership_id' => $home]);
        DB::table('project_applicants')->where('id', $project->applicant)->update(['has_work' => true]);
        // The owner's own household row decides the education; else the latest education record.
        $ownRow = DB::table('family_members as m')->where('m.person_id', $project->person_id)->whereNull('m.deleted_at')
            ->whereRaw(Households::keySql('m').' = m.person_id')->orderBy('m.id')->value('m.id');
        $ownRow === null
            ? DB::table('person_educations')->insert(['city_id' => $project->city_id, 'person_id' => $project->person_id, 'education_level_id' => $level, 'created_at' => now(), 'updated_at' => now()])
            : DB::table('family_members')->where('id', $ownRow)->update(['education_level_id' => $level]);

        $one = [['field' => 'number', 'op' => 'in', 'values' => [(int) $project->project_number]], ['field' => 'city', 'op' => 'in', 'values' => [(string) $project->city_id]]];
        foreach (['owner_education' => (string) $level, 'owner_works' => '1', 'owner_home' => (string) $home] as $field => $expected) {
            $rows = $this->table('role.administrator', new ProjectsDataset, ['rows' => $field, 'filters' => $one])->pivot(0, true)['rows'];
            $this->assertSame([$expected], array_column($rows, 'key'), $field);
        }
        $this->assertSame(__('report_builder.field_owner_home'), (new ProjectsDataset)->field('owner_home')->label());

        // Every project: the owner's home type, as the database says.
        $expected = [];
        foreach ($this->owners(false) as $owner) {
            $value = $owner['person'] === null ? null : DB::table('people')->where('id', $owner['person'])->whereNull('deleted_at')->value('home_ownership_id');
            $expected[$value === null ? '' : (string) $value] = ($expected[$value === null ? '' : (string) $value] ?? 0) + 1;
        }
        // Owners come from the beneficiary role only; a project without one is "not set".
        $byHome = $this->totals($this->table('role.administrator', new ProjectsDataset, ['rows' => 'owner_home']), 'm1');
        $this->assertSame($expected[(string) $home] ?? 0, (int) $byHome[(string) $home]);

        // People: the person's own home type.
        $people = $this->totals($this->table('role.administrator', new PeopleDataset, ['rows' => 'home_ownership']), 'm1');
        $this->assertSame(DB::table('people')->whereNull('deleted_at')->where('home_ownership_id', $home)->count(), (int) $people[(string) $home]);
    }

    public function test_persons_and_families_count_each_once_in_the_detail_search_sources(): void
    {
        // An owner with an illness applies a second time: the illness source lists them twice, the beneficiary count once.
        $illness = DB::table('person_illnesses as i')->join('project_applicants as a', 'a.person_id', '=', 'i.person_id')->whereNull('a.deleted_at')
            ->orderBy('i.id')->first(['i.person_id', 'i.city_id', 'a.project_id']);
        $this->assertNotNull($illness);
        $other = DB::table('projects as p')->join('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->where('p.city_id', $illness->city_id)->where('p.id', '<>', $illness->project_id)->whereNull('p.deleted_at')->value('p.id');
        DB::table('project_applicants')->insert(['city_id' => $illness->city_id, 'project_id' => $other, 'person_id' => $illness->person_id, 'role' => 'شريك', 'created_at' => now(), 'updated_at' => now()]);

        foreach (['illness', 'losses', 'current-works'] as $type) {
            $dataset = new DetailRowsDataset($type);
            $table = $this->table('role.administrator', $dataset, ['rows' => 'city', 'measures' => [
                ['key' => 'rows', 'type' => 'count'], ['key' => 'persons', 'type' => 'persons'], ['key' => 'families', 'type' => 'families'],
            ]]);
            $lines = $dataset->query()->toBase()->get(['pe.id as person', 'pr.city_id as city', 'fm.id as member', 'fm.family_id', DB::raw(Households::keySql('fm').' as head')]);
            $this->assertGreaterThan(0, $lines->count(), $type);
            $this->assertSame($lines->count(), (int) $table->number('rows'), $type);
            $this->assertSame($lines->pluck('person')->unique()->count(), (int) $table->number('persons'), $type);
            $families = $lines->map(fn ($l) => $l->member === null ? 'p'.$l->person : $l->family_id.'-'.$l->head)->unique()->count();
            $this->assertSame($families, (int) $table->number('families'), $type);
            // Per row (city) too: a total is counted, never added up.
            foreach ($table->pivot(0, true)['rows'] as $row) {
                $this->assertSame($lines->where('city', (int) $row['key'])->pluck('person')->unique()->count(), (int) $row['total']['persons']['value'], $type);
            }
            if ($type === 'illness') {
                $this->assertGreaterThan((int) $table->number('persons'), (int) $table->number('rows'), 'The repeated beneficiary is one person.');
            }
        }
    }

    public function test_a_limited_account_gets_its_cities_only_and_no_contact_counts_outside_people_manage(): void
    {
        $dam = (int) DB::table('cities')->where('code', 'DAM')->value('id');
        $other = (int) DB::table('projects')->whereNull('deleted_at')->where('city_id', '<>', $dam)->value('city_id');
        $provisioner = app(AccountProvisioner::class);
        $limited = $provisioner->createPlain('two.cities', 'two.cities@hcsyria.org', Hash::make('a-long-test-password'), 'test:report');
        foreach ([$dam, $other] as $city) {
            $provisioner->grant($limited->fresh(), $city, 'projects.view', 'test:report');
        }
        $provisioner->grant($limited->fresh(), $dam, 'people.manage', 'test:report');
        $limited = $limited->fresh();
        $spec = ReportSpec::fromArray(['rows' => 'city', 'measures' => [
            ['key' => 'all', 'type' => 'count'],
            ['key' => 'with_number', 'type' => 'count', 'filters' => [['field' => 'national_number', 'op' => 'not_empty', 'values' => []]]],
            ['key' => 'elsewhere', 'type' => 'count', 'filters' => [['field' => 'city', 'op' => 'not_in', 'values' => [(string) $dam, (string) $other]]]],
        ]]);

        $this->actingAs($limited);
        $table = app(ReportQuery::class)->table($limited, new ProjectsDataset, $spec);
        $this->assertEqualsCanonicalizing([$dam, $other], $table->cities);
        $pivot = $table->pivot(0, true);
        $rows = collect($pivot['rows'])->keyBy('key');
        $this->assertEqualsCanonicalizing([(string) $dam, (string) $other], $rows->keys()->all());
        $withNumber = fn (int $city) => (new ProjectsDataset)->query()->where('projects.city_id', $city)->whereNotNull('p.national_number')->where('p.national_number', '<>', '')->count();
        $this->assertGreaterThan(0, $withNumber($other), 'The other city has national numbers to hide.');
        $this->assertSame($withNumber($dam), (int) $rows[(string) $dam]['total']['with_number']['value']);
        $this->assertSame(0, (int) $rows[(string) $other]['total']['with_number']['value']);
        $this->assertGreaterThan(0, (int) $rows[(string) $other]['total']['all']['value']);
        // A measure's condition cannot reach a city outside the account's cities.
        $this->assertSame(0, (int) $pivot['grand']['elsewhere']['value']);

        // The administrator (people.manage everywhere) sees the other city's numbers: the guard, not the data, hid them.
        $admin = $this->account('role.administrator');
        $this->actingAs($admin);
        $full = app(ReportQuery::class)->table($admin, new ProjectsDataset, $spec)->pivot(0, true);
        $this->assertSame($withNumber($other), (int) collect($full['rows'])->firstWhere('key', (string) $other)['total']['with_number']['value']);

        // No capability anywhere: nothing, not an error.
        $none = $provisioner->createPlain('no.cities', 'no.cities@hcsyria.org', Hash::make('a-long-test-password'), 'test:report');
        $empty = app(ReportQuery::class)->table($none->fresh(), new ProjectsDataset, $spec);
        $this->assertTrue($empty->isEmpty());
        $this->assertSame([], $empty->cities);
        // People-only data for a projects-only account: empty too.
        $this->assertTrue(app(ReportQuery::class)->table($limited, new PeopleDataset, ReportSpec::fromArray(['rows' => 'sex', 'measures' => [['type' => 'persons']]]))->isEmpty());
    }

    public function test_every_new_input_is_checked_strictly(): void
    {
        $projects = new ProjectsDataset;
        $refused = function (Dataset $dataset, array $spec, string $why) {
            try {
                ReportSpec::fromArray($spec)->validate($dataset);
                $this->fail("Accepted: {$why}");
            } catch (InvalidQuerySpec) {
                $this->addToAssertionCount(1);
            }
        };
        $m = fn (array $measure) => ['rows' => 'city', 'measures' => [$measure]];
        $refused($projects, $m(['type' => 'median']), 'an unknown measure');
        $refused(new MeetingsSearchDataset, $m(['type' => 'persons']), 'persons where there is no beneficiary');
        $refused($projects, $m(['type' => 'sum']), 'a sum without a field');
        $refused($projects, $m(['type' => 'count', 'field' => 'state']), 'a count with a field');
        $refused($projects, $m(['type' => 'count', 'percent' => 'half']), 'an unknown percent');
        $refused(new PeopleDataset, $m(['type' => 'avg', 'field' => 'projects_count', 'percent' => 'row']), 'a percent of an average');
        $refused($projects, ['rows' => 'city', 'measures' => [['key' => 'a', 'type' => 'count'], ['key' => 'a', 'type' => 'persons']]], 'a key used twice');
        $refused($projects, $m(['key' => 'Bad Key', 'type' => 'count']), 'a key with spaces');
        $refused($projects, $m(['type' => 'count', 'label' => 'رقم 0991234567']), 'a mobile number in a label');
        $refused($projects, $m(['type' => 'count', 'label' => "a\u{202E}b"]), 'a control character in a label');
        $refused($projects, $m(['type' => 'count', 'label' => str_repeat('x', 81)]), 'a long label');
        $refused($projects, ['rows' => 'city', 'measures' => array_fill(0, 9, ['type' => 'count'])], 'too many measures');
        $refused($projects, $m(['type' => 'count', 'filters' => [['field' => 'nope', 'op' => 'in', 'values' => [1]]]]), 'a condition on an unknown field');
        $refused(new PeopleDataset, $m(['type' => 'count', 'filters' => [['field' => 'national_number', 'op' => 'not_empty', 'values' => []]]]), 'a condition on a field that cannot be filtered');
        $refused($projects, $m(['type' => 'count', 'filters' => array_fill(0, 11, ['field' => 'stage', 'op' => 'in', 'values' => ['full']])]), 'too many conditions');
        $refused($projects, $m(['type' => 'count', 'colour' => 'red']), 'an unknown measure key');
        $refused($projects, ['rows' => ['field' => 'donor', 'groups' => [['label' => 'A', 'values' => [999999]]]]], 'a value that is not an option');
        $refused($projects, ['rows' => ['field' => 'stage', 'groups' => [['label' => 'A', 'values' => ['full']], ['label' => 'B', 'values' => ['full']]]]], 'a value in two groups');
        $refused($projects, ['rows' => ['field' => 'stage', 'groups' => [['label' => 'A', 'values' => ['full']], ['label' => 'A', 'values' => ['preliminary']]]]], 'a label used twice');
        $refused($projects, ['rows' => ['field' => 'request_date', 'groups' => [['label' => 'A', 'values' => ['2026']]]]], 'groups on a date');
        $refused($projects, ['rows' => ['field' => 'stage', 'groups' => [['label' => 'A', 'values' => []]]]], 'an empty group');
        $refused($projects, ['rows' => ['field' => 'stage', 'groups' => array_fill(0, 31, ['label' => 'A', 'values' => ['full']])]], 'too many groups');
        $refused($projects, ['rows' => ['field' => 'stage', 'bands' => [['from' => 0, 'to' => 1]]]], 'bands on an enum');
        $refused(new FamilyMembersDataset, ['rows' => 'age'], 'a raw number as rows');
        $refused(new FamilyMembersDataset, ['rows' => ['field' => 'age', 'bands' => [['from' => 30, 'to' => 18]]]], 'a band the wrong way round');
        $refused(new FamilyMembersDataset, ['rows' => ['field' => 'age', 'bands' => [['from' => '0', 'to' => 18]]]], 'a band bound as text');
        $refused(new FamilyMembersDataset, ['rows' => ['field' => 'age', 'bands' => [['from' => null, 'to' => null]]]], 'a band with no bound');
        $refused(new FamilyMembersDataset, ['rows' => ['field' => 'age', 'bands' => array_fill(0, 21, ['from' => 0, 'to' => 1])]], 'too many bands');
        $refused(new FamilyMembersDataset, ['rows' => ['field' => 'age', 'bands' => [['from' => 0, 'to' => 18]], 'groups' => [['label' => 'A', 'values' => [1]]]]], 'groups and bands together');
        $refused($projects, ['rows' => ['field' => 'donor', 'empty' => 'hide']], 'an unknown "not set" choice');
        $refused($projects, ['rows' => ['field' => 'donor', 'sql' => '1']], 'an unknown dimension key');
        $refused($projects, ['rows' => 'beneficiary'], 'a name as rows');
        $refused($projects, ['rows' => ['field' => 'national_number', 'bands' => [['from' => 0, 'to' => 1]]]], 'bands on a national number');

        // The single-measure run() never computes an extended spec.
        $this->expectException(InvalidQuerySpec::class);
        app(ReportQuery::class)->run($this->account('role.administrator'), $projects, ReportSpec::fromArray($m(['type' => 'persons'])));
    }

    public function test_stored_specs_read_and_compute_as_before(): void
    {
        $legacy = ['rows' => ['field' => 'request_date', 'grain' => 'year'], 'columns' => ['field' => 'city'], 'measure' => ['type' => 'share', 'field' => null],
            'filters' => [['field' => 'stage', 'op' => 'in', 'values' => ['full']]]];
        $spec = ReportSpec::fromArray($legacy);
        $this->assertFalse($spec->isExtended());
        $this->assertSame($legacy, $spec->toArray());
        $this->assertSame($legacy, ReportSpec::fromJson(json_encode($legacy))->toArray());

        // table() on an old spec gives the numbers run() gives.
        $admin = $this->account('role.administrator');
        $old = app(ReportQuery::class)->run($admin, new ProjectsDataset, $spec)->pivot(0, true);
        $new = app(ReportQuery::class)->table($admin, new ProjectsDataset, $spec)->pivot(0, true);
        $this->assertEqualsWithDelta($old['grand'], $new['grand']['m1']['pct'], 0.0001);
        foreach ($old['rows'] as $i => $row) {
            $this->assertSame($row['key'], $new['rows'][$i]['key']);
            $this->assertEqualsWithDelta($row['total'], $new['rows'][$i]['total']['m1']['pct'], 0.0001);
        }

        // An extended spec survives a store and a reload unchanged.
        $extended = ReportSpec::fromArray(['rows' => ['field' => 'stage', 'empty' => 'exclude', 'groups' => [['label' => 'كامل', 'values' => ['full']]]],
            'measures' => [['key' => 'n', 'type' => 'count', 'percent' => 'total'], ['key' => 'p', 'type' => 'persons', 'label' => 'المستفيدون']]]);
        $this->assertTrue($extended->isExtended());
        $this->assertSame($extended->toArray(), ReportSpec::fromJson(json_encode($extended->toArray()))->toArray());
        $this->assertSame(['stage'], $extended->fieldKeys());
        $this->expectException(InvalidQuerySpec::class);
        ReportSpec::fromJson(str_repeat(' ', ReportSpec::MAX_JSON + 1));
    }

    // ---------------------------------------------------------------- X6.3 acceptance fixes

    /** The owner applicant row and person of one live project. */
    private function ownedProject(): object
    {
        $project = DB::table('projects as p')->join('project_applicants as a', 'a.project_id', '=', 'p.id')->whereNull('p.deleted_at')->whereNull('a.deleted_at')
            ->where('a.role', ProjectReportFilters::BENEFICIARY_ROLE)->orderBy('a.id')->first(['p.id', 'p.city_id', 'p.project_number', 'a.id as applicant', 'a.person_id']);
        $this->assertNotNull($project);

        return $project;
    }

    public function test_an_age_band_counts_at_the_request_date_or_at_the_report_date(): void
    {
        $project = $this->ownedProject();
        DB::table('projects')->where('id', $project->id)->update(['request_date' => '2015-06-01']);
        DB::table('people')->where('id', $project->person_id)->update(['birth_date' => '1995-01-01']);
        $today = (int) now()->format('Y') - 1995 - (now()->format('m-d') < '01-01' ? 1 : 0);
        $one = [['field' => 'number', 'op' => 'in', 'values' => [(int) $project->project_number]], ['field' => 'city', 'op' => 'in', 'values' => [(string) $project->city_id]]];
        $bands = [['from' => 0, 'to' => 25], ['from' => 25]];
        $at = fn (?string $basis) => array_column($this->table('role.administrator', new ProjectsDataset,
            ['rows' => array_filter(['field' => 'owner_years', 'bands' => $bands, 'basis' => $basis]), 'filters' => $one])->pivot(0, true)['rows'], 'key');
        $this->assertSame(['#b:0'], $at(null), 'Aged 20 at the request date.');
        $this->assertSame(['#b:0'], $at('request'));
        $this->assertGreaterThanOrEqual(25, $today);
        $this->assertSame(['#b:1'], $at('report'), 'Aged '.$today.' today.');
        $this->assertSame((float) $today, (float) DB::selectOne('select '.(new ProjectsDataset)->reportDateSql('owner_years').' as y from projects where id = ?', [$project->id])->y);

        // Only a field with an age at the report date takes the basis "report"; an unknown basis is refused.
        foreach ([[new FamilyMembersDataset, ['field' => 'age', 'bands' => $bands, 'basis' => 'report']], [new ProjectsDataset, ['field' => 'owner_years', 'bands' => $bands, 'basis' => 'birth']]] as [$dataset, $rows]) {
            try {
                ReportSpec::fromArray(['rows' => $rows])->validate($dataset);
                $this->fail('Accepted basis '.json_encode($rows));
            } catch (InvalidQuerySpec) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_education_type_of_the_applicant_and_of_the_family_members(): void
    {
        $now = now();
        $type = DB::table('education_types')->insertGetId(['name_ar' => 'نوع تجريبي', 'name_en' => 'Test type', 'sort_order' => 99, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $specialty = DB::table('education_specialties')->insertGetId(['name_ar' => 'اختصاص تجريبي', 'name_en' => 'Test specialty', 'education_type_id' => $type, 'sort_order' => 99, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $project = $this->ownedProject();
        $ownRow = DB::table('family_members as m')->where('m.person_id', $project->person_id)->whereNull('m.deleted_at')
            ->whereRaw(Households::keySql('m').' = m.person_id')->orderBy('m.id')->value('m.id');
        $ownRow === null
            ? DB::table('person_educations')->insert(['city_id' => $project->city_id, 'person_id' => $project->person_id, 'education_specialty_id' => $specialty, 'created_at' => $now, 'updated_at' => $now])
            : DB::table('family_members')->where('id', $ownRow)->update(['education_specialty_id' => $specialty]);
        $one = [['field' => 'number', 'op' => 'in', 'values' => [(int) $project->project_number]], ['field' => 'city', 'op' => 'in', 'values' => [(string) $project->city_id]]];
        $rows = $this->table('role.administrator', new ProjectsDataset, ['rows' => 'owner_education_type', 'filters' => $one])->pivot(0, true)['rows'];
        $this->assertSame([(string) $type], array_column($rows, 'key'));
        // The level field stays as it was, beside the type.
        $this->assertNotNull((new ProjectsDataset)->field('owner_education'));

        // A family member (not an applicant): their own row's specialty, else their latest education record.
        $member = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->whereNull('m.deleted_at')->whereNull('p.deleted_at')
            ->whereNotExists(fn ($q) => $q->from('project_applicants as a')->whereColumn('a.person_id', 'm.person_id'))->orderBy('m.id')->first(['m.id', 'm.person_id', 'm.city_id']);
        $this->assertNotNull($member);
        $memberType = DB::table('education_types')->insertGetId(['name_ar' => 'نوع ثان', 'name_en' => 'Second type', 'sort_order' => 99, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $memberSpecialty = DB::table('education_specialties')->insertGetId(['name_ar' => 'اختصاص ثان', 'name_en' => 'Second specialty', 'education_type_id' => $memberType, 'sort_order' => 99, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('family_members')->where('person_id', $member->person_id)->update(['education_specialty_id' => null]);
        DB::table('person_educations')->insert(['city_id' => $member->city_id, 'person_id' => $member->person_id, 'education_specialty_id' => $memberSpecialty, 'created_at' => $now, 'updated_at' => $now]);
        $byType = $this->totals($this->table('role.administrator', new FamilyMembersDataset, ['rows' => 'education_type', 'measures' => [['key' => 'n', 'type' => 'persons']]]), 'n');
        $this->assertSame(1.0, (float) $byType[(string) $memberType]);
    }

    public function test_the_members_own_current_work_by_type_never_the_applicants(): void
    {
        $now = now();
        $type = DB::table('work_types')->insertGetId(['name_ar' => 'عمل تجريبي', 'name_en' => 'Test work', 'sort_order' => 99, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $member = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->whereNull('m.deleted_at')->whereNull('p.deleted_at')
            ->whereNotExists(fn ($q) => $q->from('project_applicants as a')->whereColumn('a.person_id', 'm.person_id'))->orderBy('m.id')->first(['m.person_id', 'm.city_id']);
        $other = DB::table('family_members as m')->join('people as p', 'p.id', '=', 'm.person_id')->whereNull('m.deleted_at')->whereNull('p.deleted_at')
            ->whereNotExists(fn ($q) => $q->from('project_applicants as a')->whereColumn('a.person_id', 'm.person_id'))->where('m.person_id', '<>', $member->person_id)->orderBy('m.id')->first(['m.person_id', 'm.city_id']);
        $project = $this->ownedProject();
        $work = fn (int $person, int $city, string $status) => DB::table('person_work_experiences')->insert(['city_id' => $city, 'person_id' => $person, 'work_type_id' => $type,
            'status' => $status, 'created_at' => $now, 'updated_at' => $now]);
        $work((int) $member->person_id, (int) $member->city_id, 'Yes');   // the member's own current work
        $work((int) $other->person_id, (int) $other->city_id, 'no');      // a past work: not current
        $work((int) $project->person_id, (int) $project->city_id, 'yes'); // the applicant's work

        $spec = ['rows' => ['field' => 'work_type', 'empty' => 'exclude'], 'measures' => [['key' => 'n', 'type' => 'persons']],
            'filters' => [['field' => 'is_beneficiary', 'op' => 'in', 'values' => ['no']]]];
        $this->assertSame(1.0, (float) $this->totals($this->table('role.administrator', new FamilyMembersDataset, $spec), 'n')[(string) $type]);
        // Without leaving the applicants out, the applicant's own work row counts too (when the applicant has a household row).
        unset($spec['filters']);
        $this->assertGreaterThanOrEqual(1.0, (float) $this->totals($this->table('role.administrator', new FamilyMembersDataset, $spec), 'n')[(string) $type]);
        // Where a member lives: the residence state of the person.
        $this->assertSame('p.person_state_id', (new FamilyMembersDataset)->field('residence')->sql);
    }

    public function test_a_share_of_the_documented_rows_and_a_named_not_set_row(): void
    {
        DB::table('projects')->whereIn('id', DB::table('projects')->orderBy('id')->limit(3)->pluck('id'))->update(['donor_id' => null]);
        $table = $this->table('role.administrator', new ProjectsDataset, ['rows' => ['field' => 'donor', 'empty_label' => 'Unspecified'], 'columns' => 'stage', 'measures' => [
            ['key' => 'all', 'type' => 'count', 'percent' => 'total'],
            ['key' => 'set', 'type' => 'count', 'percent' => 'total', 'base' => 'set'],
            ['key' => 'col', 'type' => 'count', 'percent' => 'column', 'base' => 'set'],
        ]]);
        $pivot = $table->pivot(0, true);
        $rows = collect($pivot['rows'])->keyBy('key');
        $this->assertSame('Unspecified', $rows['']['label']);
        $this->assertNull($rows['']['total']['set']['pct']);
        $this->assertNotNull($rows['']['total']['all']['pct']);
        $documented = $rows->except('');
        // The total row: the documented total and 100 % (a count adds up), the plain share keeps the whole total.
        $this->assertSame((float) $documented->sum(fn ($r) => $r['total']['set']['value']), (float) $pivot['grand']['set']['value']);
        $this->assertEqualsWithDelta(100.0, $pivot['grand']['set']['pct'], 0.0001);
        $this->assertSame((float) $rows->sum(fn ($r) => $r['total']['all']['value']), (float) $pivot['grand']['all']['value']);
        $this->assertEqualsWithDelta(100.0, $documented->sum(fn ($r) => $r['total']['set']['pct']), 0.0001);
        $this->assertLessThan(100.0, $rows->sum(fn ($r) => $r['total']['all']['pct'] ?? 0) - $rows['']['total']['all']['pct'] + 0.0);
        foreach ($pivot['cols'] as $col) {
            $sum = $documented->sum(fn ($r) => $r['cells'][$col['key']]['col']['pct'] ?? 0);
            $this->assertTrue(abs($sum - 100.0) < 0.0001 || $sum === 0, 'Each column of the documented rows adds up to 100.');
        }
        // A base without a share, or an unknown one, is refused; a long number as the row's name too.
        foreach ([['type' => 'count', 'base' => 'set'], ['type' => 'count', 'percent' => 'total', 'base' => 'all']] as $m) {
            try {
                ReportSpec::fromArray(['rows' => 'donor', 'measures' => [$m]])->validate(new ProjectsDataset);
                $this->fail('Accepted '.json_encode($m));
            } catch (InvalidQuerySpec) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidQuerySpec::class);
        ReportSpec::fromArray(['rows' => ['field' => 'donor', 'empty_label' => '0991234567']])->validate(new ProjectsDataset);
    }
}
