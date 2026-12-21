<?php

declare(strict_types=1);

namespace App\Services\Website;

use App\Services\Map\ProjectLocations;
use Illuminate\Database\Query\Builder;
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
        $cities = [];
        foreach (self::CITY_IDS as $code => $ids) {
            foreach ($ids as $id) {
                $cities[$id] = $code;
            }
        }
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

    /** @return array{stage: string, web: ?string, name: ?string, story: ?string, skills: ?string, return_note: ?string, return_at: ?string} */
    private function shape(object $row): array
    {
        $story = trim((string) ($row->MPE_Suffering ?? ''));
        // The dashboard first holds the Arabic text; the editor's translation has no Arabic letters left.
        $translated = $story !== '' && preg_match('/\p{Arabic}/u', strip_tags($story)) !== 1;
        $stage = match (true) {
            (int) $row->MPE_Published === 1 => 'published',
            (int) ($row->english_check ?? 0) === 1 => 'checked',
            $translated => 'translated',
            default => 'translating',
        };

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
