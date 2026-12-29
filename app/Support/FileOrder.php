<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\ProjectNumberAllocator;
use App\Services\Search\GlobalSearch;
use App\Support\Datasets\Dataset;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * X17.3.6 «السابق / التالي» inside a project file that was opened from a list: the files of that list, in its order and under its conditions.
 *
 * Drawing a list costs no extra query: the list hands over its ordered query, which is kept (as SQL that reads project ids only) in the server
 * cache under a random token of this account. resources/js/modules/file-order.js adds that token, `?list=`, to the links of the list that open
 * a project's page. The first file opened runs the query once; the order then stays as it was for HOURS, so work done on a file does not move
 * the next one, and a page view reads the kept order plus one small query for the neighbours. Opening the list again reads it afresh.
 *
 * The address never holds the words of a search, and the token means nothing to another account. A file opened without it has no neighbours.
 * Limit: the first MAX files of a list (the count then ends with "+"; a file further down has no neighbours).
 */
final class FileOrder
{
    public const MAX = 5000;

    private const ROWS = 50000;

    private const HOURS = 8;

    /** Lists remembered per session. */
    private const KEEP = 20;

    private const SESSION = 'hc.file_orders';

    /** The pages of one project that may be stepped through; what each needs is GlobalSearch::alsoFor(). */
    private const NEEDS = ['restored.project' => ['restored.view'], 'visits.hub' => ['applications.view']];

    public function __construct(private AccountAccess $access) {}

    /** The token of a list on a registered source, or null when its rows are not of projects. */
    public function ofDataset(Dataset $dataset, Builder $ordered): ?string
    {
        $column = $dataset->projectColumn();

        return $column === null ? null : $this->ofQuery($dataset->lean((clone $ordered)->toBase()->select($column.' as file_id')));
    }

    /** The token of a list with its own ordered query; its one selected column is the project's id. */
    public function ofQuery(\Illuminate\Database\Query\Builder $query): string
    {
        $query = (clone $query)->limit(self::ROWS);
        $query->offset = null; // the page that was drawn

        return $this->keep(['sql' => $query->toSql(), 'bindings' => $query->getConnection()->prepareBindings($query->getBindings())]);
    }

    /**
     * The token of a list whose rows are worked out in PHP.
     *
     * @param  iterable<int|string|null>  $ids  project ids in the order of the rows
     */
    public function ofIds(iterable $ids): string
    {
        return $this->keep(['ids' => implode(',', $this->unique($ids))]);
    }

    private function keep(array $state): string
    {
        $mark = md5(serialize($state));
        $kept = (array) session(self::SESSION, []);
        [$token, $at] = $kept[$mark] ?? [null, 0];
        if ($token === null || $at < now()->subHour()->timestamp) {
            // A token is written again every hour at most, so an open list costs nothing and never outlives what was kept for it.
            $token ??= Str::random(16);
            Cache::put($this->key($token), $state, now()->addHours(self::HOURS + 1));
            unset($kept[$mark]);
            session([self::SESSION => array_slice([...$kept, $mark => [$token, now()->timestamp]], -self::KEEP, null, true)]);
        }
        if (! request()->hasHeader('X-Livewire')) {
            Cache::forget($this->key($token).':files'); // the list was opened again: its order is read afresh
        }

        return $token;
    }

    private function key(string $token): string
    {
        return 'file-order:'.auth()->id().':'.$token;
    }

    /** @return list<int> each project once, where it first stands */
    private function unique(iterable $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if ($id !== null && ! isset($out[(int) $id])) {
                $out[(int) $id] = (int) $id;
                if (count($out) > self::MAX) {
                    break;
                }
            }
        }

        return array_values($out);
    }

    /**
     * The neighbours of the open file, on the same page of the file, or null when it was not opened from a list (or stands alone in it).
     *
     * @return array{list: string, n: int, of: string, prev: ?array{url: string, number: string}, next: ?array{url: string, number: string}}|null
     */
    public function around(Request $request, WebAccount $account, int $project): ?array
    {
        $list = $request->query('list');
        $route = $request->route()?->getName();
        if (! is_string($list) || preg_match('/\A[A-Za-z0-9]{16}\z/', $list) !== 1 || $route === null) {
            return null;
        }
        $cities = array_fill_keys($this->access->citiesWithAll($account, ['projects.view', ...GlobalSearch::alsoFor($route), ...self::NEEDS[$route] ?? []])->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
        $files = $this->files($list);
        $more = count($files) > self::MAX;
        $ids = array_keys(array_filter(array_slice($files, 0, self::MAX, true), fn (int $city) => isset($cities[$city])));
        $at = array_search($project, $ids, true);
        if ($at === false || count($ids) < 2) {
            return null;
        }
        // The five files on either side are read again: one deleted or moved to another city meanwhile is passed over.
        $before = array_reverse(array_slice($ids, max(0, $at - 5), min(5, $at)));
        $after = array_slice($ids, $at + 1, 5);
        $open = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->whereIn('p.id', [...$before, ...$after])->whereNull('p.deleted_at')
            ->whereIn('p.city_id', array_keys($cities))->get(['p.id', 'p.project_number', 'c.code'])->keyBy('id');
        $link = function (array $near) use ($open, $route, $list): ?array {
            foreach ($near as $id) {
                if (isset($open[$id])) {
                    return ['url' => route($route, ['locale' => app()->getLocale(), 'project' => $id, 'list' => $list]), 'number' => ProjectNumberAllocator::display((string) $open[$id]->code, (int) $open[$id]->project_number)];
                }
            }

            return null;
        };

        return ['list' => $list, 'n' => $at + 1, 'of' => number_format(count($ids)).($more ? '+' : ''), 'prev' => $link($before), 'next' => $link($after)];
    }

    /** @return array<int, int> project id => its city, in the order of the list; one more than MAX when the list is longer */
    private function files(string $list): array
    {
        $key = $this->key($list);
        $kept = Cache::get($key.':files');
        if ($kept === null) {
            $state = Cache::get($key);
            if ($state === null) {
                return [];
            }
            $ids = isset($state['ids']) ? array_filter(explode(',', $state['ids'])) : array_column(DB::select($state['sql'], $state['bindings']), 'file_id');
            $ids = $this->unique($ids);
            $city = [];
            foreach (array_chunk($ids, 1000) as $some) {
                $city += DB::table('projects')->whereIn('id', $some)->whereNull('deleted_at')->pluck('city_id', 'id')->all();
            }
            $ids = array_values(array_filter($ids, fn (int $id) => isset($city[$id])));
            $kept = ['ids' => implode(',', $ids), 'cities' => implode(',', array_map(fn (int $id) => $city[$id], $ids))];
            Cache::put($key.':files', $kept, now()->addHours(self::HOURS));
        }

        return $kept['ids'] === '' ? [] : array_combine(array_map('intval', explode(',', $kept['ids'])), array_map('intval', explode(',', $kept['cities'])));
    }
}
