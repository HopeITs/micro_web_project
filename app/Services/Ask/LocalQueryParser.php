<?php

namespace App\Services\Ask;

use App\Models\City;
use App\Models\Donor;
use App\Models\DonorGroup;
use App\Models\EducationLevel;
use App\Models\FundType;
use App\Models\MaritalStatus;
use App\Models\ProjectState;
use App\Models\ProjectType;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\ProjectStatus;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The ask box's parser (X1, owner decision of 26 Nov 2026: nothing leaves the server). A plain question in Arabic or English
 * becomes a QuerySpec-shaped array and the list of words that were not understood. It is rule based and deterministic: lookup
 * values are found by name in the database (Arabic letters folded as ArabicSearch does), numbers, ages, amounts and dates by
 * patterns, and every filter is checked by QuerySpec::filterErrors() against the dataset's field registry, so a field, operator
 * or value that is not in the registry cannot be produced. Cities outside $allowedCityIds are never filtered on.
 */
final class LocalQueryParser
{
    /** field key => lookup model whose names (Arabic and English) the question may use */
    public const FAMILIES = [
        'city' => City::class, 'state' => ProjectState::class, 'project_type' => ProjectType::class, 'fund_type' => FundType::class,
        'donor' => Donor::class, 'group' => DonorGroup::class, 'marital_status' => MaritalStatus::class, 'education' => EducationLevel::class,
    ];

    /** The names the same lists have in the further sources. */
    private const SAME_AS = ['marital_status' => ['marital'], 'education' => ['education_level'], 'group' => ['donor_group']];

    /** Families where one word of a long name may stand for it when no other value has that word. */
    private const PARTIAL = ['donor', 'group', 'project_type', 'fund_type'];

    /**
     * @param  list<int>  $allowedCityIds  the cities the account may read this dataset in
     */
    public function parse(string $datasetKey, string $question, string $locale, array $allowedCityIds, ?CarbonImmutable $today = null): ParseResult
    {
        $dataset = DatasetRegistry::find($datasetKey) ?? throw new InvalidArgumentException("Unknown dataset [{$datasetKey}].");
        $allowed = array_values(array_map('intval', $allowedCityIds));
        [$lex, $enIndex, $partial, $codes, $skeletons] = $this->vocabulary($dataset);

        return (new AskScan($dataset, $lex, $enIndex, $partial, $allowed, $codes, $today ?? CarbonImmutable::today(), $skeletons))->run($question);
    }

    /**
     * @return array{0: AskLexicon, 1: array<string, array{0: string, 1: int}>, 2: array<string, array<string, list<string>>>, 3: list<string>, 4: array<string, array<string, array<string, array<string, list<string>>>>>}
     */
    private function vocabulary(Dataset $dataset): array
    {
        $lex = AskLexicon::fixed();
        $enIndex = [];
        $partial = [];
        $skeletons = [];
        $codes = City::query()->pluck('code')->map(fn ($c) => strtoupper((string) $c))->all();
        $aliases = $this->aliases();
        $abbreviations = [];

        $families = self::FAMILIES;
        if (AskSourceVocabulary::extends($dataset)) {
            foreach (self::SAME_AS as $family => $names) {
                foreach ($names as $name) {
                    $families[$name] = self::FAMILIES[$family];
                }
            }
        }

        foreach ($families as $field => $model) {
            $f = $dataset->field($field);
            if ($f === null || ! $f->filterable) {
                continue;
            }
            foreach ($model::query()->get() as $row) {
                $id = (int) $row->id;
                foreach ($this->variants((string) $row->name_ar, $field) as $phrase) {
                    $lex->add($phrase, 'entity', [$field, $id]);
                }
                foreach ($this->variants((string) ($row->name_en ?? ''), $field) as $phrase) {
                    $lex->add($phrase, 'entity', [$field, $id]);
                }
                foreach ([(string) $row->name_ar, (string) ($row->name_en ?? '')] as $name) {
                    foreach ($aliases[$field][AskText::norm($name)] ?? [] as $alias) {
                        $lex->add($alias, 'entity', [$field, $id]);
                    }
                }
                if (in_array($field, self::PARTIAL, true)) {
                    foreach ([(string) $row->name_ar, (string) ($row->name_en ?? '')] as $name) {
                        $this->addSkeletons($skeletons, $field, $name, $id);
                    }
                }
                $abbr = $field === 'donor' ? trim((string) $row->getAttribute('abbreviation')) : '';
                // An abbreviation: one Latin token of 2+ letters ("CP", "KIA"), typed on its own in any letter case. One that is
                // already a word of the vocabulary ("if", "no", a city code) or a single letter is ignored.
                if (preg_match('/^[A-Za-z][A-Za-z0-9.&]*[A-Za-z0-9]$/', $abbr) === 1 && preg_match_all('/[A-Za-z]/', $abbr) >= 2) {
                    $abbreviations[AskText::stem($abbr)][] = [$field, $id]; // added after every name, below
                    $s = AskSkeleton::fold($abbr); // typed in Arabic letters only with 3+ consonants
                    if (strlen($s) >= AskSkeleton::MIN) {
                        $skeletons[$field]['lat']['word'][$s] = array_values(array_unique([...($skeletons[$field]['lat']['word'][$s] ?? []), (string) $id]));
                    }
                }
                if ($row->name_en) {
                    $enIndex[(string) $row->name_en] ??= [$field, $id];
                }
                if ($field === 'city' && $row->code) {
                    $lex->add((string) $row->code, 'entity', [$field, $id]);
                }
                if (in_array($field, self::PARTIAL, true)) {
                    foreach ([(string) $row->name_ar, (string) ($row->name_en ?? '')] as $name) {
                        foreach (AskText::tokenize($name) as $word) {
                            $stem = AskText::stem($word);
                            if (mb_strlen($stem) >= 4) {
                                $partial[$field][$stem] = array_values(array_unique([...($partial[$field][$stem] ?? []), (string) $id]));
                            }
                        }
                    }
                }
            }
        }
        foreach ($abbreviations as $stem => $payloads) {
            if (! $lex->knows($stem)) {
                foreach ($payloads as $payload) {
                    $lex->add($stem, 'entity', $payload);
                }
            }
        }

        if ($dataset->field('state') !== null) {
            $states = ProjectState::query()->pluck('id', 'name_en');
            foreach (ProjectStatus::groups() as $group => $names) {
                $ids = array_values(array_filter(array_map(fn ($n) => $states[$n] ?? null, $names)));
                if ($ids === []) {
                    continue;
                }
                foreach (['ar', 'en'] as $loc) {
                    $label = trans('hc.path_group_'.$group, [], $loc);
                    $lex->add('مرحلة '.$label, 'entity', ['state', $ids]);
                    $lex->add($label.' stage', 'entity', ['state', $ids]);
                    $lex->add('stage '.$label, 'entity', ['state', $ids]);
                }
            }
        }

        if (AskSourceVocabulary::extends($dataset)) {
            AskSourceVocabulary::extend($dataset, $lex);
        } else {
            AskSourceVocabulary::complete($dataset, $lex, array_keys(self::FAMILIES));
        }

        return [$lex, $enIndex, $partial, $codes, $skeletons];
    }

    /**
     * The skeletons of one stored name (see AskSkeleton): the whole name ("full", word skeletons joined by a space) and each
     * significant word of it (4+ letters, 3+ consonants), kept apart by the script the name is written in.
     */
    private function addSkeletons(array &$skeletons, string $field, string $name, int $id): void
    {
        $name = trim($name);
        if ($name === '') {
            return;
        }
        $script = AskSkeleton::isArabic($name) ? 'ar' : 'lat';
        $keys = [''];
        foreach (AskText::tokenize($name) as $word) {
            if (preg_match('/^\d+$/', $word) === 1) {
                continue;
            }
            $folds = AskSkeleton::folds($word); // a Latin "ch" gives two
            if ($folds === []) {
                continue;
            }
            $next = [];
            foreach ($folds as $s) {
                foreach ($keys as $key) {
                    $next[] = ltrim($key.' '.$s);
                }
                if (mb_strlen(AskText::norm($word)) >= 4 && strlen($s) >= AskSkeleton::MIN) {
                    $skeletons[$field][$script]['word'][$s] = array_values(array_unique([...($skeletons[$field][$script]['word'][$s] ?? []), (string) $id]));
                }
            }
            $keys = array_slice(array_values(array_unique($next)), 0, 16);
        }
        foreach ($keys as $key) {
            if (! str_contains($key, ' ') && strlen($key) === AskSkeleton::MIN_SHORT) {
                $skeletons[$field][$script]['short'][$key] = array_values(array_unique([...($skeletons[$field][$script]['short'][$key] ?? []), (string) $id]));
            }
            if (strlen(str_replace(' ', '', $key)) >= AskSkeleton::MIN) {
                $skeletons[$field][$script]['full'][$key] = array_values(array_unique([...($skeletons[$field][$script]['full'][$key] ?? []), (string) $id]));
            }
        }
    }

    /**
     * Alias phrases from config/ask_aliases.php, by field and by the folded stored name they stand for.
     *
     * @return array<string, array<string, list<string>>>
     */
    private function aliases(): array
    {
        $out = [];
        foreach ((array) config('ask_aliases', []) as $field => $map) {
            foreach ((array) $map as $alias => $stored) {
                if (is_string($alias) && trim($alias) !== '' && is_string($stored) && trim($stored) !== '') {
                    $out[(string) $field][AskText::norm($stored)][] = $alias;
                }
            }
        }

        return $out;
    }

    /**
     * The phrases one stored name answers to: the name itself; "عازب/ة" as عازب and عازبة; a name joined with "or" / "أو"
     * also by each part when the family is a status list.
     *
     * @return list<string>
     */
    private function variants(string $name, string $field): array
    {
        $name = trim($name);
        if ($name === '') {
            return [];
        }
        $out = [$name];
        if (str_contains($name, '/')) {
            $base = trim(explode('/', $name)[0]);
            $out = [$base, $base.'ة', $name];
        }
        if (in_array($field, ['marital_status', 'education'], true) && preg_match('/\s(أو|or)\s/u', $name) === 1) {
            foreach (preg_split('/\s(?:أو|or)\s/u', $name) ?: [] as $part) {
                if (mb_strlen(trim($part)) >= 3) {
                    $out[] = trim($part);
                }
            }
        }

        return array_values(array_unique($out));
    }
}
