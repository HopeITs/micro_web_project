<?php

namespace App\Support\Datasets;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Reports\Search\SearchModes;

/** The datasets the workspace and the report builder offer, by key. A dataset is offered only where the account may read it. */
final class DatasetRegistry
{
    /** The main sources (also the ones the "ask in words" assistant reads). @var array<string, class-string<Dataset>> */
    public const DATASETS = [
        'projects' => ProjectsDataset::class,
        'people' => PeopleDataset::class,
        'installments' => InstallmentsDataset::class,
        // X4 W2: every family member with their household (the source of "all families").
        'family_members' => FamilyMembersDataset::class,
    ];

    /**
     * X4 W2b part 2: the desktop's search types as further sources, keyed `search_<type>`: search type => its dataset class
     * (DetailRowsDataset serves the twelve detail tables).
     *
     * @var array<string, class-string<SearchTypeDataset>>
     */
    public const SEARCH_TYPES = [
        'applications' => ApplicationsSearchDataset::class,
        'family' => FamilySearchDataset::class,
        'educations' => EducationsSearchDataset::class,
        'attachments' => AttachmentsSearchDataset::class,
        'checklists' => ChecklistsSearchDataset::class,
        'loans' => LoansSearchDataset::class,
        'me-visits' => MeVisitsSearchDataset::class,
        'meetings' => MeetingsSearchDataset::class,
        'visit-dates' => VisitDatesSearchDataset::class,
        'special-cases' => SpecialCasesSearchDataset::class,
        // X7 T12d: not a desktop search type (no SearchMode); listed after them, under "Visits and field".
        'kobo' => KoboSearchDataset::class,
        // X9.5: the project strength assessments (not a desktop search type), under "Project files and details".
        'strength' => StrengthSearchDataset::class,
    ];

    /**
     * Search types a main source now covers (owner, Dec 2026: "shorter sources list, remove the repeats"): no longer offered in the source
     * lists, but still read by key, so an old address, a saved view or a saved report that names one keeps opening. Key => the main source
     * that holds the same data (the page points to it).
     *
     * @var array<string, string>
     */
    public const UNLISTED = ['search_applications' => 'projects', 'search_family' => 'family_members'];

    /** Sources that live in their own section now («القروض والأقساط»): the data page no longer lists them; they still open by key. */
    public const MOVED = ['search_loans'];

    /** Whether the source lists offer the key (UNLISTED ones only open by key). */
    public static function listed(string $key): bool
    {
        return ! isset(self::UNLISTED[$key]);
    }

    /** @return list<string> every key, main sources first */
    public static function keys(): array
    {
        // the Search page's order
        $types = array_values(array_filter(SearchModes::keys(), fn ($t) => isset(self::SEARCH_TYPES[$t]) || isset(DetailRowsDataset::MODELS[$t])));

        // sources that are not desktop search types follow them
        $types = [...$types, ...array_keys(array_diff_key(self::SEARCH_TYPES, array_flip(SearchModes::keys())))];

        return [...array_keys(self::DATASETS), ...array_map(fn ($t) => 'search_'.str_replace('-', '_', $t), $types)];
    }

    public static function find(string $key): ?Dataset
    {
        if (isset(self::DATASETS[$key])) {
            return new (self::DATASETS[$key]);
        }
        if (! str_starts_with($key, 'search_')) {
            return null;
        }
        $type = str_replace('_', '-', substr($key, 7));
        if (isset(self::SEARCH_TYPES[$type])) {
            return new (self::SEARCH_TYPES[$type]);
        }

        return isset(DetailRowsDataset::MODELS[$type]) ? new DetailRowsDataset($type) : null;
    }

    /** @return array<string, Dataset> the datasets the account holds the view capabilities of in at least one city */
    public static function readableBy(WebAccount $account): array
    {
        $access = app(AccountAccess::class);
        $out = [];
        foreach (self::keys() as $key) {
            $dataset = self::find($key);
            if ($access->citiesWithAll($account, $dataset->viewCapabilities())->isNotEmpty()) {
                $out[$key] = $dataset;
            }
        }

        return $out;
    }
}
