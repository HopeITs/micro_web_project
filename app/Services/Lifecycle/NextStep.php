<?php

declare(strict_types=1);

namespace App\Services\Lifecycle;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\Applications\ApplicationService;
use App\Services\FollowUp\FollowPath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The "next step" box of a project (UX F2, docs/planning/ux-borrowed-features-2026-11.md): one sentence for what has to happen next,
 * computed from the current state and the project's tasks, and whom it waits on. Owner decision (21 Nov 2026): the box names the role
 * only, never people. For a task, the roles are those of the accounts responsible for it in the city; with nobody responsible, the
 * administrator. The action button appears only where the reader may open the page it leads to.
 */
final class NextStep
{
    public function __construct(private AccountAccess $access, private ApplicationService $applications, private FollowPath $follow) {}

    /** @return ?array{title: string, waiting: ?string, href: ?string, action: ?string, since: ?string} */
    public function for(WebAccount $account, object $project, ?object $current): ?array
    {
        $state = $current?->state_en;
        $city = (int) $project->city_id;
        $locale = app()->getLocale();
        $id = (int) $project->id;
        // The follow-up path decides what comes next in the study and after it (the old task board is no longer read here).
        $open = $this->follow->canView($account, $city) ? ($this->follow->pathFor($project)['next'] ?? null) : null;
        $toState = $this->access->check($account, $city, 'lifecycle.manage') ? '#lifecycle' : null;
        $toPath = $open !== null ? '#follow-path' : null;

        $step = match ($state) {
            LifecycleService::ON_HOLD => $this->step('complete_full', ['data-entry'],
                $this->applications->canWrite($account, $city) ? route('applications.edit', ['locale' => $locale, 'project' => $id]) : null, 'open_form'),
            LifecycleService::WAITING, LifecycleService::UNDER_REVIEW => match (true) {
                ! StageChecklist::hasChecklist($id) => $this->step('checklist', ['data-entry'],
                    $this->access->check($account, $city, 'assessments.view') ? route('checklists.show', ['locale' => $locale, 'project' => $id]) : null, 'open_checklist'),
                $open !== null && $open['proof'] !== 'decision' => $this->pathStep($open, $account, $city, $id, $toPath),
                default => $this->step('decide', ['administrator'], $toState, 'change_state'),
            },
            LifecycleService::DELAYED => $this->step('delayed', ['administrator'], $toState, 'change_state'),
            LifecycleService::ACCEPTED => DB::table('loans')->where('project_id', $id)->whereNull('deleted_at')->exists()
                ? ($open !== null ? $this->pathStep($open, $account, $city, $id, $toPath) : null)
                : $this->step('loan', ['financial'], null, null),
            LifecycleService::FINANCED => $open !== null ? $this->pathStep($open, $account, $city, $id, $toPath) : $this->step('instalments', ['financial'], null, null),
            default => null,
        };
        if ($step === null) {
            return null;
        }
        if ($current?->changed_on) {
            $days = (int) CarbonImmutable::parse($current->changed_on)->startOfDay()->diffInDays(CarbonImmutable::today());
            $step['since'] = $days === 0 ? __('lifecycle.next.today') : trans_choice('lifecycle.next.since', $days, ['days' => $days]);
        }

        return $step;
    }

    /** @param list<string> $roles */
    private function step(string $key, array $roles, ?string $href, ?string $action, array $replace = []): array
    {
        return ['title' => __('lifecycle.next.'.$key, $replace), 'waiting' => $this->roleNames($roles),
            'href' => $href, 'action' => $href !== null && $action !== null ? __('lifecycle.next.actions.'.$action) : null, 'since' => null];
    }

    /** The next step of the follow-up path as the box's sentence; visit steps lead to the project's visits for those who record visits. */
    private function pathStep(array $step, WebAccount $account, int $city, int $projectId, ?string $toPath): array
    {
        $roles = $step['role'] === null ? ['administrator'] : [$step['role']];
        if (! $step['ask'] && (str_starts_with((string) $step['proof'], 'visit') || str_starts_with((string) $step['proof'], 'me_visit'))
            && ($this->access->check($account, $city, 'visits.manage') || $this->access->check($account, $city, 'me_visits.manage'))) {
            return $this->step('task', $roles, route('visits.hub', ['locale' => app()->getLocale(), 'project' => $projectId]), 'open_visits', ['task' => $step['name']]);
        }

        // Recorded: only the answer to "is it done?" is missing, asked beside this box of whoever may tick the step.
        return $this->step($step['ask'] ? 'confirm' : 'task', $roles, $toPath, 'see_path', ['task' => $step['name']]);
    }

    /** @param list<string> $roles */
    private function roleNames(array $roles): ?string
    {
        $order = array_keys(AccessRoles::ROLES);
        usort($roles, fn ($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true));

        return $roles === [] ? null : implode(app()->getLocale() === 'ar' ? '، ' : ', ', array_map(fn ($r) => __('admin.bundles.'.$r), $roles));
    }
}
