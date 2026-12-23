<?php

namespace Tests\Feature;

use App\Services\FollowUp\FollowPath;
use App\Services\Website\WebsiteProgress;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The English story and the publication are read from the website; the old board's ticks are carried over without them (owner, 23 Dec 2026). */
class WebsiteFollowStepsTest extends TestCase
{
    use RefreshDatabase;

    private const ENGLISH = 'القصة بالإنكليزي';

    private const PUBLISHED = 'النشر على الموقع';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['database.connections.website' => ['driver' => 'sqlite', 'database' => '']]);
    }

    /** @param list<array{0: int, 1: int, 2: ?string, 3?: int, 4?: int}> $rows governorate, number, English text, checked, published */
    private function website(array $rows): void
    {
        config(['database.connections.website' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('website');
        Cache::memo()->forget(WebsiteProgress::CACHE_KEY);
        Schema::connection('website')->create('projects', function ($t) {
            foreach (['id', 'MPE_City', 'MicroProject_ID', 'MPE_Published', 'english_check'] as $column) {
                $t->integer($column)->default(0);
            }
        });
        Schema::connection('website')->create('projects_english', function ($t) {
            $t->integer('project_id');
            $t->text('MPE_Suffering')->nullable();
        });
        foreach ($rows as $i => $row) {
            DB::connection('website')->table('projects')->insert(['id' => $i + 1, 'MPE_City' => $row[0], 'MicroProject_ID' => $row[1], 'english_check' => $row[3] ?? 0, 'MPE_Published' => $row[4] ?? 0]);
            DB::connection('website')->table('projects_english')->insert(['project_id' => $i + 1, 'MPE_Suffering' => $row[2]]);
        }
    }

    private function projects(string $city, int $count): Collection
    {
        $rows = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', $city)->whereNull('p.deleted_at')->orderBy('p.id')->limit($count)->get(['p.*']);
        $this->assertCount($count, $rows);

        return $rows;
    }

    /** @return array{0: string, 1: string} status of the English story and of the publication */
    private function stateOf(object $project): array
    {
        $steps = collect(app(FollowPath::class)->paths(collect([$project]))[$project->id]['steps'])->keyBy('name_ar');

        return [$steps[self::ENGLISH]['status'], $steps[self::PUBLISHED]['status']];
    }

    public function test_the_two_steps_follow_the_stage_on_the_website(): void
    {
        [$a, $b, $c, $d, $e] = $this->projects('ALP', 5)->all();
        $this->website([
            [3, $a->project_number, 'ما زالت بالعربي'],
            [8, $b->project_number, 'An English story'],              // Idlib is kept with Aleppo
            [3, $c->project_number, 'An English story', 1],
            [3, $d->project_number, 'An English story', 1, 1],
            [1, $e->project_number, 'An English story', 1, 1],        // the same number in another city
        ]);
        $this->assertSame(['open', 'open'], $this->stateOf($a));
        $this->assertSame(['done', 'open'], $this->stateOf($b));
        $this->assertSame(['done', 'open'], $this->stateOf($c));
        $this->assertSame(['done', 'done'], $this->stateOf($d));
        $this->assertSame(['open', 'open'], $this->stateOf($e));

        [$latakia] = $this->projects('LAT', 1)->all();
        $this->website([[6, $latakia->project_number, 'An English story', 1, 1]]); // Tartous is kept with Latakia
        $this->assertSame(['done', 'done'], $this->stateOf($latakia));
    }

    public function test_a_website_that_is_not_there_leaves_the_steps_open(): void
    {
        [$project] = $this->projects('ALP', 1)->all();
        $this->assertNull(app(WebsiteProgress::class)->stages());
        $this->assertSame(['open', 'open'], $this->stateOf($project));

        Exceptions::fake();
        config(['database.connections.website' => ['driver' => 'sqlite', 'database' => '/not/there.sqlite']]);
        DB::purge('website');
        $this->assertSame(['open', 'open'], $this->stateOf($project));
        $this->assertSame(['open', 'open'], $this->stateOf($project));
        Exceptions::assertReportedCount(1);
    }

    public function test_many_projects_cost_one_query_and_the_website_is_read_once(): void
    {
        $projects = $this->projects('ALP', 5);
        $this->website($projects->map(fn ($p) => [3, $p->project_number, 'An English story'])->all());
        $local = $web = 0;
        DB::listen(function ($q) use (&$local, &$web) {
            $q->connectionName === 'website' ? $web++ : $local++;
        });
        $progress = app(WebsiteProgress::class);
        $this->assertCount(5, $progress->forProjects($projects->pluck('id')->all()));
        $progress->forProjects($projects->pluck('id')->all());
        $this->assertSame([2, 1], [$local, $web]);
    }

    public function test_the_migration_moves_an_installed_list_and_back(): void
    {
        $migration = require database_path('migrations/2026_12_23_000122_read_story_steps_from_website.php');
        $proofs = fn () => DB::table('follow_steps')->whereIn('name_ar', [self::ENGLISH, self::PUBLISHED])->orderBy('sort_order')->pluck('proof')->all();
        $this->assertSame(['website_english', 'website_published'], $proofs());
        $migration->down();
        $this->assertSame(['manual', 'manual'], $proofs());
        $this->assertSame('manual', DB::table('follow_steps')->where('name_ar', 'كشف المحامي')->value('proof'));
        $migration->up();
        $this->assertSame(['website_english', 'website_published'], $proofs());
        $this->assertSame('manual', DB::table('follow_steps')->where('name_ar', 'كشف المحامي')->value('proof'));
    }

    private function tick(object $project, string $task): void
    {
        $definition = DB::table('task_definitions')->where('name_ar', $task)->value('id');
        $this->assertNotNull($definition, $task);
        DB::table('project_tasks')->updateOrInsert(['project_id' => $project->id, 'task_definition_id' => $definition],
            ['city_id' => $project->city_id, 'state' => 1, 'task_date' => '2026-11-02 10:00:00', 'deleted_at' => null, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function step(string $name): int
    {
        return (int) DB::table('follow_steps')->where('name_ar', $name)->value('id');
    }

    /** The output with single spaces, for the counts */
    private function seedCommand(bool $write = false): string
    {
        Artisan::call('follow:seed-from-old', $write ? ['--write' => true] : []);

        return (string) preg_replace('/\s+/u', ' ', Artisan::output());
    }

    public function test_the_visits_are_carried_over_and_the_website_ticks_are_only_reported(): void
    {
        DB::table('project_tasks')->delete();
        DB::table('project_follow_steps')->delete();
        [$a, $b, $c] = $this->projects('ALP', 3)->all();
        DB::table('me_visits')->whereIn('project_id', [$a->id, $b->id])->update(['deleted_at' => now()]);
        foreach (['M1', 'M2', 'M3', 'MFinal', 'M5', 'القصة انكليزي', 'Web'] as $task) {
            $this->tick($a, $task);
        }
        $this->tick($b, 'M1');
        $this->tick($b, 'M2');
        $this->tick($b, 'Web');
        $this->tick($c, 'Web');
        // Already decided: said "not done" by hand, and a tick taken back in the agenda.
        foreach ([['الزيارة M1', 'open', null], ['الزيارة M2', 'done', now()]] as [$name, $status, $deleted]) {
            DB::table('project_follow_steps')->insert(['city_id' => $b->city_id, 'project_id' => $b->id, 'follow_step_id' => $this->step($name), 'status' => $status, 'source' => 'manual',
                'deleted_at' => $deleted, 'created_at' => now(), 'updated_at' => now()]);
        }

        $out = $this->seedCommand();
        $this->assertStringContainsString(self::PUBLISHED.' | 3 | unknown', $out);
        $this->assertStringContainsString('Would write 5 step(s), 5 of them without a record; 2 already decided', $out);

        $this->website([[3, $a->project_number, 'An English story', 1, 1], [3, $b->project_number, 'An English story']]);
        $out = $this->seedCommand();
        $this->assertStringContainsString(self::ENGLISH.' | 1 | 1 | 0 | 0', $out);
        $this->assertStringContainsString(self::PUBLISHED.' | 3 | 1 | 1 | 1', $out);
        $this->assertSame(2, DB::table('project_follow_steps')->count(), 'a report writes nothing');

        $this->seedCommand(true);
        $this->seedCommand(true);
        $this->assertSame(5, DB::table('project_follow_steps')->where('project_id', $a->id)->where('source', 'seeded')->count());
        $this->assertSame('open', DB::table('project_follow_steps')->where('project_id', $b->id)->where('follow_step_id', $this->step('الزيارة M1'))->value('status'));
        $this->assertSame(7, DB::table('project_follow_steps')->count(), 'the website ticks are never written');
    }

    public function test_steps_ticked_by_hand_without_a_record_are_counted_and_left(): void
    {
        DB::table('project_follow_steps')->delete();
        [$a, $b] = $this->projects('ALP', 2)->all();
        DB::table('price_quotes')->whereIn('project_id', [$a->id, $b->id])->update(['deleted_at' => now()]);
        foreach ([[$a, 'عرض السعر'], [$b, 'عرض السعر'], [$a, self::PUBLISHED], [$a, 'كشف المحامي']] as [$project, $name]) {
            DB::table('project_follow_steps')->insert(['city_id' => $project->city_id, 'project_id' => $project->id, 'follow_step_id' => $this->step($name), 'status' => 'done', 'source' => 'manual',
                'created_at' => now(), 'updated_at' => now()]);
        }
        $this->website([[1, 999999, null]]);
        $before = DB::table('project_follow_steps')->orderBy('id')->get()->toJson();
        // Also in a database whose steps are not migrated yet.
        DB::table('follow_steps')->where('name_ar', self::PUBLISHED)->update(['proof' => 'manual']);
        $out = $this->seedCommand();
        $this->assertStringContainsString('عرض السعر | 2 | 2', $out);
        $this->assertStringContainsString(self::PUBLISHED.' | 1 | 1', $out);
        $this->assertStringNotContainsString('كشف المحامي', $out);
        $this->assertSame($before, DB::table('project_follow_steps')->orderBy('id')->get()->toJson());
    }
}
