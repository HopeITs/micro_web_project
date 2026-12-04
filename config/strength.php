<?php

/*
 * Project-strength scoring rules (X9). Every weight, threshold and mark lives here;
 * App\Services\Strength\StrengthScoring holds the logic only.
 *
 * Ported from the TypeScript engine src/lib/scoring.ts, source commit f73c917.
 * Bands are listed from the best to the worst and checked in order.
 */
return [
    'rules_version' => '2026-12-04',

    // Amounts are clamped to [0, max_input] (source: floor(MAX_SAFE_INTEGER / 12)).
    'max_input' => 750599937895082,

    // Profession type that scores experience out of experience_max_simple and
    // spreads the remaining marks of the other axes so the total stays out of 100.
    'simple_type' => 'simple',
    'simple_bonus_marks' => 15,

    'experience' => [
        'max_specialized' => 20,
        'max_simple' => 5,
        'specialized' => ['none' => 0, 'less_1' => 5, '1_3' => 10, 'more_3' => 15, 'strong' => 20],
        'simple' => ['none' => 0, 'less_1' => 1, '1_3' => 3, 'more_3' => 4, 'strong' => 5],
    ],

    // Profit margin (net annual profit / annual revenue): [minimum margin, mark]; below all = fallback.
    'financial' => [
        'max' => 4,
        'bands' => [[0.3, 4], [0.2, 3], [0.1, 2]],
        'fallback' => 1,
    ],

    // Revenue / monthly expenses.
    'breakeven' => [
        'max' => 4,
        'no_expenses_mark' => 4,
        'bands' => [['key' => 'safe', 'min' => 1.5, 'mark' => 4], ['key' => 'above', 'min' => 1.2, 'mark' => 3], ['key' => 'touch', 'min' => 1.0, 'mark' => 2]],
        'below_mark' => 0,
    ],

    // Months to recover the setup cost: [maximum months, key, mark]; longer = fallback.
    'payback' => [
        'max' => 4,
        'bands' => [['max_months' => 6, 'key' => 'fast', 'mark' => 4], ['max_months' => 12, 'key' => 'normal', 'mark' => 3], ['max_months' => 24, 'key' => 'normal', 'mark' => 2]],
        'long_mark' => 1,
    ],

    // Monthly net profit in US dollars against the Syrian food basket.
    // Each band: minimum profit, then [mark when profit >= split, mark below split] (split null = single mark).
    'food_basket' => [
        'max' => 8,
        'bands' => [
            ['key' => 'top', 'min' => 300, 'split' => null, 'high' => 8, 'low' => 8],
            ['key' => 'b200', 'min' => 200, 'split' => 250, 'high' => 6, 'low' => 4],
            ['key' => 'b100', 'min' => 100, 'split' => 150, 'high' => 4, 'low' => 2],
            ['key' => 'b0', 'min' => 0, 'split' => 50, 'high' => 2, 'low' => 1], // profit > 0 only
        ],
    ],

    'place' => [
        'max' => 10,
        'fixed' => ['owned' => 10, 'furoogh' => 7, 'loan' => 5],
        'rent_no_revenue_mark' => 2,
        // Rent burden (annual rent / annual revenue): below `low` = low, up to `medium` = medium, else high.
        'rent_low_below' => 0.1,
        'rent_medium_up_to' => 0.25,
        'rent_marks' => ['low' => 10, 'medium' => 6, 'high' => 2],
    ],

    'market' => ['max' => 10, 'marks' => ['none' => 0, 'expectations' => 2, 'potential' => 6, 'actual' => 10]],
    'dedication' => ['max' => 5, 'marks' => ['none' => 0, 'partial' => 3, 'full' => 5]],
    'employment' => ['max' => 5, 'marks' => ['needs_wont' => 0, 'seasonal' => 1, 'one' => 3, 'no_need_or_more' => 5]],
    'marketing' => ['max' => 5, 'marks' => ['none' => 0, 'luck' => 1, 'simple' => 3, 'proven' => 5]],
    'license' => ['max' => 5, 'marks' => ['needs_wont' => 0, 'will_get' => 3, 'have_or_no_need' => 5]],
    'competition' => ['max' => 10, 'marks' => ['saturated' => 0, 'high' => 3, 'medium' => 6, 'low' => 10]],

    // Debt repayment time (debt / net annual profit, in years): [maximum years, key, mark].
    'debt' => [
        'max' => 10,
        'no_need_mark' => 10,
        'bands' => [['max_years' => 1, 'key' => 'one', 'mark' => 8], ['max_years' => 2, 'key' => 'two', 'mark' => 6], ['max_years' => 3, 'key' => 'three', 'mark' => 4], ['max_years' => 5, 'key' => 'long', 'mark' => 2]],
        'huge_mark' => 0,
        // Debt above this share of the setup cost lowers a mark above `floor` by `penalty` (never below floor).
        'capital_ratio_limit' => 0.7,
        'capital_penalty' => 2,
        'capital_floor' => 2,
        'capital_ratio_without_setup' => 1,
    ],

    // Status by the normalized total: [minimum, status]; below all = fallback.
    'status' => [
        'bands' => [[80, 'excellent'], [60, 'good'], [40, 'fair']],
        'fallback' => 'weak',
    ],

    // Danger (reject) conditions.
    'reject' => [
        'payback_months' => 60,
        'debt_to_profit' => 7,
    ],

    // Recommendation triggers.
    'recommend' => [
        'rent_burden_limit' => 0.25,
        'payback_months' => 36,
        'breakeven_ratio' => 1.2,
        'safety_margin' => 1.2,
    ],

    // Display format of each message parameter (render()): locale = en-US grouping up to 3 decimals,
    // fixed:N = fixed N decimals (JS toFixed), plain = as is.
    'formats' => [
        'amount' => 'locale',
        'expenses' => 'locale',
        'target' => 'locale',
        'pct1' => 'fixed:1',
        'pct0' => 'fixed:0',
        'ratio' => 'fixed:2',
        'months1' => 'fixed:1',
        'months0' => 'fixed:0',
        'years1' => 'fixed:1',
        'profit1' => 'fixed:1',
    ],
];
