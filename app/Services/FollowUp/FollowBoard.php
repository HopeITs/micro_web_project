<?php

declare(strict_types=1);

namespace App\Services\FollowUp;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Lifecycle\LifecycleService;
use App\Support\AccountLabel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The "project follow-up" page (X13.1b, owner 15 Dec 2026): every file of the team on one screen, like the old task board — a row per
 * file, a column per step of the chosen phase — so the volunteers and their manager follow the same thing. A file is a project that is
 * being worked on (under review, accepted, financed, delayed, or rejected and still waiting for its message) or that has a responsible
 * volunteer, whose state is not final and whose path is not complete. Cities are those where the account holds `tasks.view`; an
 * all-cities administrator therefore sees every governorate and a city manager their own city.
 */
final class FollowBoard
{
    /** States whose files are followed (the filter's choices). */
    public const WORKED_STATES = [LifecycleService::UNDER_REVIEW, LifecycleService::ACCEPTED, LifecycleService::FINANCED, LifecycleService::DELAYED, LifecycleService::REJECTED];

    /** Always followed: the study and the accepted files waiting for their loan. */
    public const OPEN_STATES = [LifecycleService::UNDER_REVIEW, LifecycleService::ACCEPTED];

    /**
     * Followed only while recent (or with a responsible volunteer): the real data holds thousands of rejected, delayed and financed
     * projects from past years that nobody works on any more (15 Dec 2026: 3,904 rejected, 1,056 delayed, 1,741 financed).
     */
    public const RECENT_STATES = [LifecycleService::FINANCED, LifecycleService::DELAYED, LifecycleService::REJECTED];

    public const RECENT_DAYS = 90;

    public const TABS = ['mine', 'team', 'stuck', 'rejected'];

    public const PHASES = ['study', 'accepted', 'financed'];

    /** A file with no progress for longer than this is "stuck". */
    public const STUCK_DAYS = 14;

    public const PER_PAGE = 50;

    /** Safety limit of files read at once. */
    private const LIMIT = 5000;

    public function __construct(private AccountAccess $access, private FollowPath $path) {}

    /** @return Collection<int, object> the cities the account may follow (id, name_ar, name_en, code) */
    public function cities(WebAccount $account)
    {
        return $this->access->cities($account, 'tasks.view');
    }

    /** Whether the account manages a city (it then sees the team first and the strip of volunteers). */
    public function manages(WebAccount $account): bool
    {
        return $this->access->cities($account, 'lifecycle.manage')->isNotEmpty();
    }

    /**
     * Every file the filters match, with its path, before the tab is applied.
     *
     * @param  array{cities?: list<int>, q?: string, responsible?: list<string>, state?: list<string>}  $filters
     * @return list<array<string, mixed>>
     */
    public function files(WebAccount $account, array $filters): array
    {
        $permitted = $this->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $chosen = array_values(array_intersect(array_map('intval', $filters['cities'] ?? []), $permitted));
        $cities = $chosen === [] ? $permitted : $chosen;
        if ($cities === []) {
            return [];
        }
        $current = fn ($s, array $states) => $s->from('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->whereColumn('h.project_id', 'p.id')->where('h.is_current', true)->whereNull('h.deleted_at')->whereIn('s.name_en', $states);
        $q = trim(mb_substr((string) ($filters['q'] ?? ''), 0, 100));
        $responsible = array_values(array_map('strval', $filters['responsible'] ?? []));
        $states = array_values(array_intersect($filters['state'] ?? [], self::WORKED_STATES));

        $projects = DB::table('projects as p')->whereNull('p.deleted_at')->whereIn('p.city_id', $cities)
            ->where(fn ($w) => $w->whereNotNull('p.responsible_account_id')->orWhereExists(fn ($s) => $current($s, self::OPEN_STATES))
                ->orWhereExists(fn ($s) => $current($s, self::RECENT_STATES)->where('h.changed_on', '>=', now()->subDays(self::RECENT_DAYS)->toDateString())))
            ->whereNotExists(fn ($s) => $current($s, FollowPath::FINAL_STATES))
            ->when($states !== [], fn ($w) => $w->whereExists(fn ($s) => $current($s, $states)))
            ->when($responsible !== [], fn ($w) => $w->where(function ($w) use ($responsible) {
                $ids = array_map('intval', array_filter($responsible, fn ($r) => $r !== '0'));
                $ids !== [] && $w->orWhereIn('p.responsible_account_id', $ids);
                in_array('0', $responsible, true) && $w->orWhereNull('p.responsible_account_id');
            }))
            ->when($q !== '', fn ($w) => $w->where(function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $w->where('p.project_number', 'like', $like)->orWhereExists(fn ($s) => $s->from('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')
                    ->whereColumn('a.project_id', 'p.id')->whereNull('a.deleted_at')
                    ->where(fn ($n) => $n->where('pe.first_name', 'like', $like)->orWhere('pe.last_name', 'like', $like)));
            }))
            ->orderBy('p.id')->limit(self::LIMIT)
            ->get(['p.id', 'p.city_id', 'p.project_number', 'p.project_subtype_id', 'p.responsible_account_id']);
        if ($projects->isEmpty()) {
            return [];
        }

        $ids = $projects->pluck('id')->map(fn ($id) => (int) $id)->all();
        $paths = $this->path->paths($projects);
        $codes = DB::table('cities')->pluck('code', 'id');
        $names = AccountLabel::map($projects->pluck('responsible_account_id'));
        $people = collect();
        $lastStep = collect();
        foreach (array_chunk($ids, 900) as $chunk) {
            $people = $people->union(DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->whereIn('a.project_id', $chunk)
                ->whereNull('a.deleted_at')->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')->get(['a.project_id', 'pe.first_name', 'pe.last_name'])
                ->groupBy('project_id')->map(fn ($r) => trim($r->first()->first_name.' '.$r->first()->last_name)));
            $lastStep = $lastStep->union(DB::table('project_follow_steps')->whereIn('project_id', $chunk)->whereNull('deleted_at')->whereNotNull('done_on')
                ->groupBy('project_id')->selectRaw('project_id, MAX(done_on) as last_on')->pluck('last_on', 'project_id'));
        }
        $en = app()->getLocale() === 'en';
        $cityNames = $this->cities($account)->pluck($en ? 'name_en' : 'name_ar', 'id');
        $today = now()->startOfDay();

        $rows = [];
        foreach ($projects as $p) {
            $id = (int) $p->id;
            $path = $paths[$id];
            if ($path['next'] === null) {
                continue;
            }
            $since = max((string) substr((string) $path['changed_on'], 0, 10), (string) substr((string) ($lastStep[$id] ?? ''), 0, 10));
            $days = $since === '' ? null : (int) Carbon::parse($since)->startOfDay()->diffInDays($today);
            $urgent = FollowPath::awaitsMessage($path);
            $rows[] = [
                'id' => $id, 'city_id' => (int) $p->city_id, 'city' => $cityNames[$p->city_id] ?? '', 'code' => $codes[$p->city_id] ?? '', 'number' => $p->project_number, 'name' => $people[$id] ?? null,
                'state' => $path['state_ar'] === null ? null : ($en ? $path['state'] : $path['state_ar']), 'state_en' => $path['state'],
                'responsible_id' => $p->responsible_account_id === null ? null : (int) $p->responsible_account_id,
                'responsible' => $p->responsible_account_id === null ? null : ($names[$p->responsible_account_id] ?? null),
                'next' => $path['next'],
                // Where the file stands: a rejected file waits for its message first, whatever study step is still open.
                'at' => $urgent ? collect($path['steps'])->firstWhere('proof', 'notified') : $path['next'],
                'done' => $path['done'], 'total' => $path['total'], 'steps' => $path['steps'],
                'since' => $since === '' ? null : $since, 'days' => $days,
                'urgent' => $urgent,
                'stuck' => $days !== null && $days > self::STUCK_DAYS,
                'project' => $p,
            ];
        }

        return self::ordered($rows);
    }

    /** Rejections waiting for their message first, then the files waiting longest. @param list<array<string, mixed>> $rows */
    public static function ordered(array $rows): array
    {
        usort($rows, fn ($a, $b) => [$b['urgent'], (string) $a['since'], $a['id']] <=> [$a['urgent'], (string) $b['since'], $b['id']]);

        return $rows;
    }

    /** The files of a tab of "all files"; "my steps" is MySteps::rows(). @param  list<array<string, mixed>>  $rows */
    public function inTab(array $rows, string $tab): array
    {
        return array_values(array_filter($rows, fn ($r) => match ($tab) {
            'stuck' => $r['stuck'],
            'rejected' => $r['urgent'],
            default => true,
        }));
    }

    /**
     * The volunteers of the files (and one entry for files without a volunteer) with their files and how many are stuck.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{id: string, name: ?string, files: int, stuck: int}>
     */
    public function team(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $key = (string) ($r['responsible_id'] ?? 0);
            $out[$key] ??= ['id' => $key, 'name' => $r['responsible'], 'files' => 0, 'stuck' => 0];
            $out[$key]['files']++;
            $out[$key]['stuck'] += $r['stuck'] ? 1 : 0;
        }
        uasort($out, fn ($a, $b) => [$a['id'] === '0', $a['name']] <=> [$b['id'] === '0', $b['name']]);

        return array_values($out);
    }

    /** The cells of a phase for one row: the step, its mark, whether the file stands there (`next`) and whether the account may tick it here. */
    public function cells(WebAccount $account, array $row, string $phase): array
    {
        $out = [];
        foreach ($row['steps'] as $step) {
            if ($step['phase'] !== $phase) {
                continue;
            }
            $mark = match (true) {
                $step['applies'] === 'no' || ($step['applies'] === 'yes' && $step['status'] === 'not_needed') => 'skip',
                $step['applies'] === 'later' => 'later',
                $step['status'] === 'done' => 'done',
                $step['ask'] => 'ask',
                $step['record'] === 'partial' => 'partial',
                $row['at']['id'] === $step['id'] => 'next',
                default => 'open',
            };
            // What the website says cannot be taken back here.
            $fixed = $step['status'] === 'done' && $step['source'] === 'auto' && in_array($step['proof'], FollowPath::AUTOMATIC, true);
            $can = $step['applies'] === 'yes' && in_array($step['status'], ['done', 'open'], true) && ! $fixed && $this->path->canTick($account, $row['project'], (object) $step);
            // No complete record behind the step: an open one asks for it when pressed, a done one (the old board, an old tick) cannot be ticked again without it.
            $out[] = ['id' => $step['id'], 'mark' => $mark, 'next' => $row['at']['id'] === $step['id'], 'can' => $can, 'no_record' => $step['proof'] !== 'manual' && ! $step['proved'],
                'hint' => $step['hint'],
                // The volunteer and the decision are set on the project page, by whoever may.
                'set' => $step['applies'] === 'yes' && $step['status'] === 'open' && in_array($step['proof'], FollowPath::SET_ELSEWHERE, true) && $this->path->canAssign($account, $row['city_id']) ? $step['proof'] : null];
        }

        return $out;
    }

    /** @return list<object> the steps of a phase, in order (the columns) */
    public function columns(string $phase): array
    {
        $en = app()->getLocale() === 'en';

        return $this->path->steps()->where('phase', $phase)->map(fn ($s) => (object) ['id' => (int) $s->id, 'label' => $en && $s->name_en ? $s->name_en : $s->name_ar, 'role' => $s->role])->values()->all();
    }

    /** The volunteers who appear as responsible in the account's cities (the filter's choices). */
    public function volunteers(WebAccount $account): array
    {
        $cities = $this->cities($account)->pluck('id')->all();
        $ids = DB::table('projects')->whereIn('city_id', $cities)->whereNotNull('responsible_account_id')->whereNull('deleted_at')->distinct()->pluck('responsible_account_id');

        return ['0' => __('follow.no_responsible')] + AccountLabel::map($ids)->mapWithKeys(fn ($n, $id) => [(string) $id => $n])->all();
    }
}
