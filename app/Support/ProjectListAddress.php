<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * X5.4: turns the address of the former projects list (`/projects?path=…&city[]=…&f[…]&cols&sort&per`) into the query of the search
 * page, so saved links, desk cards and drill-downs keep showing the same projects. Only ids and codes travel; the search page checks
 * every filter again against what the viewer may read.
 */
final class ProjectListAddress
{
    /**
     * @param  array<string, mixed>  $query  the old address's query
     * @return array<string, mixed>
     */
    public function toSearchPage(array $query): array
    {
        $out = $this->carried($query, ['s' => 'requests', 'ds' => 'projects']); // the requests list (owner, 21 Dec 2026)
        $filters = $out['f'] ?? [];

        // A tile of the application path stands for the states of that stage.
        $states = is_string($query['path'] ?? null) ? ProjectStatus::legacyPath($query['path']) : [];
        if ($states !== []) {
            $ids = $this->ids(DB::table('project_states')->whereIn('name_en', $states)->orderBy('id')->pluck('id')->all());
            if ($ids !== []) {
                $filters = $this->narrow($filters, 'state', $ids);
            }
        }
        if ($filters !== []) {
            $out['f'] = $filters;
        }

        return $out;
    }

    /**
     * X16: the former people list (`/people?city[]=…&f[…]&cols&sort&per`) is the people source of the search page.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function toPeoplePage(array $query): array
    {
        return $this->carried($query, ['s' => 'people', 'ds' => 'people']);
    }

    private function carried(array $query, array $out): array
    {
        foreach (['cols', 'sort', 'per'] as $key) {
            if (is_scalar($query[$key] ?? null) && (string) $query[$key] !== '') {
                $out[$key] = (string) $query[$key];
            }
        }
        $filters = is_array($query['f'] ?? null) ? $query['f'] : [];

        // The city chips were their own parameter; they are the `city` filter now.
        $cities = $this->ids($query['city'] ?? []);
        if ($cities !== []) {
            $filters = $this->narrow($filters, 'city', $cities);
        }
        if ($filters !== []) {
            $out['f'] = $filters;
        }

        return $out;
    }

    /** Adds "field in values"; where the address already limits the field to a list, only what both allow is kept. */
    private function narrow(array $filters, string $field, array $values): array
    {
        $current = $filters[$field] ?? null;
        if (is_array($current) && ($current['op'] ?? null) === 'in') {
            $both = array_values(array_intersect($this->ids($current['values'] ?? []), $values));
            $values = $both === [] ? $values : $both;
        }
        $filters[$field] = ['op' => 'in', 'values' => $values];

        return $filters;
    }

    /** @return list<string> */
    private function ids(mixed $values): array
    {
        return array_values(array_map('strval', array_filter((array) $values, fn ($v) => is_scalar($v) && ctype_digit((string) $v))));
    }
}
