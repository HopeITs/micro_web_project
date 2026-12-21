<?php

declare(strict_types=1);

namespace App\Support\Lookup;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who in Micro Projects carries a national number: a project owner (with each project's current state), a member of a
 * beneficiary's family (with that beneficiary and their projects) or only registered. Self-contained on purpose (query builder
 * only) so the relief project can copy it for the reverse search, pointing it at the Micro database.
 * To copy with it: components/hc/person-match.blade.php, the national.php language files and the `hc.stage_*` words (projects without a state).
 *
 * A family row belongs to its `provider_person_id`; without one, only a row whose relation is "مستفيد" heads its own household.
 *
 * Returns the shape drawn by <x-hc.person-match>, plus person_id, city_id and lines' project_id for the caller's links.
 */
final class MicroLookup
{
    private const BENEFICIARY = 'مستفيد';

    public function __construct(private ?string $connection = null, private ?string $database = null) {}

    /** @return list<array<string, mixed>> $key: the digits of the number without leading zeros */
    public function find(string $key): array
    {
        $people = $this->table('people', 'p')->join($this->name('cities').' as c', 'c.id', '=', 'p.city_id')->whereNull('p.deleted_at')
            ->where('p.national_number', 'like', '%'.substr($key, -5).'%')
            ->get(['p.id', 'p.city_id', 'p.first_name', 'p.father_name', 'p.last_name', 'p.national_number', 'c.code', 'c.name_ar', 'c.name_en'])
            ->filter(fn ($p) => ltrim((string) preg_replace('/\D/', '', (string) $p->national_number), '0') === $key)->values();
        if ($people->isEmpty()) {
            return [];
        }
        $en = app()->getLocale() === 'en';
        $families = $this->families($people->pluck('id')->map(fn ($id) => (int) $id)->all());
        $heads = $families->flatten(1)->pluck('head_id')->filter()->unique()->values()->all();
        $names = $this->table('people')->whereIn('id', $heads)->whereNull('deleted_at')->get(['id', 'first_name', 'father_name', 'last_name'])
            ->mapWithKeys(fn ($p) => [(int) $p->id => $this->fullName($p)]);
        $projects = $this->projects([...$people->pluck('id')->all(), ...$heads]);

        return $people->map(function ($p) use ($families, $names, $projects, $en) {
            $memberships = [];
            $own = $projects->get($p->id) ?? [];
            if ($own !== []) {
                $memberships[] = ['badge' => __('national.beneficiary'), 'tone' => 'ok', 'role' => __('national.project_owner'), 'lines' => $own];
            }
            foreach (($families->get($p->id) ?? collect())->where('head_id', '!=', (int) $p->id)->unique(fn ($f) => $f->family_id.'-'.$f->head_id) as $f) {
                $theirs = $f->head_id ? ($projects->get($f->head_id) ?? []) : [];
                $lines = [['text' => __('national.family_code', ['code' => $f->family_number])]];
                if ($f->head_id && isset($names[$f->head_id])) {
                    $lines[] = ['text' => __('national.head_is', ['name' => $names[$f->head_id]])];
                }
                $memberships[] = [
                    'badge' => __($theirs === [] ? 'national.family_member' : 'national.member_of_beneficiary'), 'tone' => $theirs === [] ? null : 'info',
                    'role' => (string) ($en && $f->name_en ? $f->name_en : $f->name_ar), 'lines' => [...$lines, ...$theirs],
                ];
            }

            return [
                'person_id' => (int) $p->id, 'city_id' => (int) $p->city_id, 'name' => $this->fullName($p), 'national_number' => (string) $p->national_number,
                'place' => $en ? $p->name_en : $p->name_ar,
                'memberships' => $memberships ?: [['badge' => __('national.registered_only'), 'tone' => null, 'role' => '', 'lines' => []]],
            ];
        })->all();
    }

    /** @return Collection<int, Collection<int, object>> the family rows of each person, with the head (0 when unknown) */
    private function families(array $ids): Collection
    {
        return $this->table('family_members', 'm')->join($this->name('families').' as f', 'f.id', '=', 'm.family_id')
            ->leftJoin($this->name('relations').' as r', 'r.id', '=', 'm.relation_id')
            ->whereIn('m.person_id', $ids)->whereNull('m.deleted_at')->whereNull('f.deleted_at')->orderBy('m.id')
            ->get(['m.person_id', 'm.family_id', 'm.provider_person_id', 'f.family_number', 'r.name_ar', 'r.name_en'])
            ->map(function ($row) {
                $row->head_id = (int) $row->provider_person_id ?: ($row->name_ar === self::BENEFICIARY ? (int) $row->person_id : 0);

                return $row;
            })->groupBy('person_id');
    }

    /** @return Collection<int, list<array{project_id: int, text: string, badge: string}>> the projects each person applied to */
    private function projects(array $ids): Collection
    {
        $en = app()->getLocale() === 'en';

        return $this->table('project_applicants', 'a')->join($this->name('projects').' as pr', 'pr.id', '=', 'a.project_id')
            ->join($this->name('cities').' as c', 'c.id', '=', 'pr.city_id')
            ->leftJoin($this->name('project_state_history').' as h', fn ($j) => $j->on('h.project_id', '=', 'pr.id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->leftJoin($this->name('project_states').' as s', 's.id', '=', 'h.project_state_id')
            ->whereNull('a.deleted_at')->whereNull('pr.deleted_at')->whereIn('a.person_id', $ids)->orderByDesc('pr.request_date')
            ->get(['a.person_id', 'pr.id', 'pr.project_number', 'pr.application_stage', 'c.code', 's.name_ar', 's.name_en'])
            ->groupBy('person_id')->map(fn ($rows) => $rows->map(fn ($r) => [
                'project_id' => (int) $r->id, 'text' => strtoupper((string) $r->code).'-'.$r->project_number,
                'badge' => $r->name_ar === null ? __('hc.stage_'.$r->application_stage) : (string) ($en && $r->name_en ? $r->name_en : $r->name_ar),
            ])->values()->all());
    }

    private function fullName(object $p): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $p->first_name.' '.$p->father_name.' '.$p->last_name));
    }

    private function name(string $table): string
    {
        return ($this->database ? $this->database.'.' : '').$table;
    }

    private function table(string $table, ?string $alias = null): Builder
    {
        return DB::connection($this->connection)->table($this->name($table).($alias ? ' as '.$alias : ''));
    }
}
