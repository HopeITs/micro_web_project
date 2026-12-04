<?php

namespace Tests\Feature;

use App\Support\UnifiedSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The database built by the migrations must match the approved unified schema (database/schema/approved.php) exactly.
 */
class UnifiedSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function schema(): array
    {
        return UnifiedSchema::load();
    }

    public function test_the_schema_file_is_the_approved_version(): void
    {
        $this->assertSame(UnifiedSchema::approved()['sha256'], $this->schema()['sha256']);
        $this->assertSame('9216ce142633d7d40cabb2a235c92875e104b62a511ceddd036bc032de40822d', UnifiedSchema::approved()['sha256'], 'approved.php changed: record the new approval first');
    }

    public function test_every_approved_table_and_column_exists(): void
    {
        $tables = $this->schema()['tables'];
        $this->assertCount(159, $tables);

        foreach ($tables as $name => $table) {
            $this->assertTrue(Schema::hasTable($name), "missing table {$name}");
            $expected = array_column($table['columns'], 'name');
            $actual = Schema::getColumnListing($name);
            sort($expected);
            sort($actual);
            $this->assertSame($expected, $actual, "columns of {$name}");
        }
    }

    public function test_no_table_outside_the_approved_schema(): void
    {
        $approved = array_keys($this->schema()['tables']);
        $extra = array_diff(
            array_map(fn ($t) => $t['name'], Schema::getTables()),
            [...$approved, 'migrations', 'sqlite_sequence'],
        );
        $this->assertSame([], array_values($extra));
    }

    public function test_the_reports_table_has_only_the_approved_keys_and_rolls_back(): void
    {
        $keys = fn () => collect(Schema::getIndexes('reports'))->where('primary', false)->map(fn ($i) => [$i['columns'], $i['unique']])->sortBy(fn ($key) => $key[0][0])->values()->all();
        $expected = [[['account_id', 'name'], true], [['is_shared'], false]];
        $this->assertSame($expected, $keys());
        $this->assertSame([[['account_id'], 'web_accounts']], array_map(fn ($k) => [$k['columns'], $k['foreign_table']], Schema::getForeignKeys('reports')));
        $this->assertEqualsCanonicalizing(['template_key'], collect(Schema::getColumns('reports'))->where('nullable', true)->pluck('name')->all());

        $migration = require database_path('migrations/2026_11_20_000109_create_v1_9_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('reports'));
        $this->assertTrue(Schema::hasTable('web_accounts'));
        $migration->up();
        $this->assertSame($expected, $keys());
    }

    public function test_project_numbers_are_unique_per_city_only(): void
    {
        $indexes = collect(Schema::getIndexes('projects'))->where('unique', true)->pluck('columns')->all();
        $this->assertContains(['city_id', 'project_number'], $indexes);
        $this->assertNotContains(['project_number'], $indexes);
    }
}
