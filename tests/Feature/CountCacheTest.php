<?php

namespace Tests\Feature;

use App\Support\CountCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CountCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_counter_is_kept_until_a_counted_table_is_written(): void
    {
        $query = DB::table('people')->whereNull('deleted_at');
        $calls = 0;
        $count = function () use ($query, &$calls) {
            return CountCache::remember('t', $query, function () use (&$calls) {
                return ++$calls;
            });
        };

        $this->assertSame(1, $count());
        $this->assertSame(1, $count(), 'the second read comes from the cache');

        DB::table('people')->where('id', 0)->update(['first_name' => 'x']);

        $this->assertSame(2, $count(), 'a write to people drops the cached counters');

        // A state change is written to the history table, a funding to loans.
        foreach (['project_state_history', 'loans'] as $n => $table) {
            DB::table($table)->where('id', 0)->delete();
            $this->assertSame(3 + $n, $count(), $table);
        }
    }
}
