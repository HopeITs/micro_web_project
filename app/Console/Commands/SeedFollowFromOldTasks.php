<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\FollowUp\FollowStepDefaults;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * X13.1 (owner decision of 14 Dec 2026: "use the old board's data only"): the ticks of the old task board become done steps of the
 * new follow-up path, once. Without --write it only reports. A step that already has a decision on the path is never touched, so the
 * command may run again (after the final transfer of the real data) without overwriting anyone's work.
 */
final class SeedFollowFromOldTasks extends Command
{
    protected $signature = 'follow:seed-from-old {--write : Write the steps; without it the command only reports}';

    protected $description = 'Carry the ticks of the old task board into the new follow-up path (report first, --write to save)';

    public function handle(): int
    {
        $write = (bool) $this->option('write');
        $links = $this->linkSteps($write);
        $linked = count($links);
        // Without --write the links are not saved, so they are added here to report what a run would carry over.
        $steps = DB::table('follow_steps')->whereNotNull('task_definition_id')->pluck('id', 'task_definition_id')->union($links);
        if ($steps->isEmpty()) {
            $this->warn('No follow-up step is linked to an old task; nothing to carry over.');

            return self::SUCCESS;
        }
        $names = DB::table('follow_steps')->pluck('name_ar', 'id');
        $have = DB::table('project_follow_steps')->whereNull('deleted_at')->get(['project_id', 'follow_step_id'])
            ->mapWithKeys(fn ($r) => [$r->project_id.':'.$r->follow_step_id => true]);
        $counts = [];
        $skipped = 0;
        $now = now();
        DB::table('project_tasks as t')->join('projects as p', 'p.id', '=', 't.project_id')
            ->whereNull('t.deleted_at')->whereNull('p.deleted_at')->where('t.state', 1)->whereIn('t.task_definition_id', $steps->keys()->all())
            ->orderBy('t.id')->select(['t.id', 't.project_id', 't.task_definition_id', 't.task_date', 'p.city_id'])
            ->chunk(1000, function ($rows) use ($steps, &$have, &$counts, &$skipped, $write, $now) {
                $insert = [];
                foreach ($rows as $row) {
                    $step = (int) $steps[$row->task_definition_id];
                    $key = $row->project_id.':'.$step;
                    if (isset($have[$key])) {
                        $skipped++;

                        continue;
                    }
                    $have[$key] = true;
                    $counts[$step] = ($counts[$step] ?? 0) + 1;
                    $insert[] = ['city_id' => $row->city_id, 'project_id' => $row->project_id, 'follow_step_id' => $step, 'status' => 'done',
                        'done_on' => $row->task_date === null ? null : substr((string) $row->task_date, 0, 10), 'done_by_account_id' => null, 'source' => 'seeded',
                        'note' => null, 'created_at' => $now, 'updated_at' => $now];
                }
                if ($write && $insert !== []) {
                    DB::table('project_follow_steps')->insert($insert);
                }
            });

        $this->table(['Step', 'Done steps carried over'], collect($counts)->map(fn ($n, $id) => [$names[$id] ?? $id, $n])->values()->all());
        $this->line(sprintf('%s %d step(s); %d already decided on the path and left as they are; %d step link(s) to old tasks %s.',
            $write ? 'Wrote' : 'Would write', array_sum($counts), $skipped, $linked, $write ? 'filled' : 'to fill'));
        $write || $this->comment('Nothing was written. Run again with --write to save.');

        return self::SUCCESS;
    }

    /**
     * Fills the old-task link of the default steps whose task exists now (a database loaded after the steps were installed).
     *
     * @return array<int, int> task definition id => step id, for the links filled (or to fill)
     */
    private function linkSteps(bool $write): array
    {
        $filled = [];
        foreach (FollowStepDefaults::ROWS as [$ar, , , , , , , $task]) {
            if ($task === null) {
                continue;
            }
            $id = DB::table('task_definitions')->where('name_ar', $task)->orderBy('id')->value('id');
            $step = DB::table('follow_steps')->where('name_ar', $ar)->whereNull('task_definition_id')->value('id');
            if ($id !== null && $step !== null) {
                $filled[(int) $id] = (int) $step;
                $write && DB::table('follow_steps')->where('id', $step)->update(['task_definition_id' => $id, 'updated_at' => now()]);
            }
        }

        return $filled;
    }
}
