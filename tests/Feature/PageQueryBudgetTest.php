<?php

namespace Tests\Feature;

use App\Models\WebAccount;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P6: how many queries each main page may ask of the database, for an administrator of every city (the heaviest account). A page
 * over its budget usually asks one question per row or per city again; fix that rather than raising the number. Raise it only
 * when the page really shows more.
 */
class PageQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, int}> path after the language, and the most queries it may ask */
    public static function pages(): array
    {
        return [
            'home' => ['', 61], // +2 with the requests menu item and the analysis cards
            'data: projects' => ['explore?ds=projects', 38],
            'project' => ['projects/1', 88],
            'people' => ['explore?s=people&ds=people', 25],
            'person' => ['people/1', 108],
            'families' => ['families', 30],
            'notifications' => ['notifications', 60],
            'agenda' => ['agenda', 60],
            'plan' => ['plan', 60],
            'reports' => ['reports/documents', 20],
        ];
    }

    #[DataProvider('pages')]
    public function test_the_page_stays_within_its_query_budget(string $path, int $budget): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(WebAccount::where('username', 'role.administrator')->firstOrFail());

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->get(rtrim('/ar/'.$path, '/'))->assertOk();

        $repeated = collect($queries)->countBy()->sortDesc()->take(3)->map(fn ($times, $sql) => "{$times}× ".mb_substr($sql, 0, 160))->implode("\n");
        $this->assertLessThanOrEqual($budget, count($queries), "{$path} asked ".count($queries)." queries. Most repeated:\n{$repeated}");
    }
}
