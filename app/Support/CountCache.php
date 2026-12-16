<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Support\Facades\Cache;

/**
 * Heavy list counters (totals, tab counts, reach) are read again on every page view although they change only when
 * records change. The answer is kept per exact statement (its SQL and values already carry the account's cities and
 * contact rules) and expires when any counted table is written (bump(), called from the query listener) or after ten minutes.
 */
final class CountCache
{
    private const VERSION = 'count-cache-version';

    private const TTL = 600;

    /** Tables whose rows the cached counters read; a write to one of them drops every cached counter. */
    public const TABLES = 'people|projects|families|family_members|project_applicants|project_state_history|project_states|loans|cities|purchases|restored_items|restored_dispositions';

    /** @template T @param Closure(): T $compute @return T */
    public static function remember(string $kind, BuilderContract $query, Closure $compute): mixed
    {
        $base = method_exists($query, 'toBase') ? $query->toBase() : $query;
        $key = 'count:'.self::version().':'.$kind.':'.hash('xxh128', $base->toSql().json_encode($base->getBindings()));

        return Cache::remember($key, self::TTL, $compute);
    }

    public static function bump(): void
    {
        // A random mark, not the time: two writes within the same tenth of a millisecond gave the same version (seen in CI).
        Cache::forever(self::VERSION, bin2hex(random_bytes(8)));
    }

    private static function version(): string
    {
        return (string) Cache::get(self::VERSION, '0');
    }
}
