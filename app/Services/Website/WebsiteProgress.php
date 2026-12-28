<?php

declare(strict_types=1);

namespace App\Services\Website;

use App\Services\Map\ProjectLocations;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Where a sent story stands on the website dashboard (X12). Read only, from the website database: the project row the dashboard made
 * from the story, its English text, and the optional return note the dashboard may leave (`micro_return_note`, `micro_return_at`).
 * Never written from here. A website that is not configured or not reachable gives null and nothing else changes.
 */
final class WebsiteProgress
{
    /** Micro city code => the website governorate ids kept with it (the same pairs as {@see ProjectLocations}). */
    public const CITY_IDS = ['HMS' => [1], 'DAM' => [2], 'ALP' => [3, 8], 'LAT' => [4, 6], 'WAD' => [7]];

    public const STAGES = ['none', 'translating', 'translated', 'checked', 'published'];

    /** The stages that mean the English story exists; published counts whatever the dashboard's check mark says. */
    public const ENGLISH = ['translated', 'checked', 'published'];

    public const CACHE_KEY = 'website.stages';

    private const CACHE_SECONDS = 300;

    /** An unreachable website is asked again only after this long, so it does not slow every page. */
    private const RETRY_SECONDS = 60;

    private function connected(): bool
    {
        return (string) config('database.connections.website.database') !== '';
    }

    /**
     * @return ?array{stage: string, web: ?string, name: ?string, story: ?string, skills: ?string, return_note: ?string, return_at: ?string}
     *                                                                                                                                       null: the website database is not reachable
     */
    public function forProject(string $city, int $number): ?array
    {
        if (! $this->connected() || ! isset(self::CITY_IDS[$city])) {
            return null;
        }
        try {
            $row = $this->base()->whereIn('p.MPE_City', self::CITY_IDS[$city])->where('p.MicroProject_ID', $number)->first($this->columns());
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
        if ($row === null) {
            return ['stage' => 'none', 'web' => null, 'name' => null, 'story' => null, 'skills' => null, 'return_note' => null, 'return_at' => null];
        }

        return $this->shape($row);
    }

    /**
     * Every project the dashboard returned to Micro, keyed "CITY-number".
     *
     * @return array<string, array{note: string, at: string}>
     */
    public function returns(): array
    {
        if (! $this->connected()) {
            return [];
        }
        $cities = $this->cityCodes();
        try {
            $rows = $this->base()->whereNotNull('p.micro_return_at')->whereNotNull('p.micro_return_note')->get(['p.MPE_City', 'p.MicroProject_ID', 'p.micro_return_note', 'p.micro_return_at']);
        } catch (\Throwable) {
            return []; // the dashboard has not added the return columns yet
        }
        $found = [];
        foreach ($rows as $row) {
            if (isset($cities[(int) $row->MPE_City]) && trim((string) $row->micro_return_note) !== '') {
                $found[$cities[(int) $row->MPE_City].'-'.(int) $row->MicroProject_ID] = ['note' => trim((string) $row->micro_return_note), 'at' => (string) $row->micro_return_at];
            }
        }

        return $found;
    }

    /**
     * The stage of many projects at once: one local query, and the website read once for all pages (stages()).
     *
     * @param  list<int>  $ids  project ids
     * @return ?array<int, string> project id => stage; null: the website is not configured or not reachable
     */
    public function forProjects(array $ids): ?array
    {
        $stages = $this->stages();
        if ($stages === null) {
            return null;
        }
        $out = [];
        foreach (array_chunk($ids, 900) as $chunk) {
            foreach (DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->whereIn('p.id', $chunk)->get(['p.id', 'c.code', 'p.project_number']) as $p) {
                $out[(int) $p->id] = $stages[$p->code.'-'.(int) $p->project_number] ?? 'none';
            }
        }

        return $out;
    }

    /**
     * Every project of the website, keyed "CITY-number", with its stage. Kept for a few minutes.
     *
     * @return ?array<string, string> null: not configured or not reachable
     */
    public function stages(): ?array
    {
        if (! $this->connected()) {
            return null;
        }
        $kept = Cache::memo()->get(self::CACHE_KEY);
        if (! is_array($kept)) {
            $stages = $this->readStages();
            $kept = ['stages' => $stages];
            Cache::memo()->put(self::CACHE_KEY, $kept, $stages === null ? self::RETRY_SECONDS : self::CACHE_SECONDS);
        }

        return $kept['stages'];
    }

    /** @return ?array<string, string> */
    private function readStages(): ?array
    {
        $cities = $this->cityCodes();
        $stages = [];
        try {
            // In parts, so the texts of every story are never in memory together.
            $this->base()->select(['p.id', 'p.MPE_City', 'p.MicroProject_ID', 'p.MPE_Published', 'p.english_check', 'e.MPE_Suffering'])
                ->chunkById(500, function ($rows) use ($cities, &$stages) {
                    foreach ($rows as $row) {
                        if (isset($cities[(int) $row->MPE_City])) {
                            $stages[$cities[(int) $row->MPE_City].'-'.(int) $row->MicroProject_ID] ??= $this->stage($row);
                        }
                    }
                }, 'p.id', 'id');
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $stages;
    }

    /** @return array<int, string> website governorate id => Micro city code */
    private function cityCodes(): array
    {
        $cities = [];
        foreach (self::CITY_IDS as $code => $ids) {
            foreach ($ids as $id) {
                $cities[$id] = $code;
            }
        }

        return $cities;
    }

    private function base(): Builder
    {
        return DB::connection('website')->table('projects as p')->leftJoin('projects_english as e', 'e.project_id', '=', 'p.id');
    }

    /** The return columns are read only when the dashboard has added them. */
    private function columns(): array
    {
        $columns = ['p.id', 'p.MPE_Published', 'p.english_check', 'e.MPE_Name', 'e.MPE_Suffering', 'e.MPE_ExpSkill'];
        try {
            DB::connection('website')->table('projects')->limit(1)->get(['micro_return_note', 'micro_return_at']);

            return [...$columns, 'p.micro_return_note', 'p.micro_return_at'];
        } catch (\Throwable) {
            return $columns;
        }
    }

    /** @param  object  $row  MPE_Published, english_check and MPE_Suffering of a website project */
    private function stage(object $row): string
    {
        $story = trim((string) ($row->MPE_Suffering ?? ''));
        // The dashboard first holds the Arabic text; the editor's translation has no Arabic letters left.
        $translated = $story !== '' && preg_match('/\p{Arabic}/u', strip_tags($story)) !== 1;

        return match (true) {
            (int) $row->MPE_Published === 1 => 'published',
            (int) ($row->english_check ?? 0) === 1 => 'checked',
            $translated => 'translated',
            default => 'translating',
        };
    }

    /** @return array{stage: string, web: ?string, name: ?string, story: ?string, skills: ?string, return_note: ?string, return_at: ?string} */
    private function shape(object $row): array
    {
        $stage = $this->stage($row);

        return [
            'stage' => $stage,
            'web' => $stage === 'published' ? rtrim((string) config('services.website.url'), '/').'/projects/micro-projects?projectDetailsModal='.(int) $row->id : null,
            'name' => $this->text($row->MPE_Name ?? null), 'story' => $this->text($row->MPE_Suffering ?? null), 'skills' => $this->text($row->MPE_ExpSkill ?? null),
            'return_note' => $this->text($row->micro_return_note ?? null), 'return_at' => $this->text($row->micro_return_at ?? null),
        ];
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' || $value === '0' ? null : $value;
    }
}
