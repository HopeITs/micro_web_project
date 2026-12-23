<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\FollowUp\FollowPath;
use App\Services\FollowUp\FollowStepDefaults;
use App\Services\Website\WebsiteProgress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * X13.1 (owner decision of 14 Dec 2026: "use the old board's data only"): the ticks of the old task board become done steps of the
 * new follow-up path, once. Without --write it only reports. A step that already has a decision on the path is never touched, so the
 * command may run again (after the final transfer of the real data) without overwriting anyone's work.
 *
 * The ticks of the English story and the publication are never carried over (owner, 23 Dec 2026): their steps read the website, and
 * the report counts the old ticks the website does not confirm. Counts only, never a name or a project number.
 */
final class SeedFollowFromOldTasks extends Command
{
    /** Old task => the step that reads the website instead. */
    private const FROM_WEBSITE = ['القصة انكليزي' => 'القصة بالإنكليزي', 'Web' => 'النشر على الموقع'];

    protected $signature = 'follow:seed-from-old {--write : Write the steps; without it the command only reports}';

    protected $description = 'Carry the ticks of the old task board into the new follow-up path (report first, --write to save)';

    public function handle(FollowPath $path, WebsiteProgress $website): int
    {
        $write = (bool) $this->option('write');
        $links = $this->linkSteps($write);
        $linked = count($links);
        // Without --write the links are not saved, so they are added here to report what a run would carry over.
        $steps = DB::table('follow_steps')->whereNotNull('task_definition_id')->pluck('id', 'task_definition_id')->union($links);
        if ($steps->isEmpty()) {
            $this->warn('No follow-up step is linked to an old task; nothing to carry over.');
            $this->websiteReport($website);
            $this->manualReport($path, $website);

            return self::SUCCESS;
        }
        $names = DB::table('follow_steps')->pluck('name_ar', 'id');
        $proofOf = DB::table('follow_steps')->pluck('proof', 'id');
        // A tick taken back later (deleted) is a decision too, and its row still holds the unique key.
        $have = DB::table('project_follow_steps')->get(['project_id', 'follow_step_id'])
            ->mapWithKeys(fn ($r) => [$r->project_id.':'.$r->follow_step_id => true]);
        $counts = [];
        $unproved = [];
        $skipped = $repeated = 0;
        $now = now();
        DB::table('project_tasks as t')->join('projects as p', 'p.id', '=', 't.project_id')
            ->whereNull('t.deleted_at')->whereNull('p.deleted_at')->where('t.state', 1)->whereIn('t.task_definition_id', $steps->keys()->all())
            ->orderBy('t.id')->select(['t.id', 't.project_id', 't.task_definition_id', 't.task_date', 'p.city_id'])
            ->chunk(1000, function ($rows) use ($steps, $path, $proofOf, &$have, &$counts, &$unproved, &$skipped, &$repeated, $write, $now) {
                $insert = [];
                $records = $path->records($rows->pluck('project_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
                foreach ($rows as $row) {
                    $step = (int) $steps[$row->task_definition_id];
                    $key = $row->project_id.':'.$step;
                    if (isset($have[$key])) {
                        $have[$key] === 'now' ? $repeated++ : $skipped++;

                        continue;
                    }
                    $have[$key] = 'now';
                    $counts[$step] = ($counts[$step] ?? 0) + 1;
                    $unproved[$step] = ($unproved[$step] ?? 0) + (isset($records[$proofOf[$step]][(int) $row->project_id]) ? 0 : 1);
                    $insert[] = ['city_id' => $row->city_id, 'project_id' => $row->project_id, 'follow_step_id' => $step, 'status' => 'done',
                        'done_on' => $row->task_date === null ? null : substr((string) $row->task_date, 0, 10), 'done_by_account_id' => null, 'source' => 'seeded',
                        'note' => null, 'created_at' => $now, 'updated_at' => $now];
                }
                if ($write && $insert !== []) {
                    DB::table('project_follow_steps')->insert($insert);
                }
            });

        $this->table(['Step', 'Done steps carried over', 'Of them without a record'], collect($counts)->sortKeys()->map(fn ($n, $id) => [$names[$id] ?? $id, $n, $unproved[$id]])->values()->all());
        $this->line(sprintf('%s %d step(s), %d of them without a record; %d already decided on the path and left as they are; %d repeated old tick(s) of the same step; %d step link(s) to old tasks %s.',
            $write ? 'Wrote' : 'Would write', array_sum($counts), array_sum($unproved), $skipped, $repeated, $linked, $write ? 'filled' : 'to fill'));
        $this->websiteReport($website);
        $this->manualReport($path, $website);
        $write || $this->comment('Nothing was written. Run again with --write to save.');

        return self::SUCCESS;
    }

    /** The old ticks of the two website steps against what the website says. Never written. */
    private function websiteReport(WebsiteProgress $website): void
    {
        $rows = [];
        $known = true;
        foreach (self::FROM_WEBSITE as $task => $step) {
            $ids = DB::table('project_tasks as t')->join('projects as p', 'p.id', '=', 't.project_id')->join('task_definitions as d', 'd.id', '=', 't.task_definition_id')
                ->whereNull('t.deleted_at')->whereNull('p.deleted_at')->where('t.state', 1)->where('d.name_ar', $task)->distinct()->pluck('t.project_id')->map(fn ($id) => (int) $id)->all();
            $stages = $website->forProjects($ids);
            if ($stages === null) {
                $known = false;
                $rows[] = [$step, count($ids), 'unknown', 'unknown', 'unknown'];

                continue;
            }
            $confirmed = count(array_intersect($stages, $step === 'النشر على الموقع' ? ['published'] : WebsiteProgress::ENGLISH));
            $absent = count(array_keys($stages, 'none', true));
            $rows[] = [$step, count($ids), $confirmed, $absent, count($stages) - $confirmed - $absent];
        }
        $this->line('Read from the website, never carried over:');
        $this->table(['Step', 'Old ticks', 'Confirmed by the website', 'Not on the website', 'On the website, at an earlier stage'], $rows);
        $known || $this->warn('The website database is not configured or not reachable: which old ticks it confirms is unknown.');
    }

    /** Steps ticked by hand although their record is missing: counted for the owner, never changed. */
    private function manualReport(FollowPath $path, WebsiteProgress $website): void
    {
        $byName = array_column(FollowStepDefaults::ROWS, 6, 0);
        $rows = [];
        foreach (DB::table('follow_steps')->orderBy('sort_order')->get(['id', 'name_ar', 'proof']) as $step) {
            // A database whose steps still say "manual" for the two website steps is counted by the new rule.
            $proof = str_starts_with($byName[$step->name_ar] ?? '', 'website_') ? $byName[$step->name_ar] : $step->proof;
            if (in_array($proof, ['manual', 'responsible', 'decision'], true)) {
                continue;
            }
            $ids = DB::table('project_follow_steps')->where('follow_step_id', $step->id)->whereNull('deleted_at')->where('status', 'done')->where('source', 'manual')
                ->pluck('project_id')->map(fn ($id) => (int) $id)->all();
            if ($ids === []) {
                continue;
            }
            if (in_array($proof, ['website_english', 'website_published'], true)) {
                $stages = $website->forProjects($ids);
                $missing = $stages === null ? 'unknown' : count(array_diff($stages, $proof === 'website_english' ? WebsiteProgress::ENGLISH : ['published']));
            } else {
                $missing = count(array_diff($ids, array_keys($path->records($ids)[$proof] ?? [])));
            }
            $rows[] = [$step->name_ar, count($ids), $missing];
        }
        $this->line('Ticked by hand on the path (left as they are):');
        $rows === [] ? $this->line('none') : $this->table(['Step', 'Ticked by hand', 'Of them without a record'], $rows);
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
