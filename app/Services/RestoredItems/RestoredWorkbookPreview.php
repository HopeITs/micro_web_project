<?php

declare(strict_types=1);

namespace App\Services\RestoredItems;

use App\Models\WebAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Read-only source preview. Conflicting states/prices never become stock or financial rows. */
final class RestoredWorkbookPreview
{
    public function rows(WebAccount $account): Collection
    {
        $cities = app(RestoredItemsService::class)->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all();
        abort_if($cities === [], 403);
        $disk = Storage::disk('local');
        $path = 'restored-items-preview/current.json';
        if (! $disk->exists($path) || $disk->size($path) > 8388608) {
            return collect();
        }
        $data = json_decode($disk->get($path), true, 64, JSON_THROW_ON_ERROR);
        $rows = collect($data['rows'] ?? []);
        $projects = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')
            ->whereIn('p.city_id', $cities)->whereIn('p.id', $rows->pluck('project_id'))->whereNull('p.deleted_at')
            ->get(['p.id', 'p.city_id', 'p.project_number', 'c.code'])->keyBy('id');

        return $rows->filter(function ($row) use ($projects) {
            $project = $projects->get($row['project_id'] ?? 0);

            return $project !== null && (string) $project->project_number === (string) ($row['project_number'] ?? '')
                && $project->code === ($row['city_code'] ?? '');
        })->map(function ($row) use ($projects) {
            $project = $projects->get($row['project_id']);
            $row['city_id'] = (int) $project->city_id;

            return $row;
        })->values();
    }
}
