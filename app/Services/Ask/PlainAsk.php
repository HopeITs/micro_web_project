<?php

namespace App\Services\Ask;

use Carbon\CarbonImmutable;

/**
 * X7 T11b: the "ask in words" of the lists that have their OWN query (no registered Dataset). Fully local and rule based, nothing is stored
 * and nothing leaves the server. It reads a question against what the list itself offers (its multi-choice filters, its tabs, its cities and
 * one optional date range) and answers which of them the words name; every other word is returned as the text left for the search box.
 * It can only name things the list already offers, so it can never set a filter the user could not set by hand or reach a city outside the menu.
 *
 * Words it understands: option, tab and city labels (Arabic or English, letters folded, article and plural tolerated; a city by any of its
 * names or its code, e.g. ALP / DAM), a single distinctive word of a longer label, years ("2025"), month names ("آذار", "March", with or
 * without a year), relative periods ("هذا الشهر", "last year"), explicit dates (2025-03-01, 1/3/2025) with "from" / "to", and "last N days".
 */
final class PlainAsk
{
    /** A question longer than this is cut before reading. */
    public const MAX_LENGTH = 300;

    /**
     * @param  array<string, array{label: string, type?: string, ask?: bool, options?: array<int|string, string>}>  $filters  (ask: false leaves a filter out) filter key => label and choices (type "date" has none)
     * @param  array<string, string>  $tabs  tab key => label (without "all")
     * @param  array<int|string, list<string>>  $cities  city id => every name it answers to (names, code)
     * @return array{picks: array<string, list<string>>, tab: ?string, cities: list<string>, dates: array<string, array{0: string, 1: string}>, left: string, understood: bool}
     */
    public function read(string $question, array $filters, array $tabs, array $cities, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now();
        $question = mb_substr(trim($question), 0, self::MAX_LENGTH);
        $lex = AskLexicon::fixed();
        $t = [];
        foreach (AskText::tokenize($question) as $word) {
            $t[] = ['raw' => $word, 'alts' => AskText::alternatives($word), 'used' => false];
        }
        $out = ['picks' => [], 'tab' => null, 'cities' => [], 'dates' => [], 'left' => '', 'understood' => false];

        $candidates = $this->candidates($filters, $tabs, $cities);
        $this->match($t, $candidates, $lex, $out);

        $dateKey = null;
        foreach ($filters as $key => $filter) {
            if (($filter['type'] ?? 'options') === 'date') {
                $dateKey = (string) $key;
                break;
            }
        }
        if ($dateKey !== null && ($range = $this->dates($t, $lex, $today)) !== null) {
            $out['dates'][$dateKey] = $range;
        }

        $out['understood'] = $out['picks'] !== [] || $out['tab'] !== null || $out['cities'] !== [] || $out['dates'] !== [];
        $left = [];
        foreach ($t as $i => $token) {
            if ($token['used']) {
                continue;
            }
            // Question filler ("show the", "in", "from") goes with what was understood; nothing is dropped when nothing was.
            if ($out['understood'] && $lex->matchAt($t, $i, ['stop', 'sep', 'from', 'to']) !== null) {
                continue;
            }
            $left[] = $token['raw'];
        }
        $out['left'] = $out['understood'] ? implode(' ', $left) : $question;

        return $out;
    }

    /** @return list<array{type: string, key: string, value: string, tokens: list<string>}> */
    private function candidates(array $filters, array $tabs, array $cities): array
    {
        $out = [];
        $add = function (string $type, string $key, string $value, string $label) use (&$out): void {
            $tokens = array_values(array_filter(array_map(AskText::stem(...), AskText::tokenize($label)), fn ($s) => $s !== ''));
            if ($tokens !== []) {
                $out[] = ['type' => $type, 'key' => $key, 'value' => $value, 'tokens' => $tokens];
            }
        };
        foreach ($filters as $key => $filter) {
            if (($filter['type'] ?? 'options') !== 'options' || ($filter['ask'] ?? true) === false) {
                continue;
            }
            foreach ($filter['options'] ?? [] as $value => $label) {
                $add('opt', (string) $key, (string) $value, (string) $label);
            }
        }
        foreach ($tabs as $key => $label) {
            if ((string) $key !== 'all') {
                $add('tab', (string) $key, (string) $key, (string) $label);
            }
        }
        foreach ($cities as $id => $names) {
            foreach ($names as $name) {
                $add('city', 'city', (string) $id, (string) $name);
            }
        }

        return $out;
    }

    /** Phase A: whole labels (longest first). Phase B: one distinctive word that belongs to exactly one choice. */
    private function match(array &$t, array $candidates, AskLexicon $lex, array &$out): void
    {
        $priority = ['opt' => 0, 'tab' => 1, 'city' => 2];
        $n = count($t);
        for ($i = 0; $i < $n; $i++) {
            if ($t[$i]['used']) {
                continue;
            }
            $best = null;
            foreach ($candidates as $c) {
                $len = count($c['tokens']);
                if ($i + $len > $n) {
                    continue;
                }
                $ok = true;
                for ($k = 0; $k < $len; $k++) {
                    if ($t[$i + $k]['used'] || ! in_array($c['tokens'][$k], $t[$i + $k]['alts'], true)) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok && ($best === null || $len > $best['len'] || ($len === $best['len'] && $priority[$c['type']] < $priority[$best['c']['type']]))) {
                    $best = ['len' => $len, 'c' => $c];
                }
            }
            if ($best !== null) {
                $this->take($best['c'], $out);
                for ($k = 0; $k < $best['len']; $k++) {
                    $t[$i + $k]['used'] = true;
                }
            }
        }

        // Phase B: a word of a longer label that no other choice shares ("approved" for "Approved by the city").
        $owners = [];
        foreach ($candidates as $c) {
            if (count($c['tokens']) < 2) {
                continue;
            }
            foreach (array_unique($c['tokens']) as $word) {
                $owners[$word][$c['type'].'|'.$c['key'].'|'.$c['value']] = $c;
            }
        }
        foreach ($t as $i => $token) {
            if ($token['used'] || ctype_digit($token['raw']) || mb_strlen($token['raw']) < 4 || $lex->matchAt($t, $i, ['stop', 'sep', 'from', 'to', 'month', 'rel', 'last']) !== null) {
                continue;
            }
            foreach ($token['alts'] as $alt) {
                if (isset($owners[$alt]) && count($owners[$alt]) === 1) {
                    $this->take(reset($owners[$alt]), $out);
                    $t[$i]['used'] = true;
                    break;
                }
            }
        }
    }

    private function take(array $c, array &$out): void
    {
        match ($c['type']) {
            'opt' => $out['picks'][$c['key']] = array_values(array_unique([...($out['picks'][$c['key']] ?? []), $c['value']])),
            'tab' => $out['tab'] ??= $c['key'],
            default => $out['cities'] = array_values(array_unique([...$out['cities'], $c['value']])),
        };
    }

    /** @return array{0: string, 1: string}|null the span of every period the question names */
    private function dates(array &$t, AskLexicon $lex, CarbonImmutable $today): ?array
    {
        $ranges = [];
        $n = count($t);
        $isYear = fn (int $i) => isset($t[$i]) && ! $t[$i]['used'] && preg_match('/^(19|20)\d{2}$/', $t[$i]['raw']) === 1;
        $marker = function (int $i) use (&$t, $lex): void {
            // "year 2025", "in March": the small word before a period goes with it.
            if ($i >= 0 && isset($t[$i]) && ! $t[$i]['used'] && $lex->matchAt($t, $i, ['stop', 'tunit']) !== null) {
                $t[$i]['used'] = true;
            }
        };
        for ($i = 0; $i < $n; $i++) {
            if ($t[$i]['used']) {
                continue;
            }
            // 2025-03-01 or 1/3/2025, with "from" / "to" before it.
            if (($iso = $this->isoDate($t[$i]['raw'])) !== null) {
                $role = null;
                if ($i > 0 && ($m = $lex->matchAt($t, $i - 1, ['from', 'to', 'after', 'before'])) !== null && $m['len'] === 1) {
                    $role = in_array($m['kind'], ['to', 'before'], true) ? 'to' : 'from';
                    $t[$i - 1]['used'] = true;
                }
                $t[$i]['used'] = true;
                $ranges[] = match ($role) {
                    'from' => [$iso, null],
                    'to' => [null, $iso],
                    default => [$iso, $iso],
                };

                continue;
            }
            // last 30 days / آخر 3 أشهر
            if (($m = $lex->matchAt($t, $i, ['last'])) !== null && isset($t[$i + $m['len']]) && ctype_digit($t[$i + $m['len']]['raw']) && ($u = $lex->matchAt($t, $i + $m['len'] + 1, ['tunit'])) !== null) {
                $count = min(max(1, (int) $t[$i + $m['len']]['raw']), 3650);
                $unit = $u['payloads'][0];
                $start = match ($unit) {
                    'day' => $today->subDays($count - 1),
                    'week' => $today->subWeeks($count),
                    'month' => $today->subMonthsNoOverflow($count),
                    default => $today->subYears($count),
                };
                for ($k = $i; $k < $i + $m['len'] + 1 + $u['len'] + 1 - 1; $k++) {
                    $t[$k]['used'] = true;
                }
                $ranges[] = [$start->toDateString(), $today->toDateString()];
                $i += $m['len'] + $u['len'];

                continue;
            }
            if (($m = $lex->matchAt($t, $i, ['rel'])) !== null) {
                $range = $this->relative((string) $m['payloads'][0], $today);
                if ($range !== null) {
                    for ($k = 0; $k < $m['len']; $k++) {
                        $t[$i + $k]['used'] = true;
                    }
                    $ranges[] = $range;
                    $i += $m['len'] - 1;
                }

                continue;
            }
            if (($m = $lex->matchAt($t, $i, ['month'])) !== null) {
                $no = (int) $m['payloads'][0];
                $after = $isYear($i + $m['len']);
                $before = $i > 0 && $isYear($i - 1);
                if ($no < 0 && ! $after && ! $before) {
                    continue; // "آب" alone is the word for father
                }
                $no = abs($no);
                $year = $today->year;
                $start = $i;
                if ($after) {
                    $year = (int) $t[$i + $m['len']]['raw'];
                    $t[$i + $m['len']]['used'] = true;
                } elseif ($before) {
                    $year = (int) $t[$i - 1]['raw'];
                    $t[$i - 1]['used'] = true;
                }
                for ($k = 0; $k < $m['len']; $k++) {
                    $t[$i + $k]['used'] = true;
                }
                $marker($start - 1);
                $first = CarbonImmutable::create($year, $no, 1);
                $ranges[] = [$first->toDateString(), $first->endOfMonth()->toDateString()];
                $i += $m['len'] - 1;

                continue;
            }
            if ($isYear($i)) {
                $y = (int) $t[$i]['raw'];
                $t[$i]['used'] = true;
                $marker($i - 1);
                $ranges[] = [$y.'-01-01', $y.'-12-31'];
            }
        }
        if ($ranges === []) {
            return null;
        }
        $from = array_filter(array_column($ranges, 0));
        $to = array_filter(array_column($ranges, 1));

        return [$from === [] ? '' : min($from), $to === [] ? '' : max($to)];
    }

    /** @return array{0: string, 1: string}|null */
    private function relative(string $key, CarbonImmutable $today): ?array
    {
        $range = fn (CarbonImmutable $a, CarbonImmutable $b) => [$a->toDateString(), $b->toDateString()];

        return match ($key) {
            'this_month' => $range($today->startOfMonth(), $today->endOfMonth()),
            'last_month' => $range($today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()),
            'next_month' => $range($today->addMonthNoOverflow()->startOfMonth(), $today->addMonthNoOverflow()->endOfMonth()),
            'this_year' => $range($today->startOfYear(), $today->endOfYear()),
            'last_year' => $range($today->subYear()->startOfYear(), $today->subYear()->endOfYear()),
            'next_year' => $range($today->addYear()->startOfYear(), $today->addYear()->endOfYear()),
            'this_week' => $range($today->startOfWeek(), $today->endOfWeek()),
            'last_week' => $range($today->subWeek()->startOfWeek(), $today->subWeek()->endOfWeek()),
            'today' => $range($today, $today),
            'yesterday' => $range($today->subDay(), $today->subDay()),
            default => null,
        };
    }

    private function isoDate(string $word): ?string
    {
        if (preg_match('/^((?:19|20)\d{2})-(\d{1,2})-(\d{1,2})$/', $word, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/((?:19|20)\d{2})$/', $word, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[3], (int) $m[2], (int) $m[1]];
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }
}
