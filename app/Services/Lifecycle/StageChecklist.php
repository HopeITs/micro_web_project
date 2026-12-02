<?php

declare(strict_types=1);

namespace App\Services\Lifecycle;

use App\Models\WebAccount;
use App\Services\Applications\ApplicationService;
use App\Services\Attachments\AttachmentService;
use App\Support\ProjectWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * "What this stage needs" (X7 T1b): a read-only list for the project's current state, computed from the saved data and from the
 * sequence NextStep already follows. It adds no rule and enforces none; a link is offered only where the account may open it.
 */
final class StageChecklist
{
    public function __construct(private ProjectTaskService $tasks) {}

    /** A checklist for this project, or (old records had no project) one of its beneficiary's without a project. Shared with NextStep. */
    public static function hasChecklist(int $projectId): bool
    {
        $person = DB::table('project_applicants')->where('project_id', $projectId)->whereNull('deleted_at')
            ->orderByRaw('CASE WHEN role = ? THEN 0 ELSE 1 END', [ApplicationService::BENEFICIARY])->orderBy('id')->value('person_id');

        return DB::table('checklists')->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('project_id', $projectId)->orWhere(fn ($q) => $q->whereNull('project_id')->where('person_id', $person ?? 0)))->exists();
    }

    /**
     * @param  array<string, bool>  $flags  the project page's flags ('tracks', 'write', 'checklist', 'finance')
     * @param  ?array<string, mixed>  $loan  ProjectWorkspace::loan(), only for accounts holding finance.view
     * @param  ?array<string, mixed>  $files  ProjectWorkspace::files(), null when the account may not see attachments
     * @param  ?array<string, mixed>  $scores  ProjectWorkspace::scoreSheet()
     * @return list<array{key: string, label: string, done: bool, fact: ?string, url: ?string, action: ?string}>
     */
    public function for(WebAccount $account, object $project, ?string $state, array $flags, ?array $loan, ?array $files, ?array $scores): array
    {
        if (! ($flags['tracks'] ?? false)) {
            return [];
        }
        $id = (int) $project->id;
        $city = (int) $project->city_id;
        $locale = app()->getLocale();
        $items = [];
        $add = function (string $key, string $label, bool $done, ?string $fact = null, ?string $url = null, ?string $action = null) use (&$items) {
            $items[] = ['key' => $key, 'label' => $label, 'done' => $done, 'fact' => $fact, 'url' => $url, 'action' => $url === null ? null : __('project_page.needs.actions.'.$action)];
        };
        $edit = ($flags['write'] ?? false) ? route('applications.edit', ['locale' => $locale, 'project' => $id]) : null;
        $finance = ($flags['finance'] ?? false) ? route('finance.show', ['locale' => $locale, 'project' => $id]) : null;
        $tasks = function (string $type) use ($account, $city, $id, $add, $locale) {
            if (! $this->tasks->canView($account, $city)) {
                return;
            }
            $linked = false;
            foreach ($this->tasks->tasks($id)->where('type', $type) as $task) {
                $name = $locale === 'en' && $task->name_en ? $task->name_en : $task->name_ar;
                $link = ! $task->done && ! $linked;
                $linked = $linked || $link;
                $add('task', $name, $task->done, $task->done && $task->task_date ? substr((string) $task->task_date, 0, 10) : null, $link ? '#tasks' : null, 'tasks');
            }
        };
        $full = ($project->application_stage ?? null) === 'full';
        $score = function () use ($full, $scores, $edit, $add) {
            if ($full && $scores !== null) {
                $add('scores', __('project_page.needs.scores'), (bool) $scores['filled'], null, $scores['filled'] ? null : $edit, 'scores');
            }
        };

        switch ($state) {
            case LifecycleService::ON_HOLD:
                $add('full', __('project_page.needs.full'), $full, null, $full ? null : $edit, 'form');
                $score();
                break;
            case LifecycleService::WAITING:
            case LifecycleService::UNDER_REVIEW:
                $add('checklist', __('project_page.needs.checklist'), self::hasChecklist($id), null,
                    ($flags['checklist'] ?? false) ? route('checklists.show', ['locale' => $locale, 'project' => $id]) : null, 'checklist');
                $tasks('a');
                $score();
                break;
            case LifecycleService::ACCEPTED:
                $donor = $project->donor_id ? DB::table('donors')->where('id', $project->donor_id)->first(['name_ar', 'name_en']) : null;
                $add('donor', __('project_page.needs.donor'), $donor !== null, $donor ? ($locale === 'en' && $donor->name_en ? $donor->name_en : $donor->name_ar) : null);
                $recorded = DB::table('loans')->where('project_id', $id)->whereNull('deleted_at')->exists();
                $add('loan', __('project_page.needs.loan'), $recorded, $recorded && $loan !== null ? ProjectWorkspace::money($loan['amount'], $loan['currency']) : null, $finance, 'finance');
                $tasks('f');
                break;
            case LifecycleService::FINANCED:
                $tasks('f');
                if ($loan !== null && $loan['rows'] !== []) {
                    $paid = count(array_filter($loan['rows'], fn ($r) => $r['paid']));
                    $total = count($loan['rows']);
                    $fact = __('project_page.needs.of', ['paid' => $paid, 'total' => $total]);
                    if ($loan['overdue'] > 0) {
                        $fact .= ' · '.trans_choice('project_page.needs.overdue', $loan['overdue'], ['count' => $loan['overdue']]);
                    }
                    $add('instalments', __('project_page.needs.instalments'), $paid === $total, $fact, $finance, 'finance');
                }
                if ($files !== null) {
                    $cleared = DB::table('attachments as a')->join('attachment_types as t', 't.id', '=', 'a.attachment_type_id')
                        ->where('a.project_id', $id)->where('t.name_en', AttachmentService::CLEARANCE)->whereNull('a.deleted_at')->exists();
                    $add('clearance', __('project_page.needs.clearance'), $cleared, null, ! $cleared && $files['canUpload'] ? '#attachments' : null, 'attachments');
                }
                break;
        }

        return $items;
    }
}
