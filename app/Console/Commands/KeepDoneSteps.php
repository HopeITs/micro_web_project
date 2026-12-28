<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\FollowUp\FollowPath;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * X13.11 (owner, 23 Dec 2026): a step is now done when its record is complete and a person answered "yes, it is done". The steps that
 * were done before, because any record existed, stay done: this command stores that answer for them (source `auto`, no date, no
 * account), so they stay done as long as a record exists. A step with a live decision (done, not needed, or the old "not done") is never
 * touched; a removed one is used again.
 *
 * Run it right after the deploy of this change and once at every transfer of the real data, never as a routine: it would answer "yes"
 * for the steps that wait for a person. Counts only, never a name or a project number.
 */
final class KeepDoneSteps extends Command
{
    protected $signature = 'follow:keep-done {--write : Write the steps; without it the command only reports}';

    protected $description = 'Keep the steps done that were done by the mere presence of a record (report first, --write to save)';

    public function handle(FollowPath $path): int
    {
        $write = (bool) $this->option('write');
        $now = now();
        $new = $revived = $partial = [];
        DB::table('projects')->whereNull('deleted_at')->select(['id', 'city_id', 'project_subtype_id', 'responsible_account_id'])
            ->chunkById(500, function ($projects) use ($path, $write, $now, &$new, &$revived, &$partial) {
                $rows = [];
                foreach (DB::table('project_follow_steps')->whereIn('project_id', $projects->pluck('id')->all())->get(['id', 'project_id', 'follow_step_id', 'deleted_at']) as $r) {
                    $rows[$r->project_id.':'.$r->follow_step_id] = $r;
                }
                $cities = $projects->pluck('city_id', 'id');
                $insert = $revive = [];
                foreach ($path->paths($projects) as $project => $data) {
                    foreach ($data['steps'] as $step) {
                        // Any record at all: the presence rule of the path before this change (FollowPath::records keeps it).
                        if ($step['applies'] !== 'yes' || in_array($step['record'], [null, 'none'], true) || in_array($step['proof'], FollowPath::AUTOMATIC, true)) {
                            continue;
                        }
                        $row = $rows[$project.':'.$step['id']] ?? null;
                        if ($row !== null && $row->deleted_at === null) {
                            continue;
                        }
                        $step['record'] === 'partial' && $partial[$step['id']] = ($partial[$step['id']] ?? 0) + 1;
                        if ($row !== null) {
                            $revive[] = $row->id;
                            $revived[$step['id']] = ($revived[$step['id']] ?? 0) + 1;

                            continue;
                        }
                        $new[$step['id']] = ($new[$step['id']] ?? 0) + 1;
                        $insert[] = ['city_id' => $cities[$project], 'project_id' => $project, 'follow_step_id' => $step['id'], 'status' => 'done', 'source' => 'auto',
                            'created_at' => $now, 'updated_at' => $now];
                    }
                }
                if (! $write) {
                    return;
                }
                DB::transaction(function () use ($insert, $revive, $now) {
                    foreach (array_chunk($insert, 1000) as $part) {
                        DB::table('project_follow_steps')->insert($part);
                    }
                    foreach (array_chunk($revive, 900) as $part) {
                        DB::table('project_follow_steps')->whereIn('id', $part)->whereNotNull('deleted_at')->update(['status' => 'done', 'source' => 'auto', 'done_on' => null,
                            'done_by_account_id' => null, 'note' => null, 'deleted_at' => null, 'updated_at' => $now]);
                    }
                });
            });

        $lines = $path->steps()->filter(fn ($s) => isset($new[$s->id]) || isset($revived[$s->id]))
            ->map(fn ($s) => [$s->name_ar, $new[$s->id] ?? 0, $revived[$s->id] ?? 0, $partial[$s->id] ?? 0])->values()->all();
        $lines === [] || $this->table(['Step', 'New rows', 'Removed rows used again', 'Of them with an incomplete record'], $lines);
        $this->line(sprintf('%s %d step(s) as done: %d new, %d used again; %d of them with an incomplete record.', $write ? 'Kept' : 'Would keep',
            array_sum($new) + array_sum($revived), array_sum($new), array_sum($revived), array_sum($partial)));
        $write || $this->comment('Nothing was written. Run again with --write to save.');

        return self::SUCCESS;
    }
}
