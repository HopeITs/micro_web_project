<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\WebAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Named bundles of the per-city capabilities (docs/planning/phase-5/staff-model-proposal.md). A role is assigned to an account in one city
 * by an administrator: its capabilities are granted (each stays individually audited and revocable) and the assignment is recorded in
 * `account_city_roles`, which is what routes notices to people (the financial role receives payment notices, and so on).
 */
final class AccessRoles
{
    private const READ = ['projects.view', 'people.view', 'applications.view'];

    private const TASKS = ['tasks.view', 'tasks.manage', 'notifications.view'];

    public const ROLES = [
        // Every capability. Some are the administrator's alone, e.g. `strength.delete` (X9.13, owner decision of 4 Dec 2026: only the system administrator deletes a strength assessment).
        'administrator' => AccountAccess::CAPABILITIES,
        // Reads, writes and deletes the records around an application: people, applications, assessments, visits and special cases.
        'data-entry' => [
            'projects.view', 'people.view', 'people.manage', 'applications.view', 'applications.manage', 'attachments.download', 'assessments.view', 'assessments.manage',
            'special_cases.view', 'special_cases.manage', 'special_cases.delete', 'visits.view', 'visits.manage', 'visits.delete',
            'me_visits.view', 'me_visits.manage', 'me_visits.delete', 'profession_meetings.view', 'profession_meetings.manage', 'profession_meetings.delete',
            // tasks.manage (owner decision, 21 Nov 2026): data entry may be made responsible for study tasks and tick them.
            'tasks.view', 'tasks.manage', 'notifications.view', 'reports.export', 'attachments.personal', 'attachments.legal', 'lookups.manage',
            // M4.10 (owner decision, 21 Nov 2026): purchasing is the administrator's, data entry's and legal's, as in the desktop.
            'purchasing.view', 'purchasing.manage', 'restored.view', 'restored.manage', 'complaints.manage',
        ],
        // The desktop's Financial role and its cashier duty are one role in the web (owner decision, 27 Oct 2026).
        'financial' => [
            ...self::READ, 'attachments.download', 'attachments.financial', 'finance.view', 'finance.manage', 'finance.waive', 'finance.export', 'executive_files.view',
            'reports.export', 'restored.view', 'restored.manage', ...self::TASKS,
        ],
        'legal' => [...self::READ, 'attachments.download', 'attachments.legal', 'finance.view', 'executive_files.view', 'executive_files.manage', 'purchasing.view', 'purchasing.manage', ...self::TASKS, 'legal_queue.manage'],
        'logistics' => [...self::READ, 'restored.view', 'restored.manage', 'reports.export', ...self::TASKS, 'logistics_queue.manage', 'purchasing.view', 'purchasing.manage', 'complaints.manage', 'complaints.reply'],
        'media' => [...self::READ, ...self::TASKS, 'papers.manage'],
        'guest' => self::READ,
        // X13 (owner, 16 Dec 2026): sees everything in a city and pulls any report or search, changes nothing. Assigned in every city to the general viewers.
        // No `people.manage`, so the national number and mobile stay hidden from it (rule of 30 Nov 2026).
        'national_viewer' => [
            'projects.view', 'attachments.download', 'people.view', 'applications.view', 'assessments.view', 'finance.view', 'executive_files.view', 'purchasing.view', 'special_cases.view',
            'visits.view', 'me_visits.view', 'profession_meetings.view', 'tasks.view', 'notifications.view', 'restored.view', 'reports.export', 'finance.export', 'visits.statistics',
            'attachments.personal', 'attachments.legal', 'attachments.financial',
        ],
        // Duties the desktop kept as flags on a user (IsME, IsCommunication); IsCashier maps to the financial role.
        'monitoring' => [
            'projects.view', 'applications.view', 'visits.view', 'visits.manage', 'me_visits.view', 'me_visits.manage', 'special_cases.view',
            'profession_meetings.view', 'profession_meetings.manage', 'reports.export', ...self::TASKS,
            // M4.12: the monitoring duty is chosen as a visitor (owner decision 1, 21 Nov 2026).
            'visits.visitor', 'complaints.manage',
            // M4.13 (owner decision 1, 21 Nov 2026): monitoring reads special cases; writing is the administrator's and data entry's, as on the desktop.
        ],
        // May read, never export.
        'communication' => ['projects.view', 'applications.view', ...self::TASKS],
    ];

    /** Which roles receive each kind of generated notice in a city. */
    public const RECIPIENTS = [
        'payment' => ['financial'],
        'communication' => ['communication'],
        'executive_file' => ['legal'],
        // X13.6: a new complaint goes to the city's logistics, M&E and managers.
        'complaint' => ['logistics', 'monitoring', 'administrator'],
        // Every role except Guest (the desktop excluded Guest and Out of Service users from state notices).
        'state' => ['administrator', 'data-entry', 'financial', 'legal', 'media', 'monitoring', 'communication'],
        'message' => ['administrator', 'data-entry', 'financial', 'legal', 'media', 'guest', 'monitoring', 'communication'],
    ];

    public function __construct(private AccountProvisioner $provisioner) {}

    /** @return list<string> */
    public static function capabilities(string $role): array
    {
        return self::ROLES[$role] ?? throw new InvalidArgumentException('Unknown role.');
    }

    /** Grants every capability of the role in one city and records the assignment; an already active assignment is refreshed, never duplicated. */
    public function assign(WebAccount $account, int $city, string $role, string $decision, ?int $actor = null): void
    {
        $capabilities = self::capabilities($role);
        DB::transaction(function () use ($account, $city, $role, $decision, $actor, $capabilities) {
            foreach ($capabilities as $capability) {
                $this->provisioner->grant($account, $city, $capability, $decision, $actor);
            }
            $time = now('UTC')->format('Y-m-d H:i:s.u');
            $row = DB::table('account_city_roles')->where('account_id', $account->id)->where('city_id', $city)->where('role', $role)->lockForUpdate()->first();
            if ($row === null) {
                DB::table('account_city_roles')->insert(['account_id' => $account->id, 'city_id' => $city, 'role' => $role, 'decision_locator' => $decision, 'assigned_at' => $time, 'revoked_at' => null]);
            } else {
                DB::table('account_city_roles')->where('id', $row->id)->update(['decision_locator' => $decision, 'assigned_at' => $time, 'revoked_at' => null]);
            }
        });
    }

    /** Ends the assignment and revokes the capabilities that no other active role of the account in that city still includes. */
    public function revoke(WebAccount $account, int $city, string $role, string $decision, ?int $actor = null): int
    {
        self::capabilities($role);

        return DB::transaction(function () use ($account, $city, $role, $decision, $actor) {
            $row = DB::table('account_city_roles')->where('account_id', $account->id)->where('city_id', $city)->where('role', $role)->whereNull('revoked_at')->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('The role is not assigned.');
            }
            DB::table('account_city_roles')->where('id', $row->id)->update(['revoked_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
            $kept = [];
            foreach ($this->roles($account, $city) as $other) {
                $kept = array_merge($kept, self::capabilities($other));
            }
            $active = DB::table('account_city_capabilities')->where('account_id', $account->id)->where('city_id', $city)->whereNull('revoked_at')->pluck('capability')->all();
            $revoke = array_values(array_diff(array_intersect(self::capabilities($role), $active), $kept));
            foreach ($revoke as $capability) {
                $this->provisioner->revoke($account, $city, $capability, $decision, $actor);
            }

            return count($revoke);
        });
    }

    /**
     * The account's active roles in the city, read once per request (a notice list asked this once per city and notice kind);
     * AccountAccess::forget() drops the memory when roles, grants or transactions change.
     *
     * @return list<string>
     */
    public function roles(WebAccount $account, int $city): array
    {
        $memo = request()->attributes->get(AccountAccess::ROLES_MEMO, []);
        if (! isset($memo[$account->id])) {
            // All the account's cities in one read.
            $memo[$account->id] = DB::table('account_city_roles')->where('account_id', $account->id)->whereNull('revoked_at')->orderBy('role')->get(['city_id', 'role'])
                ->groupBy('city_id')->map(fn ($rows) => $rows->pluck('role')->all())->all();
            request()->attributes->set(AccountAccess::ROLES_MEMO, $memo);
        }

        return $memo[$account->id][$city] ?? [];
    }

    /**
     * Enabled accounts holding any of the roles in the city, one entry per account.
     *
     * @param  list<string>  $roles
     * @return Collection<int, int> account ids
     */
    public function holders(int $city, array $roles): Collection
    {
        return DB::table('account_city_roles as r')->join('web_accounts as a', 'a.id', '=', 'r.account_id')
            ->where('r.city_id', $city)->whereIn('r.role', $roles)->whereNull('r.revoked_at')->whereNull('a.disabled_at')
            ->orderBy('a.id')->pluck('a.id')->map(fn ($id) => (int) $id)->unique()->values();
    }
}
