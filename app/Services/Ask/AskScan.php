<?php

namespace App\Services\Ask;

use App\Services\Reports\StatisticsService;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use Carbon\CarbonImmutable;

/**
 * One left-to-right pass over a question (X1). Every phrase it understands becomes a filter candidate on a field of the
 * dataset; nothing it does not understand is guessed. Candidates are checked by QuerySpec::filterErrors() before they are
 * kept, so a field, operator or value outside the dataset's registry cannot come out. Used once per question.
 */
final class AskScan
{
    private const SILENT = ['stop', 'sep', 'tunit', 'mult', 'dual', 'fieldword', 'with', 'neg', 'group', 'measure', 'last', 'next', 'pnum', 'datefield', 'from', 'to'];

    /** @var list<array{raw: string, alts: list<string>, num: ?float, int: bool, used: bool}> */
    private array $t = [];

    /** @var array<string, array{field: string, op: string, values: list<mixed>}> */
    private array $filters = [];

    /** @var list<string> */
    private array $search = [];

    private bool $neg = false;

    private ?string $dateField = null;

    private ?string $rows = null;

    private ?string $columns = null;

    private ?string $measure = null;

    /** @var array<int, string> further sources: the number field named just before this position */
    private array $numberAt = [];

    private ?string $measureField = null;

    private bool $extended = false;

    /**
     * @param  array<string, array{0: string, 1: int|string}>  $enIndex  English name => [field, value] of the lookup families (synonyms)
     * @param  array<string, array<string, list<string>>>  $partial  field => word stem => values (one word of a long name; see pick())
     * @param  list<int>  $allowedCities
     * @param  list<string>  $cityCodes
     * @param  array<string, array<string, array<string, array<string, list<string>>>>>  $skeletons  field => script (ar|lat) => full|word => skeleton => values
     */
    public function __construct(
        private Dataset $dataset,
        private AskLexicon $lex,
        private array $enIndex,
        private array $partial,
        private array $allowedCities,
        private array $cityCodes,
        private CarbonImmutable $today,
        private array $skeletons = [],
    ) {}

    public function run(string $question): ParseResult
    {
        foreach (AskText::tokenize(mb_substr($question, 0, 400)) as $word) {
            $num = null;
            if (preg_match('/^\d+(\.\d+)?$/', $word) === 1) {
                $num = (float) $word;
            } elseif (preg_match('/^(\d+(?:\.\d+)?)k$/i', $word, $m) === 1) {
                $num = (float) $m[1] * 1000;
            }
            $this->t[] = ['raw' => $word, 'alts' => AskText::alternatives($word), 'num' => $num, 'int' => preg_match('/^\d+$/', $word) === 1, 'used' => false];
        }
        $this->extended = AskSourceVocabulary::extends($this->dataset);
        $this->detectDateField();
        $this->detectNumberFields();

        $n = count($this->t);
        for ($i = 0; $i < $n;) {
            if ($this->t[$i]['used']) {
                $i++;

                continue;
            }
            [$len, $kind] = $this->handle($i);
            if ($len > 0) {
                $this->use($i, $len);
                $i += $len;
                if (! in_array($kind, ['entity', 'sep', 'neg'], true)) {
                    $this->neg = false;
                }

                continue;
            }
            $this->neg = false;
            $i++;
        }

        return $this->finish();
    }

    // ---------------------------------------------------------------- one step

    /** @return array{0: int, 1: string} words consumed and the kind of phrase */
    private function handle(int $i): array
    {
        foreach ([
            'group' => fn () => $this->groupAt($i),
            'range' => fn () => $this->rangeAt($i),
            'date' => fn () => $this->dateAt($i),
            'pay' => fn () => $this->payAt($i),
            'pwith' => fn () => $this->peopleProjectsAt($i),
            'bare' => fn () => $this->bareNumberAt($i),
            'number' => fn () => $this->projectNumbersAt($i),
            'fundedby' => fn () => $this->fundedByAt($i),
            'neg' => fn () => $this->negAt($i),
            'with' => fn () => $this->withAt($i),
            'entity' => fn () => $this->entityAt($i),
            'currency' => fn () => $this->currencyAt($i),
            'measure' => fn () => $this->measureAt($i),
        ] as $kind => $try) {
            $len = $try();
            if ($len !== null && $len > 0) {
                return [$len, $kind];
            }
        }
        if ($this->lex->matchAt($this->t, $i, ['stop', 'sep']) !== null) {
            $m = $this->lex->matchAt($this->t, $i, ['sep', 'stop']);

            return [$m['len'], $m['kind']];
        }

        return [0, ''];
    }

    private function use(int $i, int $len): void
    {
        for ($k = $i; $k < $i + $len && isset($this->t[$k]); $k++) {
            $this->t[$k]['used'] = true;
        }
    }

    private function has(string $field): bool
    {
        $f = $this->dataset->field($field);

        return $f !== null && $f->filterable;
    }

    // ---------------------------------------------------------------- filters

    /** Adds a candidate when it passes QuerySpec; one filter per field, so a second one on the same field is merged. */
    private function add(string $field, string $op, array $values): bool
    {
        $filter = ['field' => $field, 'op' => $op, 'values' => array_values($values)];
        // never by national or mobile number, whatever the words were
        if (! $this->has($field) || $this->dataset->field($field)->contact || QuerySpec::filterErrors($this->dataset, $filter) !== []) {
            return false;
        }
        $old = $this->filters[$field] ?? null;
        if ($old !== null) {
            $filter = $this->merge($old, $filter);
        }
        $this->filters[$field] = $filter;

        return true;
    }

    private function merge(array $old, array $new): array
    {
        $type = $this->dataset->field($new['field'])->type;
        if (in_array($new['op'], ['in', 'not_in'], true) && in_array($old['op'], ['in', 'not_in'], true)) {
            if ($old['op'] === $new['op']) {
                return ['field' => $new['field'], 'op' => $new['op'], 'values' => array_values(array_unique([...$old['values'], ...$new['values']]))];
            }
            if ($old['op'] === 'in') {
                $left = array_values(array_diff($old['values'], $new['values']));

                return $left === [] ? $new : ['field' => $new['field'], 'op' => 'in', 'values' => $left];
            }

            return $new;
        }
        if ($type === 'date') {
            $a = $this->rangeOf($old);
            $b = $this->rangeOf($new);
            if ($a !== null && $b !== null) {
                return ['field' => $new['field'], 'op' => 'between', 'values' => [min($a[0], $b[0]), max($a[1], $b[1])]];
            }
        }
        if (in_array($type, ['number', 'money'], true)) {
            $lo = $this->bounds($old);
            $hi = $this->bounds($new);
            $from = $lo[0] ?? $hi[0];
            $to = $lo[1] ?? $hi[1];
            $from = $lo[0] !== null && $hi[0] !== null ? max($lo[0], $hi[0]) : $from;
            $to = $lo[1] !== null && $hi[1] !== null ? min($lo[1], $hi[1]) : $to;
            if ($from !== null || $to !== null) {
                $step = $type === 'number' ? 1 : 0;
                $from = $from !== null && $old['op'] === 'gt' || $from !== null && $new['op'] === 'gt' ? $from + $step : $from;
                $to = $to !== null && ($old['op'] === 'lt' || $new['op'] === 'lt') ? $to - $step : $to;

                return ['field' => $new['field'], 'op' => 'between', 'values' => [$from, $to]];
            }
        }

        return $new;
    }

    /** @return array{0: ?float, 1: ?float} lower and upper bound of a numeric filter */
    private function bounds(array $f): array
    {
        $v = $f['values'];

        return match ($f['op']) {
            'gt' => [(float) $v[0], null],
            'lt' => [null, (float) $v[0]],
            'between' => [($v[0] ?? null) === null || $v[0] === '' ? null : (float) $v[0], ($v[1] ?? null) === null || $v[1] === '' ? null : (float) $v[1]],
            'in' => [(float) min($v), (float) max($v)],
            default => [null, null],
        };
    }

    /** @return array{0: string, 1: string}|null */
    private function rangeOf(array $f): ?array
    {
        if ($f['op'] !== 'between') {
            return null;
        }
        if (count($f['values']) === 1) {
            return QuerySpec::presetRange((string) $f['values'][0], $this->today);
        }

        return [(string) ($f['values'][0] ?? '0000-01-01') ?: '0000-01-01', (string) ($f['values'][1] ?? '9999-12-31') ?: '9999-12-31'];
    }

    // ---------------------------------------------------------------- entities, negation, empties

    private function negAt(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['entity', 'entity_en', 'pay', 'pwith', 'neg']);
        if ($m === null || $m['kind'] !== 'neg') {
            return null;
        }
        $j = $i + $m['len'];
        $bare = $this->lex->matchAt($this->t, $i, ['neg']);
        $without = in_array($this->t[$i]['alts'][0], [AskText::stem('بدون'), AskText::stem('بلا'), 'without', 'no', AskText::stem('من')], true);
        $field = $this->lex->matchAt($this->t, $j, ['fieldword']);
        if ($field !== null && $without) {
            $key = $this->firstKey($field['payloads']);
            if ($key !== null && $this->add($key, 'empty', [])) {
                return $m['len'] + $field['len'];
            }
        }
        $this->neg = $bare !== null;

        return $m['len'];
    }

    private function withAt(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['pwith', 'with']);
        if ($m === null || $m['kind'] !== 'with') {
            return null;
        }
        $field = $this->lex->matchAt($this->t, $i + $m['len'], ['fieldword']);
        $key = $field === null ? null : $this->firstKey($field['payloads']);
        if ($key !== null && $this->add($key, 'not_empty', [])) {
            return $m['len'] + $field['len'];
        }

        return null;
    }

    private function fieldKey(string $word): ?string
    {
        if ($word === 'state' && $this->dataset->field('status') !== null && $this->dataset->key() === 'installments') {
            $word = 'status';
        }

        return $this->dataset->field($word) !== null ? $word : null;
    }

    /** The first field of a lexicon match that this source has (several sources' words share the list). */
    private function firstKey(array $payloads): ?string
    {
        foreach ($payloads as $payload) {
            if (($key = $this->fieldKey((string) $payload)) !== null) {
                return $key;
            }
        }

        return null;
    }

    private function entityAt(int $i): ?int
    {
        $funded = $this->fundedAt($i);
        if ($funded !== null) {
            return $funded;
        }
        $m = $this->lex->matchAt($this->t, $i, ['entity', 'entity_en']);
        $byField = [];
        $len = 0;
        if ($m !== null) {
            $len = $m['len'];
            foreach ($m['payloads'] as $payload) {
                if ($m['kind'] === 'entity_en') {
                    $payload = $this->enIndex[$payload] ?? null;
                }
                if (! is_array($payload) || ! $this->has($payload[0]) || ! $this->dataset->field($payload[0])->hasOptions()) {
                    continue;
                }
                foreach ((array) $payload[1] as $value) {
                    $byField[$payload[0]][] = (string) $value;
                }
            }
        } else {
            [$found, $byField] = $this->partialAt($i);
            $len = 1;
            if (! $found) {
                [$len, $byField] = $this->skeletonAt($i);
            }
        }
        if ($byField === []) {
            return null;
        }
        if (isset($byField['fund_type']) && $this->lex->matchAt($this->t, $i + $len, ['gt', 'lt', 'ge', 'le', 'between']) !== null) {
            unset($byField['fund_type']); // "قرض أكثر من 1000": the word is the loan amount, not the fund type
        }
        if (count($byField) > 1 && ($this->extended || array_diff_key($byField, LocalQueryParser::FAMILIES) !== [])) {
            $byField = $this->oneField($i, $byField);
        }
        $done = 0;
        foreach ($byField as $field => $values) {
            if ($field === 'city') {
                $values = array_values(array_filter($values, fn ($v) => in_array((int) $v, $this->allowedCities, true)));
                if ($values === []) {
                    continue; // a city this account may not read: the word stays unused and is reported as not understood
                }
            }
            if ($this->add($field, $this->neg ? 'not_in' : 'in', array_values(array_unique($values)))) {
                $done++;
            }
        }

        return $done > 0 ? $len : null;
    }

    /**
     * One word that is a value of several fields of a further source means one of them: the field named just before it, else
     * the first in the source's order, trades and categories last.
     *
     * @param  array<string, list<string>>  $byField
     * @return array<string, list<string>>
     */
    private function oneField(int $i, array $byField): array
    {
        foreach ([1, 2, 3] as $back) {
            $m = $this->lex->matchAt($this->t, $i - $back, ['fieldword']);
            if ($m !== null && $m['len'] === $back && ($key = $this->firstKey($m['payloads'])) !== null && isset($byField[$key])) {
                return [$key => $byField[$key]];
            }
        }
        $order = array_keys($this->dataset->fields());
        $rank = fn (string $f) => match (true) {
            $f === 'city' => -2,
            $f === 'state' => -1,
            in_array($f, AskSourceVocabulary::BROAD, true) => 1000 + array_search($f, AskSourceVocabulary::BROAD, true),
            default => (int) array_search($f, $order, true),
        };
        $keys = array_keys($byField);
        usort($keys, fn ($a, $b) => $rank($a) <=> $rank($b));

        return [$keys[0] => $byField[$keys[0]]];
    }

    /**
     * X17 (owner, 28 December 2026): "الممولة", "funded" = every project that received money, whatever its state now
     * (StatisticsService::FUNDED): the source's `funded` field, or those states where it has only a state. Beside the word "state"
     * («حالة ممول فقط», "state funded only") it is the state Financed alone, and beside another state («الممولة والمرفوضة») the
     * states of both.
     */
    private function fundedAt(int $i): ?int
    {
        $len = $this->fundedWord($i);
        if ($len === null) {
            return null;
        }
        $op = $this->neg ? 'not_in' : 'in';
        $states = fn (array $names) => array_values(array_map(fn ($n) => (string) $this->enIndex[$n][1], array_filter($names, fn ($n) => ($this->enIndex[$n][0] ?? '') === 'state')));
        if ($this->besideState($i, $len)) {
            return $this->add('state', $op, $states(['Financed'])) ? $len : null;
        }
        if ($this->has('funded') && ! $this->listedWithState($i, $len)) {
            return $this->add('funded', $op, ['funded']) ? $len : null;
        }

        return $this->add('state', $op, $states(StatisticsService::FUNDED)) ? $len : null;
    }

    /** The words "ممول", "funded" at $i, unless they belong to a longer name or to "the funder" («الجهة الممولة») or name a donor's funding. */
    private function fundedWord(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['funded']);
        if ($m === null || ($this->lex->matchAt($this->t, $i, ['entity', 'fieldword'])['len'] ?? 0) > $m['len'] || $this->fundedByAt($i) !== null) {
            return null;
        }
        $before = $this->lex->matchAt($this->t, $i - 1, ['fieldword']);

        return $before !== null && $before['len'] > 1 ? null : $m['len'];
    }

    /** Whether the word "state" (or "stage") stands beside the words at $i («حالة ممول», "state is funded", "funded state"), not as what a report groups by. */
    private function besideState(int $i, int $len): bool
    {
        $k = $i - 1;
        while (isset($this->t[$k]) && array_intersect($this->t[$k]['alts'], ['هي', 'هو', 'is', 'are', '=']) !== []) {
            $k--;
        }
        foreach ([0, 1] as $back) {
            $m = $this->lex->matchAt($this->t, $k - $back, ['fieldword']);
            if ($m !== null && $m['len'] === $back + 1 && array_intersect(['state', 'stage'], $m['payloads']) !== []) {
                return $this->lex->matchAt($this->t, $k - $back - 1, ['group']) === null;
            }
        }
        $after = $this->lex->matchAt($this->t, $i + $len, ['fieldword']);

        return $after !== null && ! AskSkeleton::isArabic($this->t[$i]['raw']) && array_intersect(['state', 'stage'], $after['payloads']) !== [];
    }

    /** Whether "and" / "or" joins the words at $i to the name of a state: together they name states, one of which a project has. */
    private function listedWithState(int $i, int $len): bool
    {
        $joins = fn (int $k) => count($this->t[$k]['alts'] ?? []) > 1 && str_starts_with(AskText::norm($this->t[$k]['raw']), 'و');
        $state = function (int $k): bool {
            foreach ($this->lex->matchAt($this->t, $k, ['entity', 'entity_en'])['payloads'] ?? [] as $p) {
                if ((is_array($p) ? $p[0] : ($this->enIndex[$p][0] ?? '')) === 'state') {
                    return true;
                }
            }

            return false;
        };
        $sep = fn (int $k) => $this->lex->matchAt($this->t, $k, ['sep'])['len'] ?? 0;
        $next = $i + $len;
        $skip = $sep($next);
        if (($skip > 0 || $joins($next)) && $state($next + $skip)) {
            return true;
        }
        $skip = $sep($i - 1);
        if ($skip === 0 && ! $joins($i)) {
            return false;
        }
        // the name before may have two words ("under review")
        foreach ([1, 2, 3] as $back) {
            $k = $i - $skip - $back;
            if (($this->lex->matchAt($this->t, $k, ['entity', 'entity_en'])['len'] ?? 0) === $back && $state($k)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the question asks for funded projects (not the state alone, not "not funded", not "funded by"): its period is then the funding's. */
    private function countsFunded(): bool
    {
        foreach ($this->t as $i => $_) {
            $len = $this->fundedWord($i);
            if ($len !== null && ! $this->besideState($i, $len) && ($this->lex->matchAt($this->t, $i - 1, ['neg']) === null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * "ممولة من كاريتاس", "funded by …", "بتمويل من …": when a donor or donor group follows, the words mean "by that donor",
     * so they are used up here without a filter of their own and the donor is read next. Without one they are left alone and
     * "ممولة" means every funded project (fundedAt()).
     */
    private function fundedByAt(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['fundedby']);

        return $m !== null && $this->donorAt($i + $m['len']) ? $m['len'] : null;
    }

    /** Whether a donor or donor group (exact name, one word of it, or its skeleton) starts at $k; nothing is used up. */
    private function donorAt(int $k): bool
    {
        if (! isset($this->t[$k]) || $this->t[$k]['used']) {
            return false;
        }
        $kinds = ['donor', 'group'];
        $m = $this->lex->matchAt($this->t, $k, ['entity']);
        foreach ($m['payloads'] ?? [] as $payload) {
            if (is_array($payload) && in_array($payload[0], $kinds, true) && $this->has($payload[0])) {
                return true;
            }
        }
        if ($m !== null) {
            return false;
        }
        [$found, $byField] = $this->partialAt($k);
        if (! $found) {
            $byField = $this->skeletonAt($k)[1];
        }

        return array_intersect(array_keys($byField), $kinds) !== [];
    }

    /** Most values one word may stand for: "كاريتاس" naming three donors selects all three; more is too vague. */
    private const MAX_HITS = 6;

    /**
     * The values one word of a long name stands for (same script, folded and stemmed, 4+ letters).
     *
     * @return array{0: bool, 1: array<string, list<string>>} whether any list has the word, and field => values (see pick())
     */
    private function partialAt(int $i): array
    {
        $hits = [];
        foreach ($this->partial as $field => $stems) {
            foreach ($this->t[$i]['alts'] as $alt) {
                if (mb_strlen($alt) >= 4 && isset($stems[$alt]) && $this->has($field) && ! $this->lex->knowsAsWord($alt)) {
                    $hits[$field] = [...($hits[$field] ?? []), ...$stems[$alt]];
                }
            }
        }

        return [$hits !== [], $this->pick($hits)];
    }

    /**
     * Keeps a word's hits only when they are in one list and at most MAX_HITS values of it; otherwise nothing is picked
     * and the word is reported as not understood.
     *
     * @param  array<string, list<string>>  $hits
     * @return array<string, list<string>>
     */
    private function pick(array $hits): array
    {
        $hits = array_map(fn ($ids) => array_values(array_unique($ids)), array_filter($hits));
        if (count($hits) !== 1 || count(reset($hits)) > self::MAX_HITS) {
            return [];
        }

        return $hits;
    }

    /**
     * A name typed in the other script («كاريتاس» for "Caritas"), compared by AskSkeleton: first the whole stored name over
     * up to four words (longest first), then one significant word of it. Only words the vocabulary does not know take part.
     * Hits follow pick(): up to MAX_HITS values of one list are all selected; more, or two lists, select nothing.
     *
     * @return array{0: int, 1: array<string, list<string>>} words used and field => values
     */
    private function skeletonAt(int $i): array
    {
        if ($this->skeletons === []) {
            return [0, []];
        }
        $words = [];
        $script = null;
        for ($k = $i; $k < $i + 4 && isset($this->t[$k]); $k++) {
            $tok = $this->t[$k];
            $s = AskSkeleton::isArabic($tok['raw']) ? 'ar' : 'lat';
            if ($tok['used'] || $tok['num'] !== null || ($script !== null && $s !== $script) || array_filter($tok['alts'], $this->lex->knows(...)) !== []) {
                break;
            }
            $script ??= $s;
            $words[] = $tok['raw'];
        }
        if ($words === []) {
            return [0, []];
        }
        $other = $script === 'ar' ? 'lat' : 'ar';
        for ($len = count($words); $len >= 1; $len--) {
            if ($len === 1 && mb_strlen(AskText::norm($words[0])) < 4) {
                break;
            }
            $keys = AskSkeleton::alternatives($words[0]);
            foreach (array_slice($words, 1, $len - 1) as $word) {
                $folds = AskSkeleton::folds($word);
                if ($folds !== []) {
                    $keys = array_merge(...array_map(fn ($k) => array_map(fn ($s) => $k.' '.$s, $folds), $keys));
                }
            }
            foreach ($len === 1 ? ['full', 'word'] : ['full'] as $level) {
                $hits = [];
                foreach ($this->skeletons as $field => $scripts) {
                    foreach ($keys as $key) {
                        if ($this->has($field) && isset($scripts[$other][$level][$key])) {
                            $hits[$field] = [...($hits[$field] ?? []), ...$scripts[$other][$level][$key]];
                        }
                    }
                }
                if ($hits !== []) {
                    $byField = $this->pick($hits);

                    return [$byField === [] ? 0 : $len, $byField];
                }
            }
        }

        // A short one-word name ("Alma" typed «ألما»): 2 consonants, a 4+ letter word, and exactly one entry in all lists.
        if (mb_strlen(AskText::norm($words[0])) >= 4) {
            $hits = [];
            foreach ($this->skeletons as $field => $scripts) {
                foreach (AskSkeleton::alternatives($words[0], AskSkeleton::MIN_SHORT) as $key) {
                    foreach ($scripts[$other]['short'][$key] ?? [] as $id) {
                        $hits[$field.':'.$id] = [$field, $id];
                    }
                }
            }
            if (count($hits) === 1) {
                [$field, $id] = reset($hits);
                if ($this->has($field)) {
                    return [1, [$field => [$id]]];
                }
            }
        }

        return [0, []];
    }

    private function payAt(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['pay']);
        if ($m === null) {
            return null;
        }
        $what = $m['payloads'][0];
        $ok = false;
        if ($this->has('status')) {
            $ok = match ($what) {
                'overdue' => $this->add('status', 'in', ['overdue']),
                'unpaid' => $this->add('status', 'not_in', ['paid']),
                default => $this->add('status', 'in', ['paid']),
            };
        }
        // loans have no payment status: late by the months, paid and unpaid by what remains
        if (! $ok && $this->extended && $this->has('months_late') && $this->has('remaining')) {
            $ok = match ($what) {
                'overdue' => $this->add('months_late', 'gt', [0]),
                'unpaid' => $this->add('remaining', 'gt', [0]),
                default => $this->add('remaining', 'between', [null, 0]),
            };
        } elseif (! $ok && $what === 'overdue' && $this->has('overdue_installments')) {
            $ok = $this->add('overdue_installments', 'gt', [0]);
        }

        return $ok ? $m['len'] : null;
    }

    /** A currency word on its own ("بالدولار", "in USD") filters the currency where the dataset has one. */
    private function currencyAt(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['currencyword']);

        return $m !== null && $this->add('currency', 'in', [$m['payloads'][0]]) ? $m['len'] : null;
    }

    private function peopleProjectsAt(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['pwith']);

        return $m !== null && $this->add('has_projects', 'in', [$m['payloads'][0]]) ? $m['len'] : null;
    }

    // ---------------------------------------------------------------- numbers and comparisons

    /** @return array{type: string, len: int, value?: float, start?: string, end?: string, year?: bool, unit?: string}|null */
    private function operandAt(int $j): ?array
    {
        if (! isset($this->t[$j])) {
            return null;
        }
        $raw = $this->t[$j]['raw'];
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) === 1 || preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/', $raw, $m) === 1 || preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $raw, $m) === 1) {
            [$y, $mo, $d] = strlen($m[1]) === 4 ? [$m[1], $m[2], $m[3]] : [$m[3], $m[2], $m[1]];
            if (checkdate((int) $mo, (int) $d, (int) $y)) {
                $date = sprintf('%04d-%02d-%02d', $y, $mo, $d);

                return ['type' => 'date', 'len' => 1, 'start' => $date, 'end' => $date];
            }
        }
        if (preg_match('/^(\d{4})-(\d{2})$/', $raw, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return ['type' => 'range', 'len' => 1] + $this->monthRange((int) $m[1], (int) $m[2]);
        }
        if (($rel = $this->lex->matchAt($this->t, $j, ['rel'])) !== null) {
            return ['type' => 'range', 'len' => $rel['len']] + $this->relRange($rel['payloads'][0]);
        }
        $month = $this->lex->matchAt($this->t, $j, ['month']);
        $monthNo = $month === null ? null : (int) $month['payloads'][0];
        if ($month !== null && $monthNo < 0) {
            $next = $this->t[$j + 1] ?? null;
            $prev = $this->lex->matchAt($this->t, $j - 1, ['tunit']);
            $monthNo = ($next !== null && $next['int'] && $next['num'] >= 1990) || ($j > 0 && $prev !== null && $prev['payloads'][0] === 'month') ? 8 : null;
        }
        if ($monthNo !== null) {
            return $this->monthOperand($j + $month['len'], $monthNo, $month['len']);
        }
        if (($unit = $this->lex->matchAt($this->t, $j, ['tunit'])) !== null && $unit['payloads'][0] === 'month' && ($this->t[$j + $unit['len']]['int'] ?? false)
            && $this->t[$j + $unit['len']]['num'] >= 1 && $this->t[$j + $unit['len']]['num'] <= 12) {
            return $this->monthOperand($j + $unit['len'] + 1, (int) $this->t[$j + $unit['len']]['num'], $unit['len'] + 1);
        }
        if (($dual = $this->dualAt($j)) !== null && $dual['payloads'][0][1] === 'project') {
            return ['type' => 'num', 'len' => $dual['len'], 'value' => 2.0, 'unit' => 'project'];
        }
        if ($this->t[$j]['num'] !== null) {
            $value = $this->t[$j]['num'];
            $len = 1;
            $mult = $this->lex->matchAt($this->t, $j + 1, ['mult']);
            if ($mult !== null) {
                $value *= (float) $mult['payloads'][0];
                $len += $mult['len'];
            }

            return ['type' => 'num', 'len' => $len, 'value' => $value, 'year' => $this->t[$j]['int'] && $mult === null && $value >= 1990 && $value <= 2100];
        }

        return null;
    }

    /** @return array{type: string, len: int, start: string, end: string} */
    private function monthOperand(int $yearAt, int $month, int $len): array
    {
        $year = $this->today->year;
        if (($this->t[$yearAt]['int'] ?? false) && $this->t[$yearAt]['num'] >= 1990 && $this->t[$yearAt]['num'] <= 2100) {
            $year = (int) $this->t[$yearAt]['num'];
            $len++;
        }

        return ['type' => 'range', 'len' => $len] + $this->monthRange($year, $month);
    }

    /** @return array{start: string, end: string} */
    private function monthRange(int $year, int $month): array
    {
        $start = CarbonImmutable::create($year, $month, 1)->startOfDay();

        return ['start' => $start->toDateString(), 'end' => $start->endOfMonth()->toDateString()];
    }

    /** @return array{start: string, end: string} */
    private function relRange(string $rel): array
    {
        $t = $this->today;
        [$a, $b] = match ($rel) {
            'this_month' => [$t->startOfMonth(), $t->endOfMonth()],
            'last_month' => [$t->subMonthNoOverflow()->startOfMonth(), $t->subMonthNoOverflow()->endOfMonth()],
            'next_month' => [$t->addMonthNoOverflow()->startOfMonth(), $t->addMonthNoOverflow()->endOfMonth()],
            'this_year' => [$t->startOfYear(), $t->endOfYear()],
            'last_year' => [$t->subYear()->startOfYear(), $t->subYear()->endOfYear()],
            'next_year' => [$t->addYear()->startOfYear(), $t->addYear()->endOfYear()],
            'this_week' => [$t->startOfWeek(), $t->endOfWeek()],
            'last_week' => [$t->subWeek()->startOfWeek(), $t->subWeek()->endOfWeek()],
            'yesterday' => [$t->subDay(), $t->subDay()],
            default => [$t, $t],
        };

        return ['start' => $a->toDateString(), 'end' => $b->toDateString()];
    }

    private function rangeAt(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['gt', 'lt', 'ge', 'le', 'between', 'from', 'after', 'before']);
        if ($m === null) {
            return null;
        }
        $kind = $m['kind'];
        $j = $i + $m['len'];
        $j = $this->pastYearWord($kind, $j);
        $a = $this->operandAt($j);
        if ($a === null) {
            return null;
        }
        $end = $j + $a['len'];
        $b = null;
        if (in_array($kind, ['between', 'from'], true)) {
            $sep = $this->lex->matchAt($this->t, $end, ['to', 'sep', 'le']);
            $at = $sep === null ? null : $this->pastYearWord($kind, $end + $sep['len']);
            $b = $at === null ? null : $this->operandAt($at);
            if ($b !== null) {
                $end = $at + $b['len'];
            } elseif ($kind === 'between' || ($a['type'] === 'num' && empty($a['year']))) {
                return null;
            }
        }
        $dateish = fn (?array $x) => $x !== null && in_array($x['type'], ['date', 'range'], true);

        if (in_array($kind, ['after', 'before'], true) || ($a['type'] !== 'num' && ! in_array($kind, ['between', 'from'], true)) || ($kind === 'le' && $dateish($a))) {
            $a = $this->asDate($a);
            if ($a === null) {
                return null;
            }

            return $this->dateCompare($kind === 'from' ? 'ge' : $kind, $a, null) ? $end - $i : null;
        }
        if (in_array($kind, ['between', 'from'], true)) {
            $yearsOnly = $a['type'] === 'num' && ! empty($a['year']) && ($b === null || ($b['type'] === 'num' && ! empty($b['year'])));
            $unitAfter = $this->lex->matchAt($this->t, $end, ['unit', 'mult']) !== null;
            if ($dateish($a) || $dateish($b) || ($yearsOnly && ! $unitAfter)) {
                $a = $this->asDate($a);
                $b2 = $b === null ? null : $this->asDate($b);
                if ($a === null || ($b !== null && $b2 === null)) {
                    return null;
                }

                return $this->dateCompare($b2 === null ? 'ge' : 'between', $a, $b2) ? $end - $i : null;
            }
            if ($a['type'] === 'num' && $b !== null && $b['type'] === 'num') {
                return $this->numeric($i, $end, 'between', $a, $b) ? $end - $i : null;
            }

            return null;
        }

        return $this->numeric($i, $end, $kind, $a, null) ? $end - $i : null;
    }

    /** "من عام 2023": the word for year between "from" and the year is passed over. */
    private function pastYearWord(string $kind, int $j): int
    {
        $unit = $kind === 'from' ? $this->lex->matchAt($this->t, $j, ['tunit']) : null;
        $next = $unit === null || $unit['payloads'][0] !== 'year' ? null : ($this->t[$j + $unit['len']] ?? null);

        return $next !== null && $next['int'] && $next['num'] >= 1990 && $next['num'] <= 2100 ? $j + $unit['len'] : $j;
    }

    /** A number that is a year becomes the year's range. @return array{type: string, start: string, end: string}|null */
    private function asDate(array $x): ?array
    {
        if ($x['type'] !== 'num') {
            return $x;
        }
        if (empty($x['year'])) {
            return null;
        }
        $y = (int) $x['value'];

        return ['type' => 'range', 'len' => $x['len'], 'start' => sprintf('%04d-01-01', $y), 'end' => sprintf('%04d-12-31', $y)];
    }

    private function dateCompare(string $kind, array $a, ?array $b): bool
    {
        $field = $this->dateField;
        if ($field === null) {
            return false;
        }

        return match ($kind) {
            'after', 'gt' => $this->add($field, 'gt', [$a['end']]),
            'before', 'lt' => $this->add($field, 'lt', [$a['start']]),
            'ge' => $this->add($field, 'between', [$a['start'], null]),
            'le' => $this->add($field, 'between', [null, $a['end']]),
            default => $this->addDate($a['start'], $b === null ? null : $b['end'], $b === null ? $a['end'] : null),
        };
    }

    /** Adds a date range; a single range uses the presets when it is exactly one. */
    private function addDate(?string $start, ?string $end, ?string $single = null): bool
    {
        $field = $this->dateField;
        if ($field === null) {
            return false;
        }
        $end ??= $single;
        if ($start !== null && $end !== null) {
            foreach (['this_month', 'this_year'] as $preset) {
                if (QuerySpec::presetRange($preset, $this->today) === [$start, $end]) {
                    return $this->add($field, 'between', [$preset]);
                }
            }
        }

        return $this->add($field, 'between', [$start, $end]);
    }

    /** Applies a number phrase to the field its unit words point to. */
    private function numeric(int $from, int $to, string $kind, array $a, ?array $b): bool
    {
        $target = $this->numericTarget($from, $to, $a['unit'] ?? null);
        if ($target === null) {
            return false;
        }
        [$field, $currency, $hints] = $target;
        $x = self::whole($a['value']);
        $y = isset($b['value']) ? self::whole($b['value']) : null;
        $ok = match ($kind) {
            'gt' => $this->add($field, 'gt', [$x]),
            'lt' => $this->add($field, 'lt', [$x]),
            'ge' => $this->add($field, 'between', [$x, null]),
            'le' => $this->add($field, 'between', [null, $x]),
            'between' => $this->add($field, 'between', [min($x, $y), max($x, $y)]),
            default => $this->dataset->field($field)->type === 'number' ? $this->add($field, 'in', [$x]) : $this->add($field, 'between', [$x, $x]),
        };
        if ($ok) {
            foreach ($hints as [$p, $len]) {
                $this->use($p, $len);
            }
            if ($currency !== null) {
                $this->add('currency', 'in', [$currency]);
            }
        }

        return $ok;
    }

    private static function whole(float $v): int|float
    {
        return floor($v) === $v && abs($v) < 1e15 ? (int) $v : $v;
    }

    /** @return array{0: string, 1: ?string, 2: list<array{0: int, 1: int}>}|null field, currency, the unit words used */
    private function numericTarget(int $from, int $to, ?string $forced): ?array
    {
        $hints = [];
        $positions = [...range(max(0, $from - 3), max(0, $from - 1)), ...range($to, $to + 2)];
        if ($from === 0) {
            $positions = range($to, $to + 2);
        }
        foreach ($positions as $p) {
            $m = $this->lex->matchAt($this->t, $p, ['unit', 'tunit']);
            if ($m !== null && ! $this->t[$p]['used']) {
                foreach ($m['payloads'] as $payload) {
                    $hints[$payload][] = [$p, $m['len']];
                }
            }
        }
        if ($forced !== null) {
            $hints[$forced][] = [$from, 0];
        }
        if ($this->extended || isset($this->numberAt[$from])) {
            return $this->sourceTarget($from, $hints);
        }
        if (! ($this->dataset->field('projects_count') !== null)) {
            unset($hints['project']);
        }
        $has = fn (string $f) => $this->dataset->field($f) !== null && $this->dataset->field($f)->filterable;
        $key = $this->dataset->key();
        $amount = $key === 'installments' ? 'amount' : 'requested_amount';
        $choice = match (true) {
            isset($hints['project']) && $has('projects_count') => ['projects_count', ['project']],
            isset($hints['age']) && $has('age') => ['age', ['age']],
            isset($hints['day']) && $has('days_overdue') => ['days_overdue', ['day']],
            isset($hints['loan']) && $has('loan_amount') => ['loan_amount', ['loan', 'usd', 'syp', 'amount']],
            isset($hints['requested']) && $has('requested_amount') => ['requested_amount', ['requested', 'usd', 'syp', 'amount']],
            (isset($hints['usd']) || isset($hints['syp']) || isset($hints['amount'])) && $has($amount) => [$amount, ['usd', 'syp', 'amount']],
            default => null,
        };
        if ($choice === null) {
            if ($hints !== [] && ! array_intersect(array_keys($hints), ['usd', 'syp', 'amount', 'requested', 'loan'])) {
                return null; // a unit the dataset has no field for (e.g. years on payments)
            }
            $default = match ($key) {
                'people' => 'age',
                'installments' => 'amount',
                default => 'requested_amount',
            };
            if (! $has($default)) {
                return null;
            }
            $choice = [$default, ['usd', 'syp', 'amount', 'requested']];
        }
        [$field, $kinds] = $choice;
        $used = [];
        $currency = null;
        foreach ($kinds as $k) {
            foreach ($hints[$k] ?? [] as [$p, $len]) {
                if ($len > 0 && ($this->t[$p]['used'] ?? false) === false) {
                    if (in_array($k, ['usd', 'syp'], true)) {
                        if ($has('currency')) {
                            $currency = strtoupper($k);
                            $used[] = [$p, $len];
                        }
                    } else {
                        $used[] = [$p, $len];
                    }
                }
            }
        }

        return [$field, $currency, $used];
    }

    /**
     * The number a phrase means in a further source: the field named before it, else what its unit points to, else the
     * source's amount.
     *
     * @param  array<string, list<array{0: int, 1: int}>>  $hints
     * @return array{0: string, 1: ?string, 2: list<array{0: int, 1: int}>}|null
     */
    private function sourceTarget(int $from, array $hints): ?array
    {
        $amount = AskSourceVocabulary::AMOUNT_FIELDS[$this->dataset->key()] ?? null;
        $money = array_intersect(array_keys($hints), ['usd', 'syp', 'amount', 'requested', 'loan']) !== [];
        $field = $this->numberAt[$from] ?? match (true) {
            isset($hints['age']) => $this->has('age') ? 'age' : ($this->has('age_at_request') ? 'age_at_request' : null),
            isset($hints['day']) => 'days_overdue',
            isset($hints['month']) => 'months_late',
            $hints === [] || $money => $amount,
            default => null,
        };
        if ($field === null || ! $this->has($field)) {
            return null;
        }
        $used = [];
        $currency = null;
        foreach ($hints as $kind => $places) {
            foreach ($places as [$p, $len]) {
                if ($len === 0 || ($this->t[$p]['used'] ?? false)) {
                    continue;
                }
                if (in_array($kind, ['usd', 'syp'], true)) {
                    if (! $this->has('currency')) {
                        continue;
                    }
                    $currency = strtoupper($kind);
                }
                $used[] = [$p, $len];
            }
        }

        return [$field, $currency, $used];
    }

    /** "المتبقي أكثر من 500", "متوسط المدفوع": a number field named before a comparison or after a sum / average word. */
    private function detectNumberFields(): void
    {
        foreach (array_keys($this->t) as $i) {
            $m = $this->t[$i]['used'] ? null : $this->lex->matchAt($this->t, $i, ['numfield']);
            if ($m === null) {
                continue;
            }
            $field = null;
            foreach ($m['payloads'] as $payload) {
                $field ??= $this->has((string) $payload) ? (string) $payload : null;
            }
            $measure = $this->lex->matchAt($this->t, $i - 1, ['measure']) !== null;
            $compared = $this->lex->matchAt($this->t, $i + $m['len'], ['gt', 'lt', 'ge', 'le', 'between']) !== null;
            if ($field === null || (! $measure && ! $compared)) {
                continue;
            }
            if ($measure) {
                $this->measureField ??= $field;
            }
            if ($compared) {
                $this->numberAt[$i + $m['len']] = $field;
            }
            $this->use($i, $m['len']);
        }
    }

    private function bareNumberAt(int $i): ?int
    {
        $a = $this->operandAt($i);
        if ($a === null || $a['type'] !== 'num') {
            return null;
        }
        $end = $i + $a['len'];
        $before = $i > 0 && ! $this->t[$i - 1]['used'] ? $this->lex->matchAt($this->t, $i - 1, ['unit']) : null;
        $hasUnit = $this->lex->matchAt($this->t, $end, ['unit']) !== null || ($before !== null && $before['payloads'][0] === 'age') || isset($a['unit']);
        if (! $hasUnit) {
            return null;
        }

        return $this->numeric($i, $end, 'eq', $a, null) ? $end - $i : null;
    }

    private function projectNumbersAt(int $i): ?int
    {
        if (! in_array($this->dataset->key(), ['projects', 'installments'], true) && ! ($this->extended && $this->dataset->field('number') !== null)) {
            return null;
        }
        $j = $i;
        $marked = false;
        while (($m = $this->lex->matchAt($this->t, $j, ['pnum'])) !== null) {
            $j += $m['len'];
            $marked = true;
        }
        $terms = [];
        while (isset($this->t[$j])) {
            $raw = $this->t[$j]['raw'];
            $term = null;
            $len = 1;
            if (preg_match('/^([a-z]{3})-?(\d{1,9})$/i', $raw, $m) === 1 && in_array(strtoupper($m[1]), $this->cityCodes, true)) {
                $term = strtoupper($m[1]).'-'.(int) $m[2];
            } elseif (preg_match('/^[a-z]{3}$/i', $raw) === 1 && in_array(strtoupper($raw), $this->cityCodes, true) && ($this->t[$j + 1]['int'] ?? false) && strlen($this->t[$j + 1]['raw']) >= 3 && strlen($this->t[$j + 1]['raw']) <= 9) {
                $term = strtoupper($raw).'-'.(int) $this->t[$j + 1]['raw'];
                $len = 2;
            } elseif ($this->t[$j]['int'] && strlen($raw) >= 3 && strlen($raw) <= 9 && $this->lex->matchAt($this->t, $j + 1, ['unit', 'mult', 'tunit']) === null) {
                $term = (string) (int) $raw;
            }
            if ($term === null) {
                break;
            }
            $terms[] = $term;
            $j += $len;
            while (($sep = $this->lex->matchAt($this->t, $j, ['sep'])) !== null && isset($this->t[$j + $sep['len']]) && $this->t[$j + $sep['len']]['num'] !== null) {
                $j += $sep['len'];
            }
        }
        if ($terms === []) {
            return null;
        }
        array_push($this->search, ...$terms);

        return $j - $i;
    }

    // ---------------------------------------------------------------- dates

    private function detectDateField(): void
    {
        $default = AskSourceVocabulary::DATE_FIELDS[$this->dataset->key()] ?? match ($this->dataset->key()) {
            'people' => 'registered',
            'installments' => 'due_on',
            default => 'request_date',
        };
        $chosen = null;
        foreach ($this->t as $i => $_) {
            $m = $this->lex->matchAt($this->t, $i, ['datefield']);
            $key = null;
            foreach ($m['payloads'] ?? [] as $payload) {
                $key ??= $this->has((string) $payload) ? (string) $payload : null;
            }
            if ($key !== null) {
                $chosen ??= $key;
                $this->use($i, $m['len']);
            }
        }
        if ($chosen === null && $this->has('fund_date') && $this->countsFunded()) {
            $default = 'fund_date'; // "الممولة في 2024": the year of the funding, not of the request
        }
        $this->dateField = $chosen ?? ($this->has($default) ? $default : null);
    }

    private function dateAt(int $i): ?int
    {
        if ($this->dateField === null) {
            return $this->extended ? $this->yearTextAt($i) : null;
        }
        // last / within N units, next N units, N units next
        $last = $this->lex->matchAt($this->t, $i, ['last']);
        if ($last !== null && $this->lex->matchAt($this->t, $i, ['rel']) === null) {
            $j = $i + $last['len'];
            [$n, $unit, $len] = $this->countUnit($j);
            if ($unit !== null && $len > 0) {
                $forward = $this->dataset->key() === 'installments' && in_array($this->t[$i]['alts'][0], [AskText::stem('خلال'), 'within'], true);

                return $this->rolling($n, $unit, $forward) ? $last['len'] + $len : null;
            }
        }
        $next = $this->lex->matchAt($this->t, $i, ['next']);
        if ($next !== null && $this->lex->matchAt($this->t, $i, ['rel']) === null) {
            [$n, $unit, $len] = $this->countUnit($i + $next['len']);
            if ($unit !== null && $len > 0) {
                return $this->rolling($n, $unit, true) ? $next['len'] + $len : null;
            }
        }
        if ($this->t[$i]['num'] !== null) {
            [$n, $unit, $len] = $this->countUnit($i);
            if ($unit !== null && $len > 0 && ($after = $this->lex->matchAt($this->t, $i + $len, ['next'])) !== null) {
                return $this->rolling($n, $unit, true) ? $len + $after['len'] : null;
            }
        }
        if ($this->dateField === 'birth_date' && $this->t[$i]['int'] && strlen($this->t[$i]['raw']) === 4 && $this->t[$i]['num'] >= 1900 && $this->t[$i]['num'] <= 2100) {
            $y = (int) $this->t[$i]['num'];

            return $this->addDate(sprintf('%04d-01-01', $y), sprintf('%04d-12-31', $y)) ? 1 : null;
        }
        $a = $this->operandAt($i);
        if ($a === null || $a['type'] === 'num' && empty($a['year'])) {
            return null;
        }
        if ($a['type'] === 'num') {
            $prev = $i > 0 ? $this->t[$i - 1] : null;
            $marker = $prev !== null && (array_intersect($prev['alts'], [AskText::stem('سنة'), AskText::stem('عام'), AskText::stem('لعام'), AskText::stem('لسنة'), AskText::stem('في'), 'in', 'year', 'of', 'during']) !== []);
            $numberMarker = $prev !== null && array_intersect($prev['alts'], [AskText::stem('رقم'), AskText::stem('ارقام'), 'number', 'numbers', 'no', AskText::stem('مشروع'), 'project']) !== [];
            $unitAfter = $this->lex->matchAt($this->t, $i + $a['len'], ['unit', 'mult']);
            $unitAfter = $unitAfter !== null && $unitAfter['payloads'][0] !== 'age';
            if ($numberMarker || $unitAfter || $a['len'] > 1 || (! $marker && $a['value'] < 2000)) {
                return null;
            }
            $a = $this->asDate($a);
        }

        return $this->addDate($a['start'], $a['end']) ? $a['len'] : null;
    }

    /** Sources that store a year or a course date as text (losses, assets, courses): a plain year is looked for in it. */
    private function yearTextAt(int $i): ?int
    {
        $t = $this->t[$i];
        if (! $t['int'] || $t['num'] < 1990 || $t['num'] > 2100) {
            return null;
        }
        foreach (['year', 'course_date'] as $field) {
            if ($this->add($field, 'contains', [$t['raw']])) {
                return 1;
            }
        }

        return null;
    }

    /** "شهرين", "مشروعين": two of a thing. The comparison form drops the ending, so the word as typed decides ("مشروع" is not two projects). */
    private function dualAt(int $j): ?array
    {
        return preg_match('/ين$/u', AskText::norm($this->t[$j]['raw'] ?? '')) === 1 ? $this->lex->matchAt($this->t, $j, ['dual']) : null;
    }

    /** @return array{0: int, 1: ?string, 2: int} count, unit (day|week|month|year) and words used from $j */
    private function countUnit(int $j): array
    {
        $dual = $this->dualAt($j);
        if ($dual !== null && $dual['payloads'][0][1] !== 'project') {
            return [2, $dual['payloads'][0][1], $dual['len']];
        }
        if (($this->t[$j]['num'] ?? null) !== null && $this->t[$j]['int']) {
            $unit = $this->lex->matchAt($this->t, $j + 1, ['tunit']);

            return $unit === null ? [0, null, 0] : [(int) $this->t[$j]['num'], $unit['payloads'][0], 1 + $unit['len']];
        }
        $unit = $this->lex->matchAt($this->t, $j, ['tunit']);

        return $unit === null ? [0, null, 0] : [1, $unit['payloads'][0], $unit['len']];
    }

    private function rolling(int $n, string $unit, bool $forward): bool
    {
        $n = max(1, $n);
        $t = $this->today;
        if ($forward) {
            $end = match ($unit) {
                'day' => $t->addDays($n),
                'week' => $t->addWeeks($n),
                'month' => $t->addMonthsNoOverflow($n),
                default => $t->addYears($n),
            };
            if ($unit === 'day' && $n === 30) {
                return $this->add($this->dateField, 'between', ['next_30_days']);
            }

            return $this->addDate($t->toDateString(), $end->toDateString());
        }
        $start = match ($unit) {
            'day' => $t->subDays($n - 1),
            'week' => $t->subWeeks($n),
            'month' => $t->subMonthsNoOverflow($n),
            default => $t->subYears($n),
        };
        if ($unit === 'day' && $n === 90) {
            return $this->add($this->dateField, 'between', ['last_90_days']);
        }

        return $this->addDate($start->toDateString(), $t->toDateString());
    }

    // ---------------------------------------------------------------- report words

    private function groupAt(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['group']);
        if ($m === null) {
            return null;
        }
        $j = $i + $m['len'];
        $first = $this->groupField($j);
        if ($first === null) {
            return null;
        }
        $this->rows ??= $first[0];
        $j += $first[1];
        // "… and by status": a second grouping becomes the columns
        $k = $j;
        if (($sep = $this->lex->matchAt($this->t, $k, ['sep'])) !== null) {
            $k += $sep['len'];
        }
        if (($again = $this->lex->matchAt($this->t, $k, ['group'])) !== null) {
            $k += $again['len'];
        }
        $second = $this->groupField($k);
        if ($second !== null && $second[0] !== $this->rows) {
            $this->columns ??= $second[0];
            $j = $k + $second[1];
        }

        return $j - $i;
    }

    /** @return array{0: string, 1: int}|null field key and words used */
    private function groupField(int $j): ?array
    {
        $groupable = $this->dataset->groupable();
        $w = $this->lex->matchAt($this->t, $j, ['fieldword']);
        if ($w !== null) {
            $key = $this->firstKey($w['payloads']);
            if ($key !== null && isset($groupable[$key])) {
                return [$key, $w['len']];
            }
        }
        $unit = $this->lex->matchAt($this->t, $j, ['tunit']);
        if ($unit !== null && $unit['payloads'][0] === 'year' && $this->dateField !== null && isset($groupable[$this->dateField])) {
            return [$this->dateField, $unit['len']];
        }

        return null;
    }

    private function measureAt(int $i): ?int
    {
        $m = $this->lex->matchAt($this->t, $i, ['measure']);
        if ($m === null) {
            return null;
        }
        $this->measure ??= (string) $m['payloads'][0];

        return $m['len'];
    }

    private function reportSpec(): ?array
    {
        if ($this->rows === null) {
            return null;
        }
        $measure = 'count';
        if (in_array($this->measure, ['sum', 'avg'], true)) {
            $field = null;
            $measurable = $this->dataset->measurable();
            foreach ($this->t as $i => $_) {
                $u = $this->lex->matchAt($this->t, $i, ['unit']);
                $p = $u['payloads'][0] ?? null;
                $field ??= match ($p) {
                    'project' => isset($measurable['projects_count']) ? 'projects_count' : null,
                    'amount', 'usd', 'syp', 'requested' => isset($measurable['amount']) ? 'amount' : null,
                    'loan' => isset($measurable['loan_amount']) ? 'loan_amount' : null,
                    default => null,
                };
            }
            if ($this->measureField !== null && isset($measurable[$this->measureField])) {
                $field = $this->measureField;
            }
            $field ??= count($measurable) === 1 ? array_key_first($measurable) : null;
            if ($field !== null) {
                $measure = $this->measure.':'.$field;
            }
        }
        [$type, $field] = array_pad(explode(':', $measure), 2, null);
        $spec = new ReportSpec($this->rows, null, $this->columns, null, $type, $field, new QuerySpec(array_values($this->filters)));
        if ($spec->errors($this->dataset) !== []) {
            $spec = new ReportSpec($this->rows, null, null, null, 'count');
            if ($spec->errors($this->dataset) !== []) {
                return null;
            }
            $measure = 'count';
            $this->columns = null;
        }

        return ['rows' => $this->rows, 'columns' => $this->columns, 'measure' => $measure];
    }

    // ---------------------------------------------------------------- result

    private function finish(): ParseResult
    {
        $unknown = [];
        foreach ($this->t as $i => $token) {
            if ($token['used']) {
                continue;
            }
            $silent = false;
            $m = $this->lex->matchAt($this->t, $i, self::SILENT);
            if ($m !== null) {
                $silent = true;
            }
            if (($u = $this->lex->matchAt($this->t, $i, ['unit'])) !== null && ! in_array($u['payloads'][0], ['usd', 'syp'], true)) {
                $silent = true;
            }
            if (! $silent && ! in_array($token['raw'], $unknown, true)) {
                $unknown[] = $token['raw'];
            }
        }

        return new ParseResult($this->dataset->key(), array_values($this->filters), implode(', ', array_values(array_unique($this->search))), $unknown, $this->reportSpec());
    }
}
