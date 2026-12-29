<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProjectMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_map_places_the_projects_of_the_website_by_city_and_number(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(WebAccount::query()->where('username', 'role.data-entry')->firstOrFail());

        config(['database.connections.website' => ['driver' => 'sqlite', 'database' => '']]);
        $this->get('/ar/map')->assertOk()->assertSee(__('map.unavailable', [], 'ar'));

        config(['database.connections.website' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('website');
        Schema::connection('website')->create('projects', function ($t) {
            $t->integer('MPE_City');
            $t->integer('MicroProject_ID');
            $t->string('latitude');
            $t->string('longtitude');
            $t->integer('id');
            $t->integer('MPE_Published')->default(1);
            $t->string('MPE_Video')->default('0');
        });
        $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('c.code', 'DAM')->whereNull('p.deleted_at')->first(['p.project_number']);
        DB::connection('website')->table('projects')->insert([
            ['id' => 77, 'MPE_City' => 2, 'MicroProject_ID' => $project->project_number, 'latitude' => '33.51', 'longtitude' => '36.30'],
            ['id' => 78, 'MPE_City' => 2, 'MicroProject_ID' => 999999, 'latitude' => '33.52', 'longtitude' => '36.31'],
        ]);

        $this->get('/ar/map')->assertOk()->assertSee('DAM-'.$project->project_number)->assertSee(__('map.count', ['count' => '1'], 'ar'))->assertDontSee('999999')
            ->assertSee('projectDetailsModal=77')->assertSee(__('map.state', [], 'ar'))->assertSee('data-map-count', false);
        $this->assertSame(1, substr_count($this->get('/ar/map')->getContent(), '<h1'));
    }
}
