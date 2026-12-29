<?php

namespace App\Support\Datasets;

use Illuminate\Support\Facades\Lang;

/**
 * X17.2: the title of a list as a sentence made of its conditions («المشاريع الممولة في حلب سنة 2024»), in both languages.
 * "Funded", the state, the city and a whole year have words of their own; any other condition follows as "field: values". More than
 * MAX_TAILS of those, or conditions joined by "or", would not read as a sentence: then the name and the number of conditions, and the
 * chips under the title say the rest.
 */
final class ListTitle
{
    public const MAX_TAILS = 2;

    /**
     * @param  array<string, array{op: string, values: list<mixed>}>  $filters  the filters in force
     * @param  list<array{key: string, label: string, summary: string}>  $chips  the same filters in words (HasSmartFilters::filterBar())
     * @param  list<array{label: string, summary: string}>|null  $conditions  the AND conditions in words; null when "or" joins them
     * @param  int  $conditionCount  how many conditions $conditions stands for
     */
    public static function make(Dataset $dataset, array $filters, array $chips, string $search = '', ?array $conditions = [], int $conditionCount = 0): string
    {
        $noun = self::noun($dataset);
        $search = trim($search);
        $total = count($filters) + $conditionCount + ($search === '' ? 0 : 1);
        if ($total === 0) {
            return self::word('all', $dataset) ?? $noun;
        }
        $words = array_column($chips, null, 'key');
        $values = fn (string $key) => ($filters[$key]['op'] ?? '') === 'in' ? array_map('strval', $filters[$key]['values']) : [];
        $parts = ['', '', '']; // state, city, year: always in this order
        $tails = [];
        $funded = null;
        if (count($values('funded')) === 1 && ($funded = self::word($values('funded')[0], $dataset)) !== null) {
            $noun = $funded;
            unset($filters['funded']);
        }
        foreach ($filters as $key => $filter) {
            $names = $dataset->field($key)?->hasOptions() ? array_map(fn ($v) => $dataset->field($key)->options()[$v] ?? $v, $values($key)) : [];
            $year = self::year($filter);
            if ($key === 'state' && $names !== [] && count($names) <= 3) {
                $parts[0] = ' '.__('lists.with_state', ['state' => self::either(array_map(fn ($n) => __('lists.quoted', ['text' => $n]), $names))]);
            } elseif ($key === 'city' && $names !== []) {
                $parts[1] = ' '.(count($names) <= 3 ? __('lists.in_city', ['city' => self::both($names)]) : __('lists.in_cities', ['count' => count($names)]));
            } elseif ($year !== null && Lang::has('lists.year.'.$key) && $parts[2] === '') {
                $parts[2] = ' '.__($key === 'fund_date' && $funded !== null ? 'lists.in_year' : 'lists.year.'.$key, ['year' => $year]);
            } elseif (isset($words[$key])) {
                // A contact number is on its chip; the title names the condition only.
                $tails[] = $words[$key]['label'].($dataset->field($key)?->contact || $words[$key]['summary'] === $words[$key]['label'] ? '' : ': '.$words[$key]['summary']);
            }
        }
        foreach ($conditions ?? [] as $condition) {
            $tails[] = $condition['label'].($condition['summary'] === '' ? '' : ': '.$condition['summary']);
        }
        if ($search !== '') {
            $tails[] = __('lists.with_words', ['text' => mb_strimwidth($search, 0, 40, '…')]);
        }
        if ($conditions === null || count($tails) > self::MAX_TAILS) {
            return __('lists.title_count', ['source' => self::noun($dataset), 'conditions' => trans_choice('lists.conditions_count', $total, ['count' => $total])]);
        }

        return $noun.implode('', $parts).implode('', array_map(fn ($t) => self::comma().$t, $tails));
    }

    /** "97 مشروعاً": the number of rows with the word of the source. */
    public static function count(Dataset $dataset, int $count): string
    {
        $key = 'lists.count.'.$dataset->key();

        return trans_choice(Lang::has($key) ? $key : 'lists.count.rows', $count, ['count' => number_format($count)]);
    }

    public static function noun(Dataset $dataset): string
    {
        return self::word('noun', $dataset) ?? $dataset->label();
    }

    private static function word(string $kind, Dataset $dataset): ?string
    {
        $key = "lists.{$kind}.{$dataset->key()}";

        return Lang::has($key) ? (string) __($key) : null;
    }

    /** The year a date filter stands for exactly, if any. */
    private static function year(array $filter): ?string
    {
        if (($filter['op'] ?? '') !== 'between') {
            return null;
        }
        [$from, $to] = in_array($filter['values'], [['this_year'], ['last_year']], true) ? QuerySpec::presetRange($filter['values'][0]) : array_pad(array_map('strval', $filter['values']), 2, '');
        $year = substr($from, 0, 4);

        return $year !== '' && $from === $year.'-01-01' && $to === $year.'-12-31' ? $year : null;
    }

    private static function both(array $names): string
    {
        return self::join($names, __('lists.and'));
    }

    private static function either(array $names): string
    {
        return self::join($names, __('lists.or'));
    }

    private static function join(array $names, string $word): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(self::comma(), $names).$word.$last;
    }

    private static function comma(): string
    {
        return app()->isLocale('en') ? ', ' : '، ';
    }

    /**
     * The sentence of a list without a registered dataset: the city has words of its own, up to MAX_TAILS other conditions follow, more than
     * that are only counted (the chips say the rest).
     *
     * @param  string  $all  the title without a condition («كل العائلات»)
     * @param  string  $noun  the title a condition follows («العائلات»)
     * @param  list<string>  $cities  the names of the chosen cities
     * @param  list<string>  $tails  the other conditions in words
     */
    public static function plain(string $all, string $noun, array $cities, array $tails, string $search = ''): string
    {
        if (trim($search) !== '') {
            $tails[] = __('lists.with_words', ['text' => mb_strimwidth(trim($search), 0, 40, '…')]);
        }
        $count = count($tails) + ($cities === [] ? 0 : 1);
        if ($count === 0) {
            return $all;
        }
        if (count($tails) > self::MAX_TAILS) {
            return __('lists.title_count', ['source' => $noun, 'conditions' => trans_choice('lists.conditions_count', $count, ['count' => $count])]);
        }
        $where = match (true) {
            $cities === [] => '',
            count($cities) > 3 => ' '.__('lists.in_cities', ['count' => count($cities)]),
            default => ' '.__('lists.in_city', ['city' => implode(__('lists.and'), $cities)]),
        };

        return $noun.$where.implode('', array_map(fn ($t) => (app()->isLocale('en') ? ', ' : '، ').$t, $tails));
    }
}
