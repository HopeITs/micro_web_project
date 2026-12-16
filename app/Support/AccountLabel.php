<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How a person is named on screens and papers (X13.4, v1.16): the Arabic name typed on the account page when the page is Arabic,
 * otherwise (or when none was typed) the user name. Used wherever a volunteer's name is shown or printed.
 */
final class AccountLabel
{
    public static function of(?string $username, ?string $displayNameAr): string
    {
        return app()->isLocale('ar') && trim((string) $displayNameAr) !== '' ? trim((string) $displayNameAr) : (string) $username;
    }

    /** id => label for the given account ids, in label order. */
    public static function map(iterable $ids): Collection
    {
        return DB::table('web_accounts')->whereIn('id', collect($ids)->filter()->unique()->values()->all())->get(['id', 'username', 'display_name_ar'])
            ->mapWithKeys(fn ($a) => [(int) $a->id => self::of($a->username, $a->display_name_ar)])->sort(SORT_NATURAL | SORT_FLAG_CASE);
    }
}
