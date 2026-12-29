<?php

declare(strict_types=1);

namespace App\Services\Lifecycle;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\Applications\ApplicationService;
use App\Services\FollowUp\FollowPath;
use App\Services\FollowUp\MySteps;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The "next step" card of a project (UX F2, docs/planning/ux-borrowed-features-2026-11.md; X17.5): what has to happen next, computed from
 * the current state and the follow-up path, whom it waits on and since when. Owner decision (21 Nov 2026): the card names the role only,
 * never people. The button names the work and is given only to an account that may do it.
 */
final class NextStep
{
    public function __construct(private AccountAccess $access, private ApplicationService $applications, private FollowPath $follow, private MySteps $my) {}

    /**
     * `title` is the step in a few words and `lead` the sentence under it. `action` is null for an account that may not do the work; without
     * `href` the button presses the step of the path (`step`) on the page.
     *
     * @return ?array{title: string, lead: ?string, waiting: ?string, href: ?string, action: ?string, since: ?string, step: ?array<string, mixed>}
     */
    public function for(WebAccount $account, object $project, ?object $current): ?array
    {
        $state = $current?->state_en;
        $city = (int) $project->city_id;
        $locale = app()->getLocale();
        $id = (int) $project->id;
        // The follow-up path decides what comes next in the study and after it (the old task board is no longer read here).
        $path = $this->follow->canView($account, $city) ? $this->follow->pathFor($project) : null;
        $open = $path['next'] ?? null;
        $toState = $this->access->check($account, $city, 'lifecycle.manage') ? '#lifecycle' : null;
        $toFinance = $this->access->check($account, $city, 'finance.view') && $this->access->check($account, $city, 'finance.manage')
            ? route('finance.show', ['locale' => $locale, 'project' => $id]) : null;

        $step = match ($state) {
            LifecycleService::ON_HOLD => $this->step('complete_full', ['data-entry'],
                $this->applications->canWrite($account, $city) ? route('applications.edit', ['locale' => $locale, 'project' => $id]) : null, __('lifecycle.next.actions.open_form')),
            LifecycleService::WAITING, LifecycleService::UNDER_REVIEW => match (true) {
                ! StageChecklist::hasChecklist($id) => $this->step('checklist', ['data-entry'],
                    $this->access->check($account, $city, 'assessments.view') && $this->access->check($account, $city, 'assessments.manage')
                        ? route('checklists.show', ['locale' => $locale, 'project' => $id]) : null, __('lifecycle.next.actions.open_checklist')),
                $open !== null && $open['proof'] !== 'decision' => $this->pathStep($account, $project, $path, $open),
                default => $this->step('decide', ['administrator'], $toState, __('desk.do.decide')),
            },
            LifecycleService::DELAYED => $this->step('delayed', ['administrator'], $toState, __('lifecycle.next.actions.change_state')),
            LifecycleService::ACCEPTED => DB::table('loans')->where('project_id', $id)->whereNull('deleted_at')->exists()
                ? ($open !== null ? $this->pathStep($account, $project, $path, $open) : null)
                : $this->step('loan', ['financial'], $toFinance, __('desk.do.loan')),
            LifecycleService::FINANCED => $open !== null ? $this->pathStep($account, $project, $path, $open) : $this->step('instalments', ['financial'], $toFinance, __('desk.do.payment')),
            // A rejected file waits until its applicant is told, as on the follow-up page.
            LifecycleService::REJECTED => $path !== null && FollowPath::awaitsMessage($path) ? $this->pathStep($account, $project, $path, FollowPath::standsAt($path)) : null,
            default => null,
        };
        if ($step === null) {
            return null;
        }
        // A step of the path waits since the last done step, everything else since the state changed.
        $since = $step['step'] === null ? $current?->changed_on : FollowPath::since($path);
        if ($since) {
            $days = (int) CarbonImmutable::parse($since)->startOfDay()->diffInDays(CarbonImmutable::today());
            $step['since'] = $days === 0 ? __('lifecycle.next.today') : trans_choice('lifecycle.next.since', $days, ['days' => $days]);
        }

        return $step;
    }

    /** @param list<string> $roles */
    private function step(string $key, array $roles, ?string $href, string $action): array
    {
        return ['title' => __('project_file.next.'.$key), 'lead' => __('lifecycle.next.'.$key), 'waiting' => $this->roleNames($roles),
            'href' => $href, 'action' => $href === null ? null : $action, 'since' => null, 'step' => null];
    }

    /** A step of the follow-up path: its button opens the work itself, with the words of the follow-up page. */
    private function pathStep(WebAccount $account, object $project, array $path, array $step): array
    {
        $target = $this->my->target($account, $project, $step, $path['state']);
        $does = $target['do'] ?? false;

        return ['title' => $step['name'], 'lead' => $step['hint'], 'waiting' => $this->roleNames($step['role'] === null ? ['administrator'] : [$step['role']]),
            'href' => $does ? $target['href'] : null, 'since' => null, 'step' => $step,
            'action' => $does ? $this->my->work($account, ['at' => $step, 'city_id' => (int) $project->city_id, 'project' => $project]) : null];
    }

    /** @param list<string> $roles */
    private function roleNames(array $roles): ?string
    {
        $order = array_keys(AccessRoles::ROLES);
        usort($roles, fn ($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true));

        return $roles === [] ? null : implode(app()->getLocale() === 'ar' ? '، ' : ', ', array_map(fn ($r) => __('admin.bundles.'.$r), $roles));
    }
}
