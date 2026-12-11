<?php

declare(strict_types=1);

namespace App\Services\Map;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\ProjectNumberAllocator;
use Illuminate\Support\Facades\DB;

/**
 * The map of projects (Fadi's notes, December 2026). The coordinates are read, never written, from the database of the public website
 * (hcsyria.org), where they are entered today; a website project carries its governorate and the project's number in the old city
 * database. Only the account's own projects are placed.
 */
final class ProjectLocations
{
    /** Website governorate id => city code here (Tartus is kept with Latakia, Idlib with Aleppo). */
    private const CITIES = [1 => 'HMS', 2 => 'DAM', 3 => 'ALP', 4 => 'LAT', 6 => 'LAT', 7 => 'WAD', 8 => 'ALP'];

    public function __construct(private AccountAccess $access) {}

    /** @return ?list<array{number: string, name: string, state: string, lat: float, lng: float, url: string}> null: the website database is not reachable */
    public function for(WebAccount $account): ?array
    {
        if ((string) config('database.connections.website.database') === '') {
            return null;
        }
        try {
            $places = DB::connection('website')->table('projects')->whereRaw('latitude + 0 <> 0 and longtitude + 0 <> 0')
                ->get(['MPE_City', 'MicroProject_ID', 'latitude', 'longtitude']);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        $at = [];
        foreach ($places as $p) {
            $code = self::CITIES[(int) $p->MPE_City] ?? null;
            [$lat, $lng] = [(float) $p->latitude, (float) $p->longtitude];
            if ($code !== null && abs($lat) <= 90 && abs($lng) <= 180) {
                $at[$code.'-'.(int) $p->MicroProject_ID] = [$lat, $lng];
            }
        }

        $ar = app()->isLocale('ar');
        $cities = $this->access->cities($account, 'projects.view')->pluck('id');

        return DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')
            ->leftJoin('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->leftJoin('project_states as s', 's.id', '=', 'h.project_state_id')
            ->whereNull('p.deleted_at')->whereIn('p.city_id', $cities)->orderBy('p.id')
            ->get(['p.id', 'p.name', 'p.project_number', 'c.code', 's.name_ar', 's.name_en'])
            ->filter(fn ($p) => isset($at[$p->code.'-'.$p->project_number]))
            ->map(fn ($p) => [
                'number' => ProjectNumberAllocator::display((string) $p->code, (int) $p->project_number),
                'name' => (string) $p->name,
                'state' => (string) ($ar ? $p->name_ar : $p->name_en),
                'lat' => $at[$p->code.'-'.$p->project_number][0],
                'lng' => $at[$p->code.'-'.$p->project_number][1],
                'url' => route('projects.show', ['locale' => app()->getLocale(), 'project' => $p->id]),
            ])->values()->all();
    }
}
