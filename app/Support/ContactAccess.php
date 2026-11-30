<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\WebAccount;
use App\Services\AccountAccess;

/**
 * National and mobile numbers (owner decision, 30 November 2026): shown only to accounts that manage people in the row's city (the
 * administrator and data entry in the role table). Every screen, list, search, export and paper asks here.
 */
final class ContactAccess
{
    public const CAPABILITY = 'people.manage';

    /** @return list<int> the cities where the account (default: the signed-in one) sees the two numbers */
    public static function cities(?WebAccount $account = null): array
    {
        $account ??= auth()->user();

        return $account instanceof WebAccount
            ? app(AccountAccess::class)->cities($account, self::CAPABILITY)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];
    }

    public static function sees(int $city, ?WebAccount $account = null): bool
    {
        return in_array($city, self::cities($account), true);
    }

    /**
     * SQL that reads $column only on rows of a permitted city and NULL elsewhere, so a list, a filter, a sort and a search all
     * behave as if the number were not there.
     */
    public static function sql(string $column, string $cityColumn, ?WebAccount $account = null): string
    {
        $cities = self::cities($account);

        return $cities === [] ? '(NULL)' : "(CASE WHEN {$cityColumn} IN (".implode(',', $cities).") THEN {$column} END)";
    }

    /**
     * Empties the numbers on rows read from the database, unless the account sees them in the row's city.
     *
     * @param  iterable<object>  $rows
     * @param  list<string>  $fields
     */
    public static function hide(iterable $rows, ?WebAccount $account = null, array $fields = ['national_number', 'mobile', 'mobile_2'], string $cityField = 'city_id'): void
    {
        $cities = self::cities($account);
        foreach ($rows as $row) {
            if (! in_array((int) ($row->{$cityField} ?? 0), $cities, true)) {
                foreach ($fields as $field) {
                    if (isset($row->{$field})) {
                        $row->{$field} = null;
                    }
                }
            }
        }
    }
}
