<?php

declare(strict_types=1);

namespace App\Services\FollowUp;

use App\Models\WebAccount;
use App\Services\AccessRoles;
use App\Services\AccountAccess;
use App\Services\Agenda\ActivityProof;
use App\Services\Attachments\AttachmentService;
use App\Services\Lifecycle\LifecycleService;
use App\Services\Website\StoryService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;

/**
 * "My steps" (X17.1.5, owner 28 Dec 2026): which followed files wait for this account, for the project follow-up page, "Today" and the
 * sidebar. It only sorts the files FollowBoard::files() gives; what an account may do is still decided by FollowPath and AccountAccess.
 * Grants and roles are read once per request there, so asking about many files costs no query per file.
 */
final class MySteps
{
    /** Who carries out a step that has no role of its own: whoever may write its record. */
    private const WRITERS = ['notified' => 'assessments.manage', 'price_quote' => 'purchasing.manage', 'equipment_receipt' => 'purchasing.manage'];

    /** Read from the website: they wait for nobody here. */
    private const WEBSITE = ['website_english', 'website_published'];

    private const CACHE_SECONDS = 1800;

    public function __construct(private FollowBoard $board, private FollowPath $path, private AccountAccess $access, private AccessRoles $roles) {}

    /** Whether the account may carry out any step in any city (a viewer may not, so it has no "my steps"). */
    public function canAct(WebAccount $account): bool
    {
        $cities = $this->board->cities($account)->pluck('id');

        return $cities->contains(fn ($id) => $this->access->check($account, (int) $id, 'tasks.manage') || $this->access->check($account, (int) $id, 'tasks.manage_all')
            || $this->path->canAssign($account, (int) $id));
    }

    /** Whether the step the file stands at waits for this account. @param array<string, mixed> $row one row of FollowBoard::files() */
    public function isMine(WebAccount $account, array $row): bool
    {
        $step = $row['at'];
        $city = $row['city_id'];
        if ($step['status'] !== 'open' || in_array($step['proof'], self::WEBSITE, true)) {
            return false;
        }
        $hasRole = $step['role'] !== null && in_array($step['role'], $this->roles->roles($account, $city), true);
        if (in_array($step['proof'], FollowPath::SET_ELSEWHERE, true)) {
            // Choosing the volunteer and changing the state need the same right.
            return $hasRole && $this->path->canAssign($account, $city);
        }
        if (! $this->path->canTick($account, $row['project'], (object) $step)) {
            return false;
        }

        return $hasRole || $row['responsible_id'] === (int) $account->id
            || ($step['role'] === null && isset(self::WRITERS[$step['proof']]) && $this->access->check($account, $city, self::WRITERS[$step['proof']]));
    }

    /**
     * The files whose step waits for the account: rejected files whose applicant must still be told first, then the longest waiting.
     *
     * @param  ?list<array<string, mixed>>  $files  rows of FollowBoard::files(), or null to read every followed file
     * @return list<array<string, mixed>>
     */
    public function rows(WebAccount $account, ?array $files = null): array
    {
        return FollowBoard::ordered(array_values(array_filter($files ?? $this->board->files($account, []), fn (array $row) => $this->isMine($account, $row))));
    }

    /**
     * The rows by the step they wait at: "told of the decision" first, then the step with the longest wait.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{id: int, name: string, phase: string, role: ?string, rows: list<array<string, mixed>>, longest: ?int}>
     */
    public function groups(array $rows): array
    {
        $out = [];
        $told = [];
        foreach ($rows as $row) {
            $step = $row['at'];
            $out[$step['id']] ??= ['id' => $step['id'], 'name' => $step['name'], 'phase' => $step['phase'], 'role' => $step['role'], 'rows' => [], 'longest' => null];
            $out[$step['id']]['rows'][] = $row;
            $out[$step['id']]['longest'] = self::longest([['days' => $out[$step['id']]['longest']], $row]);
            $told[$step['id']] = $step['proof'] === 'notified';
        }
        uasort($out, fn ($a, $b) => [$told[$b['id']], $b['longest'] ?? -1, $a['id']] <=> [$told[$a['id']], $a['longest'] ?? -1, $b['id']]);

        return array_values($out);
    }

    /** The longest wait of the rows in days, or null when none has a date. @param list<array<string, mixed>> $rows */
    public static function longest(array $rows): ?int
    {
        $days = array_filter(array_column($rows, 'days'), 'is_int');

        return $days === [] ? null : max($days);
    }

    /** What the account does about the row's step. @return array{key: string, label: string} */
    public function action(WebAccount $account, array $row): array
    {
        $step = $row['at'];
        $key = match (true) {
            $step['proof'] === 'responsible' => 'choose',
            $step['proof'] === 'decision' => 'decide',
            $step['ask'] => 'confirm',
            $step['record'] === 'partial' => 'complete',
            $step['proof'] === 'manual' => 'tick',
            default => 'fill',
        };

        return ['key' => $key, 'label' => __('follow.board.act.'.$key)];
    }

    /**
     * The same act named by its work, for a button that stands without its step ("Record the handover"). A step this account cannot
     * carry out, or that is read from the website, only opens the file.
     */
    public function work(WebAccount $account, array $row): string
    {
        $step = $row['at'];
        $can = in_array($step['proof'], FollowPath::SET_ELSEWHERE, true) ? $this->path->canAssign($account, $row['city_id'])
            : ! in_array($step['proof'], self::WEBSITE, true) && $this->path->canTick($account, $row['project'], (object) $step);
        if (! $can) {
            return __('desk.do.open');
        }
        $action = $this->action($account, $row);

        return $action['key'] === 'fill' && Lang::has('desk.work.'.$step['proof']) ? __('desk.work.'.$step['proof']) : $action['label'];
    }

    /**
     * The files of a view of the page (and of its Excel file): `mine`, or a tab of FollowBoard, and only those standing at `$step` when given.
     *
     * @param  list<array<string, mixed>>  $files
     * @return list<array<string, mixed>>
     */
    public function view(WebAccount $account, array $files, string $tab, ?int $step = null): array
    {
        if ($tab === 'mine') {
            return $this->rows($account, $files);
        }
        $rows = $this->board->inTab($files, $tab);

        return $step === null ? $rows : array_values(array_filter($rows, fn (array $row) => $row['at']['id'] === $step));
    }

    // ---------------------------------------------------------------- the project page

    /**
     * The phases of one project with the signs of its steps (FollowBoard::cells), counted as on the follow-up page. `now`: the project
     * stands here; `later`: every step waits for the acceptance.
     *
     * @return array<string, array{cells: array<int, array<string, mixed>>, done: int, total: int, now: bool, later: bool}>
     */
    public function phases(WebAccount $account, object $project, array $path): array
    {
        $at = FollowPath::standsAt($path);
        $now = $at['phase'] ?? ($path['state'] === LifecycleService::ON_HOLD ? 'study' : null);
        $row = ['project' => $project, 'city_id' => (int) $project->city_id, 'steps' => $path['steps'], 'at' => $at ?? ['id' => null]];
        $out = [];
        foreach (FollowBoard::PHASES as $phase) {
            $cells = array_column($this->board->cells($account, $row, $phase), null, 'id');
            $count = array_count_values(array_column($cells, 'mark'));
            $total = count($cells) - ($count['skip'] ?? 0);
            $out[$phase] = ['cells' => $cells, 'done' => $count['done'] ?? 0, 'total' => $total, 'now' => $phase === $now, 'later' => $total > 0 && ($count['later'] ?? 0) === $total];
        }

        return $out;
    }

    /** The phase whose steps show first: where the project stands, else the last one that applies. */
    public static function shown(array $phases): string
    {
        $applies = array_keys(array_filter($phases, fn (array $p) => $p['total'] > 0 && ! $p['later']));

        return array_key_first(array_filter($phases, fn (array $p) => $p['now'])) ?? end($applies) ?: 'study';
    }

    /**
     * Where a step of the project page leads: to its work for an account that may carry it out now (`do`; without `href` the step is
     * pressed on the page: its window, or a tick), else to the place of its record for an account that may open it, else nowhere. The
     * project page itself needs `applications.view`.
     *
     * @return ?array{do: bool, href: ?string}
     */
    public function target(WebAccount $account, object $project, array $step, ?string $state): ?array
    {
        $city = (int) $project->city_id;
        $proof = (string) $step['proof'];
        $open = $step['applies'] === 'yes' && $step['status'] === 'open';
        if (in_array($proof, FollowPath::SET_ELSEWHERE, true)) {
            $can = $this->path->canAssign($account, $city);

            return $proof === 'decision' ? ['do' => $open && $can, 'href' => '#lifecycle'] : ($can ? ['do' => $open, 'href' => '#follow-path'] : null);
        }
        $do = $open && ! in_array($proof, self::WEBSITE, true) && $this->path->canTick($account, $project, (object) $step);
        if ($do && ($step['ask'] || $proof === 'manual' || in_array($proof, ActivityProof::INLINE, true))) {
            return ['do' => true, 'href' => null];
        }
        $href = $this->recordPage($account, $project, $proof, $state);

        return $href === null ? null : ['do' => $do, 'href' => $href];
    }

    /** The page (or the tab of the project page) that holds the record of a step, when the account may open it: the rules of ProjectWorkspace. */
    private function recordPage(WebAccount $account, object $project, string $proof, ?string $state): ?string
    {
        $city = (int) $project->city_id;
        $may = fn (string $capability) => $this->access->check($account, $city, $capability);
        $opens = match (true) {
            in_array($proof, ActivityProof::INLINE, true), $proof === 'checklist_print' => $may('assessments.view'),
            in_array($proof, ['price_quote', 'equipment_receipt'], true) => $may('purchasing.view'),
            in_array($proof, ['contract', 'disbursement'], true) => $may('finance.view'),
            str_starts_with($proof, 'attachment_') => app(AttachmentService::class)->canSee($account, $city),
            str_starts_with($proof, 'website_') => app(StoryService::class)->offered($account, (int) $project->id, $city, $state),
            default => $proof !== 'manual' && ($may('visits.view') || $may('me_visits.view')),
        };
        $link = $opens ? app(ActivityProof::class)->link($proof, (int) $project->id) : null;

        // Attachments and the story are tabs of this page.
        return $link !== null && str_contains($link, '#') ? strstr($link, '#') : $link;
    }

    // ---------------------------------------------------------------- the number beside the menu item

    /** The last known number of the account's steps, or null: nothing is computed here. */
    public function cachedCount(WebAccount $account): ?int
    {
        $count = Cache::get(self::key((int) $account->id));

        return $count === null ? null : (int) $count;
    }

    public function remember(WebAccount $account, int $count): void
    {
        Cache::put(self::key((int) $account->id), $count, self::CACHE_SECONDS);
    }

    /** The account changed a step or a volunteer: its number is no longer known. */
    public static function forget(int $accountId): void
    {
        Cache::forget(self::key($accountId));
    }

    private static function key(int $accountId): string
    {
        return 'follow.my-steps.'.$accountId;
    }
}
