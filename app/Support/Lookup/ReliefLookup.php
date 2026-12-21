<?php

declare(strict_types=1);

namespace App\Support\Lookup;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who in the relief database carries a national number, and are they a current beneficiary. Self-contained on purpose (query
 * builder only, no models) so the same file can be copied between the Micro and relief projects.
 *
 * Relief's own rules: a family is supported while it has an active row in `family_enrollments`; a person is a beneficiary of it
 * while they have not left it and their current status in that family counts as an active member (MemberCounts in relief).
 *
 * Returns the shape drawn by <x-hc.person-match>: name, national_number, place, memberships[{badge, tone, role, lines[{text}]}].
 */
final class ReliefLookup
{
    public function __construct(private ?string $connection = null, private ?string $database = null) {}

    /** @return list<array<string, mixed>> $key: the digits of the number without leading zeros */
    public function find(string $key): array
    {
        $people = $this->table('people')->where('national_number', 'like', '%'.substr($key, -5).'%')->whereNull('deleted_at')->limit(50)
            ->get(['id', 'first_name', 'father_name', 'last_name', 'national_number'])
            ->filter(fn ($p) => ltrim((string) preg_replace('/\D/', '', (string) $p->national_number), '0') === $key)->values();
        if ($people->isEmpty()) {
            return [];
        }
        $memberships = $this->memberships($people->pluck('id')->all());

        return $people->map(fn ($p) => [
            'name' => trim((string) preg_replace('/\s+/u', ' ', $p->first_name.' '.$p->father_name.' '.$p->last_name)),
            'national_number' => (string) $p->national_number,
            'place' => $memberships->get($p->id)?->first()['place'] ?? null,
            'memberships' => $memberships->get($p->id)?->sortByDesc('active')->values()->all()
                ?? [['badge' => __('national.no_family'), 'tone' => null, 'role' => '', 'lines' => []]],
        ])->all();
    }

    /** @return Collection<int, Collection<int, array<string, mixed>>> by person id */
    private function memberships(array $ids): Collection
    {
        $en = app()->getLocale() === 'en';
        $name = fn (?string $ar, ?string $english) => (string) ($en && $english ? $english : $ar);
        $rows = $this->table('family_members', 'm')
            ->join($this->name('families').' as f', 'f.id', '=', 'm.family_id')
            ->leftJoin($this->name('centers').' as c', 'c.id', '=', 'f.center_id')
            ->leftJoin($this->name('relations').' as r', 'r.id', '=', 'm.relation_id')
            ->leftJoin($this->name('person_status_history').' as h', fn ($j) => $j->on('h.person_id', '=', 'm.person_id')
                ->on('h.family_id', '=', 'm.family_id')->where('h.is_current', true)->whereNull('h.deleted_at'))
            ->leftJoin($this->name('person_statuses').' as s', 's.id', '=', 'h.person_status_id')
            ->whereIn('m.person_id', $ids)->whereNull('m.deleted_at')->whereNull('f.deleted_at')->orderBy('m.id')
            ->get(['m.person_id', 'm.family_id', 'm.is_receiver', 'm.left_on', 'f.code', 'r.name_ar as relation_ar', 'r.name_en as relation_en',
                's.name_ar as status_ar', 's.name_en as status_en', 's.is_active_member', 'c.name_ar as center_ar', 'c.name_en as center_en']);
        $enrollments = $this->table('family_enrollments')->whereIn('family_id', $rows->pluck('family_id')->all())->whereNull('deleted_at')
            ->get(['family_id', 'is_active', 'activated_on', 'deactivated_on'])->groupBy('family_id');

        return $rows->map(function ($row) use ($enrollments, $name) {
            $of = $enrollments->get($row->family_id) ?? collect();
            $current = $of->firstWhere('is_active', 1);
            $stopped = $of->max('deactivated_on');
            $active = $current !== null && $row->left_on === null && (bool) $row->is_active_member;
            $status = $name($row->status_ar, $row->status_en);
            $lines = [__('national.family_code', ['code' => $row->code])];
            if ($status !== '') {
                $lines[] = __('national.member_status', ['status' => $status]);
            }
            $lines[] = match (true) {
                $current !== null => __('national.family_supported', ['date' => $current->activated_on ? substr((string) $current->activated_on, 0, 10) : '—']),
                $stopped !== null => __('national.family_stopped', ['date' => substr((string) $stopped, 0, 10)]),
                default => __('national.family_unsupported'),
            };
            if ($row->left_on !== null) {
                $lines[] = __('national.left_family', ['date' => substr((string) $row->left_on, 0, 10)]);
            }
            $role = $name($row->relation_ar, $row->relation_en);

            return [
                'person_id' => $row->person_id, 'active' => $active, 'place' => $name($row->center_ar, $row->center_en),
                'badge' => __($active ? 'national.beneficiary_active' : 'national.beneficiary_inactive'), 'tone' => $active ? 'ok' : 'danger',
                'role' => trim($role.($row->is_receiver ? ' · '.__('national.receiver') : ''), ' ·'),
                'lines' => array_map(fn ($text) => ['text' => $text], $lines),
            ];
        })->groupBy('person_id');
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
