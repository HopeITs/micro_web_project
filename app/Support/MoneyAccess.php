<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\WebAccount;
use App\Services\AccountAccess;

/**
 * Paid, left and overdue amounts, and the instalments behind them (owner decision, 28 December 2026, X17): shown only to accounts that
 * manage finance in the row's city (the administrator and the financial role in the role table; `finance.view` is not enough). The loan
 * amount itself stays with everyone who sees the project. Every list, filter, statistic, question, report and export asks here.
 */
final class MoneyAccess
{
    public const CAPABILITY = 'finance.manage';

    /** @return list<int> the cities where the account (default: the signed-in one) sees paid, left and overdue */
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

    /** Whether the account sees them in any city; when it does not, the fields themselves are left out (Dataset::fields()). */
    public static function any(?WebAccount $account = null): bool
    {
        return self::cities($account) !== [];
    }

    /** SQL that reads $column only on rows of a permitted city and NULL elsewhere (see ContactAccess::sql()). */
    public static function sql(string $column, string $cityColumn, ?WebAccount $account = null): string
    {
        $cities = self::cities($account);

        return $cities === [] ? '(NULL)' : "(CASE WHEN {$cityColumn} IN (".implode(',', $cities).") THEN {$column} END)";
    }
}
