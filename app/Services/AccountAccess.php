<?php

namespace App\Services;

use App\Models\WebAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AccountAccess
{
    public const CAPABILITIES = ['projects.view', 'attachments.download', 'people.view', 'people.manage', 'applications.view', 'applications.manage', 'lifecycle.manage', 'lifecycle.accept', 'assessments.view', 'assessments.manage',
        'finance.view', 'finance.manage', 'executive_files.view', 'executive_files.manage', 'purchasing.view', 'purchasing.manage',
        'special_cases.view', 'special_cases.manage', 'visits.view', 'visits.manage',
        'special_cases.delete', 'visits.delete', 'me_visits.view', 'me_visits.manage', 'me_visits.delete', 'imported.delete',
        'profession_meetings.view', 'profession_meetings.manage', 'profession_meetings.delete',
        'tasks.view', 'tasks.manage', 'tasks.manage_all', 'notifications.view', 'notifications.send', 'accounts.manage',
        // M4.2 (owner decision of 20 Nov 2026): maintaining the lists; held by the administrator and data-entry roles.
        'lookups.manage',
        // M4.20 (owner decision of 23 Nov 2026): adding, replacing and removing the files of the official papers library; administrator and media roles.
        'papers.manage',
        // M4.12 (owner decisions of 21 Nov 2026): who may be chosen as a visitor in a city, and the visitor statistics (administrator only).
        'visits.visitor', 'visits.statistics',
        // Export rules (owner decision of 27 Oct 2026): money exports, every other data export, and the three attachment categories.
        'finance.export', 'reports.export', 'attachments.personal', 'attachments.legal', 'attachments.financial',
        // X9.13 (owner decision of 4 Dec 2026): only the system administrator deletes a project strength assessment.
        'strength.delete',
        // X14 (owner, 14 Dec 2026): inventory tracking, independent of purchasing and finance writes.
        'restored.view', 'restored.manage',
        // X13.4 (plan approved 14 Dec 2026): the lawyer's queue and the logistics queue.
        'legal_queue.manage', 'logistics_queue.manage',
        // X13.5 (plan approved 14 Dec 2026): the project manager keeps the funding tranches.
        'funding.manage',
        // X13.6: complaints — the team enters them, logistics answers, the project manager confirms.
        'complaints.manage', 'complaints.reply', 'complaints.confirm',
        // X15 (owner, 17 Dec 2026): waiving instalments, one project or a whole city; the managers and the financial role.
        'finance.waive'];

    /** The capabilities added by the export rules; roles that already exist receive them through `staff:sync-export-roles`. */
    public const EXPORT_CAPABILITIES = ['finance.export', 'reports.export', 'attachments.personal', 'attachments.legal', 'attachments.financial'];

    /** Capabilities added to roles after accounts were already assigned them; `staff:sync-export-roles` grants them to existing holders. */
    public const ADDED_CAPABILITIES = [...self::EXPORT_CAPABILITIES, 'lookups.manage', 'tasks.manage', 'purchasing.view', 'purchasing.manage', 'visits.visitor', 'visits.statistics', 'papers.manage',
        // X9.13 (owner decision of 4 Dec 2026): the administrators who already hold their role receive the strength deletion.
        'strength.delete', 'restored.view', 'restored.manage',
        // X13.4: the holders of legal and logistics (and the administrators) receive their queue; logistics prints and fills the purchasing papers.
        'legal_queue.manage', 'logistics_queue.manage', 'funding.manage', 'complaints.manage', 'complaints.reply', 'complaints.confirm', 'finance.waive'];

    /** Capabilities taken away from a role (M4.10, owner decision of 21 Nov 2026); `staff:sync-export-roles` revokes them from existing holders unless another role of the account in that city still includes them. */
    public const REMOVED_CAPABILITIES = ['financial' => ['executive_files.manage', 'purchasing.view', 'purchasing.manage', 'visits.visitor', 'visits.statistics'],
        // M4.13 (owner decision 1, 21 Nov 2026): monitoring reads special cases but no longer writes them.
        'monitoring' => ['special_cases.manage']];

    /** Image category (as the desktop's `imagetype.Category` spells it) → the grant that opens it. */
    public const ATTACHMENT_CATEGORIES = ['ثبوتيات شخصية - Personal' => 'attachments.personal', 'أوراق قانونية - Legal' => 'attachments.legal', 'أوراق مالية - Financial' => 'attachments.financial'];

    private const MEMO = 'account-access';

    /** What AccessRoles::roles() remembers within a request; dropped together with the grants. */
    public const ROLES_MEMO = 'account-roles';

    /** What PeopleService::person() remembers within a request; dropped together with the grants and on any write that mentions people. */
    public const PEOPLE_MEMO = 'people-read';

    /** What FollowPath::pathFor() remembers within a request. */
    public const FOLLOW_MEMO = 'follow-path';

    /**
     * The grants of one account, read once per request. A page asks the same questions hundreds of times (menu, desk, lists), which
     * cost seconds on the host. Forgotten by AppServiceProvider on any write to the accounts, grants or cities and at every start or
     * rollback of a transaction, so a check made under a lock reads the database again.
     *
     * @return array{active: bool, cities: array<string, array<int, object>>}
     */
    private function grants(WebAccount $account): array
    {
        $attributes = request()->attributes;
        $memo = $attributes->get(self::MEMO, []);
        $key = (int) $account->getKey();
        if (! isset($memo[$key])) {
            $active = WebAccount::whereKey($account->getKey())->whereNull('disabled_at')->exists();
            $cities = [];
            if ($active) {
                $rows = DB::table('cities as c')->join('account_city_capabilities as g', 'g.city_id', '=', 'c.id')
                    ->where('g.account_id', $account->getKey())->whereNull('g.revoked_at')
                    ->orderBy('c.id')->get(['g.capability', 'c.id', 'c.code', 'c.name_en', 'c.name_ar']);
                foreach ($rows as $row) {
                    $cities[$row->capability][(int) $row->id] = (object) ['id' => $row->id, 'code' => $row->code, 'name_en' => $row->name_en, 'name_ar' => $row->name_ar];
                }
            }
            $memo[$key] = ['active' => $active, 'cities' => $cities];
            $attributes->set(self::MEMO, $memo);
        }

        return $memo[$key];
    }

    /** Drops what this request remembered about grants. */
    public static function forget(): void
    {
        request()->attributes->remove(self::MEMO);
        request()->attributes->remove(self::ROLES_MEMO);
        request()->attributes->remove(self::PEOPLE_MEMO);
        request()->attributes->remove(self::FOLLOW_MEMO);
    }

    public function active(WebAccount $account): bool
    {
        return $this->grants($account)['active'];
    }

    public function cities(WebAccount $account, string $capability = 'projects.view'): Collection
    {
        if (! in_array($capability, self::CAPABILITIES, true)) {
            return collect();
        }

        return collect(array_values($this->grants($account)['cities'][$capability] ?? []));
    }

    /** Cities where the account holds every one of the capabilities. */
    public function citiesWithAll(WebAccount $account, array $capabilities): Collection
    {
        $cities = null;
        foreach ($capabilities as $capability) {
            $held = $this->cities($account, $capability);
            $cities = $cities === null ? $held : $cities->filter(fn ($city) => $held->contains('id', $city->id));
        }

        return ($cities ?? collect())->values();
    }

    public function check(WebAccount $account, int $city, string $capability = 'projects.view'): bool
    {
        return in_array($capability, self::CAPABILITIES, true) && isset($this->grants($account)['cities'][$capability][$city]);
    }
}
