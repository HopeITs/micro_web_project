<?php

declare(strict_types=1);

namespace App\Services\Lifecycle;

use App\Models\WebAccount;
use App\Services\Applications\ApplicationService;
use App\Services\Attachments\AttachmentService;
use App\Services\Finance\FinanceService;
use App\Services\Strength\StrengthService;
use App\Support\ProjectWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * "What this stage needs" (X7 T1b): a read-only list for the project's current state, computed from the saved data and from the
 * sequence NextStep already follows. It adds no rule and enforces none; a link is offered only where the account may open it.
 * X7: drawer. Three small items are completed in a side drawer of the list (ProjectNeeds): a stage task, the clearance paper and the
 * donor. `drawer` names that form; it is offered only when the account passes the same check the service of that action applies.
 */
final class StageChecklist
{
    public function __construct(private ProjectTaskService $tasks, private AttachmentService $attachments, private FinanceService $finance, private StrengthService $strength) {}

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
     * @return list<array{key: string, label: string, done: bool, fact: ?string, url: ?string, action: ?string, drawer: ?string}>
     */
    public function for(WebAccount $account, object $project, ?string $state, array $flags, ?array $loan, ?array $files): array
    {
        if (! ($flags['tracks'] ?? false)) {
            return [];
        }
        $id = (int) $project->id;
        $city = (int) $project->city_id;
        $locale = app()->getLocale();
        $items = [];
        $add = function (string $key, string $label, bool $done, ?string $fact = null, ?string $url = null, ?string $action = null, ?string $drawer = null) use (&$items) {
            $items[] = ['key' => $key, 'label' => $label, 'done' => $done, 'fact' => $fact, 'url' => $drawer === null ? $url : null,
                'action' => match (true) {
                    $drawer !== null => __('project_page.needs.drawer.open_'.explode(':', $drawer)[0]), $url !== null => __('project_page.needs.actions.'.$action), default => null
                },
                'drawer' => $drawer];
        };
        $edit = ($flags['write'] ?? false) ? route('applications.edit', ['locale' => $locale, 'project' => $id]) : null;
        $finance = ($flags['finance'] ?? false) ? route('finance.show', ['locale' => $locale, 'project' => $id]) : null;
        $tasks = function (string $type) use ($account, $city, $id, $add, $locale) {
            if (! $this->tasks->canView($account, $city)) {
                return;
            }
            $linked = false;
            // X7: drawer. The tasks this account may tick here (ProjectTaskService::set checks the same list again).
            $tickable = $this->tasks->tickable($account, $city);
            foreach ($this->tasks->tasks($id)->where('type', $type) as $task) {
                $name = $locale === 'en' && $task->name_en ? $task->name_en : $task->name_ar;
                $drawer = ! $task->done && in_array((int) $task->task_definition_id, $tickable, true) ? 'task:'.$task->id : null;
                $link = $drawer === null && ! $task->done && ! $linked;
                $linked = $linked || $link;
                $add('task', $name, $task->done, $task->done && $task->task_date ? substr((string) $task->task_date, 0, 10) : null, $link ? '#tasks' : null, 'tasks', $drawer);
            }
        };
        $full = ($project->application_stage ?? null) === 'full';
        // X9.10: a reminder before funding, never a blocker. The link is shown only to accounts that may write the assessment.
        $strengthNeed = function () use ($id, $city, $account, &$items) {
            $done = $this->strength->find($id) !== null;
            $link = ! $done && $this->strength->canWrite($account, $city) ? route('strength.show', ['locale' => app()->getLocale(), 'project' => $id]) : null;
            $items[] = ['key' => 'strength', 'label' => __('strength.entry.need'), 'done' => $done, 'fact' => null, 'url' => $link,
                'action' => $link === null ? null : __('strength.entry.action'), 'drawer' => null];
        };

        switch ($state) {
            case LifecycleService::ON_HOLD:
                $add('full', __('project_page.needs.full'), $full, null, $full ? null : $edit, 'form');
                $strengthNeed();
                break;
            case LifecycleService::WAITING:
            case LifecycleService::UNDER_REVIEW:
                $add('checklist', __('project_page.needs.checklist'), self::hasChecklist($id), null,
                    ($flags['checklist'] ?? false) ? route('checklists.show', ['locale' => $locale, 'project' => $id]) : null, 'checklist');
                $tasks('a');
                $strengthNeed();
                break;
            case LifecycleService::ACCEPTED:
                $donor = $project->donor_id ? DB::table('donors')->where('id', $project->donor_id)->first(['name_ar', 'name_en']) : null;
                // X7: drawer. Chosen in the drawer by those who may write the finance page (FinanceService::saveDonor: finance.view + finance.manage).
                $add('donor', __('project_page.needs.donor'), $donor !== null, $donor ? ($locale === 'en' && $donor->name_en ? $donor->name_en : $donor->name_ar) : null,
                    drawer: $donor === null && ($flags['finance'] ?? false) && $this->finance->canManage($account, $city) ? 'donor' : null);
                $recorded = DB::table('loans')->where('project_id', $id)->whereNull('deleted_at')->exists();
                $add('loan', __('project_page.needs.loan'), $recorded, $recorded && $loan !== null ? ProjectWorkspace::money($loan['amount'], $loan['currency']) : null, $finance, 'finance');
                $tasks('f');
                $strengthNeed();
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
                    // X7: drawer. Uploaded in the drawer when the clearance type is one the account may upload here (AttachmentService::upload).
                    $drawer = ! $cleared && $this->clearanceType($account, $city) !== null ? 'clearance' : null;
                    $add('clearance', __('project_page.needs.clearance'), $cleared, null, ! $cleared && $files['canUpload'] ? '#attachments' : null, 'attachments', $drawer);
                }
                break;
        }

        return $items;
    }

    /** X7: drawer. The id of the clearance attachment type when the account may upload it in the city, else null. */
    public function clearanceType(WebAccount $account, int $city): ?int
    {
        $type = $this->attachments->uploadTypes($account, $city)->firstWhere('name_en', AttachmentService::CLEARANCE);

        return $type === null ? null : (int) $type->id;
    }
}
