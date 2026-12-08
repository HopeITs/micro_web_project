<?php

declare(strict_types=1);

namespace App\Services\Strength;

use InvalidArgumentException;

/**
 * Project-strength scoring: a pure port of the TypeScript engine (source commit f73c917).
 * No database access. All weights and thresholds are in config/strength.php; texts in lang/{ar,en}/strength.php.
 *
 * Messages are ['key' => lang key under "strength.", 'params' => [...]]. A parameter may itself be a message
 * (nested) or null (renders as empty). render() turns a message into text.
 */
final class StrengthScoring
{
    /**
     * @param  array<string, mixed>  $answers
     * @return array{total: float, status: string, axes: list<array<string, mixed>>, financials: array<string, float|null>, reject_reasons: list<array<string, mixed>>, recommendations: list<array<string, mixed>>}
     */
    public static function compute(array $answers): array
    {
        $c = config('strength');
        $currency = strtoupper(trim((string) ($answers['currency'] ?? 'USD'))) ?: 'USD';
        $rate = $answers['exchange_rate'] ?? null;
        if ($currency !== 'USD' && (! is_numeric($rate) || (float) $rate <= 0)) {
            throw new InvalidArgumentException('exchange_rate (units per US dollar) is required for a non-USD currency.');
        }
        $toUsd = $currency === 'USD' ? 1.0 : 1 / (float) $rate;

        $enum = fn (string $k): string => (string) ($answers[$k] ?? '');
        $profession = $enum('profession_type');
        $experience = $enum('experience');
        $marketDemand = $enum('market_demand');
        $placeStatus = $enum('place_status');
        $dedication = $enum('dedication');
        $employment = $enum('employment');
        $marketing = $enum('marketing');
        $license = $enum('license');
        $competition = $enum('competition');
        $debt = $enum('debt');

        $isEmptyForm = true;
        foreach ([$profession, $experience, $marketDemand, $placeStatus, $dedication, $employment, $marketing, $license, $competition, $debt] as $v) {
            if ($v !== '') {
                $isEmptyForm = false;
            }
        }
        foreach (['annual_rent', 'setup_cost', 'monthly_operating', 'monthly_salaries', 'monthly_revenue', 'debt_amount'] as $k) {
            if (self::number($answers[$k] ?? null) !== null) {
                $isEmptyForm = false;
            }
        }

        $max = (float) $c['max_input'];
        $N = fn (string $k): float => min($max, max(0.0, self::number($answers[$k] ?? null) ?? 0.0));
        $monthlyRevenue = $N('monthly_revenue');
        $annualRent = $N('annual_rent');
        $setupCost = $N('setup_cost');
        $monthlyOperating = $N('monthly_operating');
        $monthlySalaries = $N('monthly_salaries');
        $debtAmount = $N('debt_amount');

        $annualRevenue = $monthlyRevenue * 12;
        $monthlyExpenses = $annualRent / 12 + $monthlyOperating + $monthlySalaries;
        $annualExpenses = $monthlyExpenses * 12;
        $netAnnualProfit = $annualRevenue - $annualExpenses;
        $monthlyNetProfit = $netAnnualProfit / 12;
        $profitMargin = $annualRevenue > 0 ? $netAnnualProfit / $annualRevenue : 0.0;
        $rentBurden = $annualRevenue > 0 ? $annualRent / $annualRevenue : 0.0;
        $breakEvenMonthly = $monthlyExpenses;
        $breakEvenRatio = $breakEvenMonthly > 0 ? $monthlyRevenue / $breakEvenMonthly : ($monthlyRevenue > 0 ? INF : 0.0);
        $paybackMonths = $monthlyNetProfit > 0 ? $setupCost / $monthlyNetProfit : INF;
        $debtToProfit = $netAnnualProfit > 0 && $debtAmount > 0 ? $debtAmount / $netAnnualProfit : 0.0;

        $isSimple = $profession === $c['simple_type'];
        $axes = [];
        $m = fn (string $key, array $params = []): array => ['key' => $key, 'params' => $params];
        $cur = ['cur' => $currency];

        // 1. Experience
        $expCfg = $c['experience'];
        $expMarks = $isSimple ? $expCfg['simple'] : $expCfg['specialized'];
        $axes[] = [
            'key' => 'experience',
            'score' => (float) ($expMarks[$experience] ?? 0),
            'max' => (float) ($isSimple ? $expCfg['max_simple'] : $expCfg['max_specialized']),
            'reason' => $m('reasons.experience', [
                'kind' => $m($isSimple ? 'options.profession.simple' : 'options.profession.specialized'),
                'level' => $m(isset($expCfg['specialized'][$experience]) ? "options.experience.$experience" : 'options.unspecified'),
            ]),
        ];

        // 2. Financial feasibility (profit margin)
        $fc = $c['financial'];
        if ($annualRevenue <= 0) {
            $score = 0;
            $reason = $m('reasons.financial.no_revenue');
        } elseif ($netAnnualProfit <= 0) {
            $score = 0;
            $reason = $m('reasons.financial.loss', ['amount' => $netAnnualProfit] + $cur);
        } else {
            $score = $fc['fallback'];
            foreach ($fc['bands'] as [$min, $mark]) {
                if ($profitMargin >= $min) {
                    $score = $mark;
                    break;
                }
            }
            $reason = $m('reasons.financial.margin', ['pct1' => $profitMargin * 100, 'amount' => $netAnnualProfit] + $cur);
        }
        $axes[] = ['key' => 'financial', 'score' => (float) $score, 'max' => (float) $fc['max'], 'reason' => $reason];

        // 3. Break-even
        $bc = $c['breakeven'];
        if ($annualRevenue <= 0) {
            $score = 0;
            $reason = $m('reasons.breakeven.no_data');
        } elseif ($breakEvenMonthly <= 0) {
            $score = $bc['no_expenses_mark'];
            $reason = $m('reasons.breakeven.no_expenses');
        } else {
            $score = $bc['below_mark'];
            $reason = $m('reasons.breakeven.below', ['ratio' => $breakEvenRatio]);
            foreach ($bc['bands'] as $band) {
                if ($breakEvenRatio >= $band['min']) {
                    $score = $band['mark'];
                    $reason = $m('reasons.breakeven.'.$band['key'], ['ratio' => $breakEvenRatio]);
                    break;
                }
            }
        }
        $axes[] = ['key' => 'breakeven', 'score' => (float) $score, 'max' => (float) $bc['max'], 'reason' => $reason];

        // 4. Payback
        $pc = $c['payback'];
        if (! is_finite($paybackMonths)) {
            $score = 0;
            $reason = $m('reasons.payback.none');
        } else {
            $score = $pc['long_mark'];
            $reason = $m('reasons.payback.long', ['months1' => $paybackMonths]);
            foreach ($pc['bands'] as $band) {
                if ($paybackMonths <= $band['max_months']) {
                    $score = $band['mark'];
                    $reason = $m('reasons.payback.'.$band['key'], ['months1' => $paybackMonths]);
                    break;
                }
            }
        }
        $axes[] = ['key' => 'payback', 'score' => (float) $score, 'max' => (float) $pc['max'], 'reason' => $reason];

        // 5. Net profit against the food basket (US dollars)
        $fb = $c['food_basket'];
        $profitUsd = $monthlyNetProfit * $toUsd;
        $score = 0;
        $reason = $m('reasons.food_basket.none');
        $prevMin = null;
        foreach ($fb['bands'] as $band) {
            if ($profitUsd >= $band['min'] && ($band['min'] > 0 || $profitUsd > 0)) {
                $score = $band['split'] === null || $profitUsd >= $band['split'] ? $band['high'] : $band['low'];
                $reason = $m('reasons.food_basket.'.$band['key'], [
                    'profit1' => $profitUsd, 'min' => $band['min'], 'upto' => $prevMin === null ? 0 : $prevMin - 1,
                    'mark' => $score, 'max' => $fb['max'],
                ]);
                break;
            }
            $prevMin = $band['min'];
        }
        $axes[] = ['key' => 'food_basket_profit', 'score' => (float) $score, 'max' => (float) $fb['max'], 'reason' => $reason];

        // 6. Place
        $plc = $c['place'];
        if (isset($plc['fixed'][$placeStatus])) {
            $score = $plc['fixed'][$placeStatus];
            $reason = $m("reasons.place.$placeStatus");
        } elseif ($placeStatus === 'rent') {
            if ($annualRevenue <= 0) {
                $score = $plc['rent_no_revenue_mark'];
                $reason = $m('reasons.place.rent_no_revenue');
            } else {
                $band = $rentBurden < $plc['rent_low_below'] ? 'low' : ($rentBurden <= $plc['rent_medium_up_to'] ? 'medium' : 'high');
                $score = $plc['rent_marks'][$band];
                $reason = $m("reasons.place.rent_$band", ['pct1' => $rentBurden * 100]);
            }
        } else {
            $score = 0;
            $reason = $m('reasons.place.unspecified');
        }
        $axes[] = ['key' => 'place', 'score' => (float) $score, 'max' => (float) $plc['max'], 'reason' => $reason];

        // 7. Market
        $axes[] = [
            'key' => 'market',
            'score' => (float) ($c['market']['marks'][$marketDemand] ?? 0),
            'max' => (float) $c['market']['max'],
            'reason' => $m('reasons.market', ['label' => $m(isset($c['market']['marks'][$marketDemand]) ? "options.market_demand.$marketDemand" : 'options.unspecified')]),
        ];

        // 8-12. Simple lookup axes
        foreach (['dedication' => $dedication, 'employment' => $employment, 'marketing' => $marketing, 'license' => $license, 'competition' => $competition] as $axis => $value) {
            $known = isset($c[$axis]['marks'][$value]);
            $axes[] = [
                'key' => $axis,
                'score' => (float) ($known ? $c[$axis]['marks'][$value] : 0),
                'max' => (float) $c[$axis]['max'],
                'reason' => $m($known ? "reasons.$axis.$value" : 'reasons.unspecified'),
            ];
        }

        // 13. Debt
        $dc = $c['debt'];
        if ($debt === 'no_need') {
            $score = $dc['no_need_mark'];
            $reason = $m('reasons.debt.no_need');
        } elseif ($debt === 'needs') {
            if ($debtAmount <= 0) {
                $score = 0;
                $reason = $m('reasons.debt.no_amount');
            } elseif ($netAnnualProfit <= 0) {
                $score = 0;
                $reason = $m('reasons.debt.no_profit', ['amount' => $debtAmount] + $cur);
            } else {
                $years = $debtToProfit;
                $ratioOfCapital = $setupCost > 0 ? $debtAmount / $setupCost : $dc['capital_ratio_without_setup'];
                $score = $dc['huge_mark'];
                $bandKey = 'huge';
                foreach ($dc['bands'] as $band) {
                    if ($years <= $band['max_years']) {
                        $score = $band['mark'];
                        $bandKey = $band['key'];
                        break;
                    }
                }
                $params = ['amount' => $debtAmount, 'years1' => $years, 'cap' => null] + $cur;
                if ($ratioOfCapital > $dc['capital_ratio_limit'] && $score > $dc['capital_floor']) {
                    $score = max($dc['capital_floor'], $score - $dc['capital_penalty']);
                    $params['cap'] = $m('reasons.debt.capital', ['pct0' => $ratioOfCapital * 100]);
                }
                $reason = $m("reasons.debt.$bandKey", $params);
            }
        } else {
            $score = 0;
            $reason = $m('reasons.debt.unspecified');
        }
        $axes[] = ['key' => 'debt', 'score' => (float) $score, 'max' => (float) $dc['max'], 'reason' => $reason];

        if ($isSimple) {
            $baseMaxOthers = 0.0;
            foreach ($axes as $a) {
                if ($a['key'] !== 'experience') {
                    $baseMaxOthers += $a['max'];
                }
            }
            $factor = ($baseMaxOthers + $c['simple_bonus_marks']) / $baseMaxOthers;
            foreach ($axes as &$a) {
                if ($a['key'] !== 'experience') {
                    $a['score'] *= $factor;
                    $a['max'] *= $factor;
                }
            }
            unset($a);
        }

        $total = 0.0;
        $maxTotal = 0.0;
        foreach ($axes as $a) {
            $total += $a['score'];
            $maxTotal += $a['max'];
        }
        $normalized = floor(($total / $maxTotal) * 1000 + 0.5) / 10;

        // Danger conditions
        $rc = $c['reject'];
        $rj = [];
        if (! $isEmptyForm) {
            if ($license === 'needs_wont') {
                $rj[] = $m('reject.license');
            }
            if ($dedication === 'none') {
                $rj[] = $m('reject.dedication');
            }
            if ($experience === 'none') {
                $rj[] = $m('reject.experience');
            }
            if ($annualRevenue > 0 && $netAnnualProfit < 0) {
                $rj[] = $m('reject.loss', ['amount' => $netAnnualProfit] + $cur);
            }
            if ($annualRevenue > 0 && $breakEvenRatio < 1) {
                $rj[] = $m('reject.below_breakeven');
            }
            if ($setupCost > 0) {
                if (! is_finite($paybackMonths)) {
                    $rj[] = $m('reject.payback_never');
                } elseif ($paybackMonths >= $rc['payback_months']) {
                    $rj[] = $m('reject.payback_long');
                }
            }
            if ($debt === 'needs' && $debtAmount > 0 && $netAnnualProfit > 0 && $debtAmount / $netAnnualProfit > $rc['debt_to_profit']) {
                $rj[] = $m('reject.debt_heavy');
            }
        }

        // Recommendations
        $rr = $c['recommend'];
        $rec = [];
        if ($experience === 'none') {
            $rec[] = $m('recommend.experience');
        }
        if ($license === 'needs_wont') {
            $rec[] = $m('recommend.license_wont');
        } elseif ($license === 'will_get') {
            $rec[] = $m('recommend.license_will');
        }
        if ($netAnnualProfit <= 0 && $annualRevenue > 0) {
            $rec[] = $m('recommend.rebuild', ['expenses' => $annualExpenses] + $cur);
        }
        if ($placeStatus === 'rent' && $rentBurden > $rr['rent_burden_limit']) {
            $rec[] = $m('recommend.rent', ['pct1' => $rentBurden * 100]);
        }
        if ($debt === 'needs' && $debtAmount > 0) {
            $rec[] = $m('recommend.debt', ['amount' => $debtAmount] + $cur);
        }
        if ($marketDemand === 'none' || $marketDemand === 'expectations') {
            $rec[] = $m('recommend.market_test');
        }
        if ($marketing === 'none' || $marketing === 'luck') {
            $rec[] = $m('recommend.marketing');
        }
        if ($competition === 'saturated' || $competition === 'high') {
            $rec[] = $m('recommend.competition');
        }
        if ($paybackMonths >= $rr['payback_months'] && is_finite($paybackMonths)) {
            $rec[] = $m('recommend.payback', ['months0' => $paybackMonths]);
        }
        if ($breakEvenRatio > 0 && $breakEvenRatio < $rr['breakeven_ratio'] && $annualRevenue > 0) {
            $rec[] = $m('recommend.breakeven', ['target' => ceil($breakEvenMonthly * $rr['safety_margin'])] + $cur);
        }
        if ($employment === 'needs_wont') {
            $rec[] = $m('recommend.employment');
        }
        if ($rec === []) {
            if ($rj !== []) {
                $rec[] = $m('recommend.fix_risks');
            } else {
                $rec[] = $m('recommend.monitor');
                $rec[] = $m('recommend.review');
            }
        }

        if ($rj !== [] && ! $isEmptyForm) {
            $status = 'rejected';
        } else {
            $status = $c['status']['fallback'];
            foreach ($c['status']['bands'] as [$min, $name]) {
                if ($normalized >= $min) {
                    $status = $name;
                    break;
                }
            }
        }

        $fin = fn (float $v): ?float => is_finite($v) ? $v : null;

        return [
            'total' => $normalized,
            'status' => $status,
            'axes' => $axes,
            'financials' => [
                'annualRevenue' => $fin($annualRevenue),
                'annualExpenses' => $fin($annualExpenses),
                'netAnnualProfit' => $fin($netAnnualProfit),
                'monthlyNetProfit' => $fin($monthlyNetProfit),
                'profitMargin' => $fin($profitMargin),
                'rentBurden' => $fin($rentBurden),
                'breakEvenMonthly' => $fin($breakEvenMonthly),
                'breakEvenRatio' => $fin($breakEvenRatio),
                'paybackMonths' => $fin($paybackMonths),
                'debtToProfit' => $fin($debtToProfit),
            ],
            'reject_reasons' => $rj,
            'recommendations' => $rec,
        ];
    }

    /**
     * Turns a message into text in the given locale (default: the application locale).
     *
     * @param  array{key: string, params?: array<string, mixed>}  $message
     */
    public static function render(array $message, ?string $locale = null): string
    {
        $formats = (array) config('strength.formats');
        $pairs = [];
        foreach ($message['params'] ?? [] as $name => $value) {
            if ($name === 'cur') {
                $text = $value === 'USD' ? '$' : (string) $value;
            } elseif (is_array($value)) {
                $text = self::render($value, $locale);
            } elseif ($value === null) {
                $text = '';
            } elseif (is_int($value) || is_float($value)) {
                $format = (string) ($formats[$name] ?? 'plain');
                $text = match (true) {
                    $format === 'locale' => self::locale((float) $value),
                    str_starts_with($format, 'fixed:') => self::fixed((float) $value, (int) substr($format, 6)),
                    default => self::locale((float) $value),
                };
            } else {
                $text = (string) $value;
            }
            $pairs[':'.$name] = $text;
        }

        return strtr((string) trans('strength.'.$message['key'], [], $locale), $pairs);
    }

    /**
     * The rendered text for a page: every amount (with its sign, percent sign and currency) wrapped in a left-to-right isolate, so an
     * Arabic sentence never moves the minus sign of "-36,000,000 SYP" to the other end. {@see render} stays byte-equal to the source engine.
     */
    public static function display(array $message, ?string $locale = null): string
    {
        return (string) preg_replace('/(?:(?:\\$|[A-Z]{3}) )?[-+]?\d[\d,]*(?:\.\d+)?%?(?: (?:\\$|[A-Z]{3})(?![A-Za-z]))?/u', "\u{2066}\$0\u{2069}", self::render($message, $locale));
    }

    /** JavaScript Number.prototype.toFixed: exact binary value, ties rounded up in magnitude. */
    public static function fixed(float $x, int $digits): string
    {
        $neg = $x < 0;
        [$int, $frac] = explode('.', sprintf('%.40f', abs($x)));
        $kept = $int.substr($frac, 0, $digits);
        if ((int) $frac[$digits] >= 5) {
            $kept = self::increment($kept);
        }
        if ($digits > 0) {
            $kept = str_pad($kept, $digits + 1, '0', STR_PAD_LEFT);
            $kept = substr($kept, 0, -$digits).'.'.substr($kept, -$digits);
        }

        return ($neg ? '-' : '').$kept;
    }

    /** JavaScript toLocaleString("en-US"): grouping, at most three decimals. */
    public static function locale(float $x): string
    {
        $s = self::fixed($x, 3);
        $neg = $s[0] === '-';
        [$int, $frac] = explode('.', ltrim($s, '-'));
        $frac = rtrim($frac, '0');
        $int = strrev(implode(',', str_split(strrev($int), 3)));

        return ($neg ? '-' : '').$int.($frac !== '' ? '.'.$frac : '');
    }

    private static function increment(string $digits): string
    {
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            if ($digits[$i] === '9') {
                $digits[$i] = '0';
            } else {
                $digits[$i] = (string) ((int) $digits[$i] + 1);

                return $digits;
            }
        }

        return '1'.$digits;
    }

    private static function number(mixed $v): ?float
    {
        if ($v === null || $v === '' || is_bool($v) || ! is_numeric($v)) {
            return null;
        }
        $f = (float) $v;

        return is_finite($f) ? $f : null;
    }
}
