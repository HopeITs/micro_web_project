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

    /** @return ?array{lat: ?float, lng: ?float, video: bool, web: ?string} the website's own record of one project */
    public function forProject(string $city, int $number): ?array
    {
        return $this->places($number)[$city.'-'.$number] ?? null;
    }

    /**
     * Each point with what the page filters on. The owner's name only where the account holds people.view; the website link only for a
     * project that is online there.
     *
     * @return ?list<array<string, mixed>> null: the website database is not reachable
     */
    public function for(WebAccount $account): ?array
    {
        $at = $this->places();
        if ($at === null) {
            return null;
        }

        $ar = app()->isLocale('ar');
        $column = $ar ? 'name_ar' : 'name_en';
        $cities = $this->access->cities($account, 'projects.view');
        $named = $this->access->cities($account, 'people.view')->pluck('id')->flip();
        $cityNames = $cities->pluck($column, 'id');
        $applicant = DB::table('project_applicants as pa')->whereNull('pa.deleted_at')->select('pa.project_id', DB::raw('MIN(pa.person_id) as person_id'))->groupBy('pa.project_id');

        return DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')
            ->leftJoin('project_state_history as h', fn ($j) => $j->on('h.project_id', '=', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->leftJoin('project_states as s', 's.id', '=', 'h.project_state_id')
            ->leftJoin('donors as d', 'd.id', '=', 'p.donor_id')
            ->leftJoin('project_categories as g', 'g.id', '=', 'p.project_category_id')
            ->leftJoinSub($applicant, 'a', 'a.project_id', '=', 'p.id')
            ->leftJoin('people as o', 'o.id', '=', 'a.person_id')
            ->whereNull('p.deleted_at')->whereIn('p.city_id', $cities->pluck('id'))->orderBy('p.id')
            ->get(['p.id', 'p.name', 'p.city_id', 'p.project_number', 'c.code', "s.{$column} as state", "d.{$column} as donor", "g.{$column} as category",
                'o.first_name', 'o.father_name', 'o.last_name'])
            ->filter(fn ($p) => isset($at[$p->code.'-'.$p->project_number]))
            ->map(fn ($p) => [
                'number' => ProjectNumberAllocator::display((string) $p->code, (int) $p->project_number),
                'name' => (string) $p->name,
                'owner' => $named->has($p->city_id) ? trim(preg_replace('/\s+/u', ' ', $p->first_name.' '.$p->father_name.' '.$p->last_name)) : '',
                'city' => (string) $cityNames->get($p->city_id),
                'state' => (string) $p->state,
                'donor' => (string) $p->donor,
                'category' => (string) $p->category,
                'url' => route('projects.show', ['locale' => app()->getLocale(), 'project' => $p->id]),
                ...$at[$p->code.'-'.$p->project_number],
            ])->values()->all();
    }

    /** @return ?array<string, array{lat: float, lng: float, video: bool, web: ?string}> keyed "CITY-number"; null: the website database is not reachable */
    private function places(?int $number = null): ?array
    {
        if ((string) config('database.connections.website.database') === '') {
            return null;
        }
        try {
            $places = DB::connection('website')->table('projects')
                // The map needs placed projects; one project is asked for whether it has a place or not.
                ->when($number === null, fn ($q) => $q->whereRaw('latitude + 0 <> 0 and longtitude + 0 <> 0'), fn ($q) => $q->where('MicroProject_ID', $number))
                ->get(['id', 'MPE_City', 'MicroProject_ID', 'latitude', 'longtitude', 'MPE_Published', 'MPE_Video']);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        $at = [];
        foreach ($places as $p) {
            $code = self::CITIES[(int) $p->MPE_City] ?? null;
            [$lat, $lng] = [(float) $p->latitude, (float) $p->longtitude];
            $placed = $lat != 0 && $lng != 0 && abs($lat) <= 90 && abs($lng) <= 180;
            if ($code !== null && ($placed || $number !== null)) {
                $at[$code.'-'.(int) $p->MicroProject_ID] = [
                    'lat' => $placed ? $lat : null, 'lng' => $placed ? $lng : null,
                    'video' => ! in_array((string) $p->MPE_Video, ['', '0'], true),
                    'web' => (int) $p->MPE_Published === 1 ? rtrim((string) config('services.website.url'), '/').'/projects/micro-projects?projectDetailsModal='.(int) $p->id : null,
                ];
            }
        }

        return $at;
    }
}
