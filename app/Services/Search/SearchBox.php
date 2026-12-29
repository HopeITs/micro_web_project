<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Livewire\ExplorePage;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Ask\AskChips;
use App\Services\Ask\AskExamples;
use App\Services\Ask\AskLinks;
use App\Services\Ask\AskService;
use App\Services\Ask\ParseResult;
use App\Services\ProjectNumberAllocator;
use App\Services\Reports\ReportQuery;
use App\Support\ArabicSearch;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ListTitle;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\SearchTerms;
use App\Support\NewMenu;
use App\Support\Sections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * X17.3.5: what the one search box of the header shows for the typed words, best answer first. It adds no search of its own: names, numbers,
 * screens and commands come from GlobalSearch, "new" entries from NewMenu, questions from AskService (parsed on this server), and every number
 * of results is the count of the list it opens, read through that list's own source with the account's cities and rights.
 *
 * `best` is the one entry Enter opens. It is a file only when exactly one file answers: a number that is one project's whole number, or a name
 * that matches one. When several match it is the list of all of them; when a question was only partly understood there is none, so nothing is
 * opened by itself. What can be done on a project is offered only when that project alone answers a typed number, and always under it.
 */
final class SearchBox
{
    /** X17.3.6: the project files opened lately: ids only, newest first, in the server session. */
    private const RECENT = 'hc.files.recent';

    private const RECENT_KEEP = 5;

    /** From this many letters on the words are read as a question too. */
    private const ASK_FROM = 4;

    public function __construct(private GlobalSearch $search, private AskService $ask, private ReportQuery $reports, private AccountAccess $access) {}

    /**
     * `lists`: the lists that can be searched for the words when nothing was found.
     *
     * @return array{groups: list<array{key: string, label: string, items: list<array<string, mixed>>}>, best: ?string, question: ?array<string, mixed>, examples: list<string>, lists: list<string>}
     */
    public function answer(WebAccount $account, string $term, ?int $projectId): array
    {
        $term = trim($term);
        $context = $projectId === null ? null : $this->search->projectContext($account, $projectId, $term);
        $groups = ['context' => $this->keyed('context', $context['actions'] ?? [])];
        $taken = array_column($groups['context'], 'url');
        $found = $this->search->search($account, $term);
        $question = null;
        if ($term === '') {
            $groups += ['files' => $this->recent($account, $projectId), 'commands' => $this->keyed('commands', $found['commands'], $taken), 'pages' => $this->keyed('pages', $found['pages'], $taken)];

            return $this->ready($groups, $groups['context'][0]['id'] ?? null, null, $context, $this->examples($account), []);
        }

        $total = ['projects' => count($found['projects']), 'people' => count($found['people'])];
        foreach ($total as $source => $n) {
            // One row is one answer; more than one is counted as its list counts them.
            $n > 1 && $total[$source] = $this->count($account, DatasetRegistry::find($source), [], $term);
        }
        $number = ProjectNumberAllocator::parse($term) !== null;
        $exact = $number ? array_values(array_filter($found['projects'], fn (array $p) => $this->isNumber($term, (string) $p['number']))) : [];
        $only = $exact !== [] ? (count($exact) === 1 ? $exact[0] : null) : (! $number && count($found['projects']) === 1 ? $found['projects'][0] : null);

        foreach (['projects', 'people'] as $source) {
            $groups[$source] = $this->keyed($source, $found[$source]);
            $listed = $source === 'projects' && $number ? count($exact) : count($found[$source]); // a list searches whole numbers, not their beginning
            if ($listed > 1 && $total[$source] > 1) {
                $groups[$source][] = ['id' => $source.'-all', 'action' => 'openAll', 'source' => $source, 'icon' => 'search', 'title' => __('hc.cmdk_all', ['term' => $term]),
                    'count' => ListTitle::count(DatasetRegistry::find($source), $total[$source])];
            }
        }
        $groups['actions'] = count($exact) === 1 ? $this->keyed('actions', array_values(array_filter($found['commands'], fn (array $c) => ! isset($c['key']) && str_ends_with($c['title'], ' · '.$exact[0]['number']))), $taken) : [];
        $question = $this->question($account, $term);
        if ($question !== null) {
            $groups['question'] = [['id' => 'question', 'action' => 'openAsk', 'icon' => $question['report'] ? 'chart' : 'filter', 'title' => $question['title'], 'count' => $question['count'],
                'unknown' => $question['unknown']]];
        }
        $new = array_values(array_filter(NewMenu::for($account), fn (array $e) => $this->wordsMatch($term, $e['label'].' '.__('hc.cmdk_new_words'))));
        $screens = [...array_filter($found['commands'], fn (array $c) => isset($c['key'])),
            ...array_map(fn (array $e) => ['title' => $e['label'], 'meta' => __('hc.new_menu'), 'url' => $e['url'], 'icon' => $e['icon'], 'key' => 'new:'.$e['key']], $new)];
        $groups['pages'] = $this->keyed('pages', $found['pages'], $taken);
        $groups['commands'] = $this->keyed('commands', $screens, [...$taken, ...array_column($found['pages'], 'url')]);

        $best = $this->best($term, $groups, $only, $question, $total, $number);
        $lists = array_filter($groups) === [] ? array_values(array_filter(['projects', 'people'], fn (string $s) => $this->ask->allowed($account, $s))) : [];

        return $this->ready($groups, $best, $question, $context, [], $lists);
    }

    /** Remembers that a project's file was opened. */
    public static function opened(int $project): void
    {
        // One more than are shown: the file that is open now is left out of its own list.
        session([self::RECENT => array_slice(array_values(array_unique([$project, ...array_map('intval', (array) session(self::RECENT, []))])), 0, self::RECENT_KEEP + 1)]);
    }

    /** The files opened lately that the account may still see, the open one left out; their names are read now. */
    private function recent(WebAccount $account, ?int $open): array
    {
        $ids = array_values(array_diff(array_map('intval', (array) session(self::RECENT, [])), [$open]));
        if ($ids === []) {
            return [];
        }
        $en = app()->isLocale('en');
        $found = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->whereIn('p.id', $ids)->whereNull('p.deleted_at')
            ->whereIn('p.city_id', $this->access->cities($account, 'projects.view')->pluck('id')->all())
            ->get(['p.id', 'p.name', 'p.project_number', 'c.code', 'c.name_ar', 'c.name_en'])->keyBy('id');
        $files = [];
        foreach ($ids as $id) {
            if (isset($found[$id]) && count($files) < self::RECENT_KEEP) {
                $number = ProjectNumberAllocator::display((string) $found[$id]->code, (int) $found[$id]->project_number);
                $files[] = ['title' => (string) $found[$id]->name ?: $number, 'meta' => $number.' · '.($en ? $found[$id]->name_en : $found[$id]->name_ar),
                    'url' => route('projects.show', ['locale' => app()->getLocale(), 'project' => $id]), 'icon' => 'clock'];
            }
        }

        return $this->keyed('files', $files);
    }

    /** The address of the list (or the table of numbers) a question stands for; null when it stands for nothing. */
    public function questionUrl(WebAccount $account, string $term): ?string
    {
        $read = $this->read($account, $term);
        if ($read === null) {
            return null;
        }
        [$dataset, $result, $terms] = $read;
        $text = fn (array $f) => $dataset->field($f['field'])->type === 'text' || $dataset->field($f['field'])->sensitive;
        $private = array_values(array_filter($result->filters, $text));
        $plain = array_values(array_filter($result->filters, fn (array $f) => ! $text($f)));
        if ($dataset->key() === 'installments' && $result->report === null && $private === [] && $terms === '') {
            $url = AskLinks::listUrl($dataset, $plain);

            return $url === null ? null : $url.(str_contains($url, '?') ? '&' : '?').'view=all'; // the page opens on what is due now, the question asked for all
        }
        $state = fn (array $filters) => array_combine(array_column($filters, 'field'), array_map(fn (array $f) => ['op' => $f['op'], 'values' => array_map(fn ($v) => (string) $v, $f['values'])], $filters));
        $query = ['ds' => $dataset->key(), 'f' => $state($plain)];
        if ($private !== [] || $terms !== '') {
            $query['h'] = $this->handoff($dataset->key(), $terms, $state($private));
        }
        if ($result->report !== null) {
            return route('analyze', ['locale' => app()->getLocale(), ...array_filter([...$query, ...$this->table($result->report)], fn ($v) => $v !== '' && $v !== [])]);
        }

        return $this->listUrl($dataset->key(), $query);
    }

    /** The list of a source searched for the words. The words may be a name or a national number: they wait in the session, the address holds a token. */
    public function wordsUrl(WebAccount $account, string $source, string $term): ?string
    {
        if (! in_array($source, ['projects', 'people'], true) || trim($term) === '' || ! $this->ask->allowed($account, $source)) {
            return null;
        }

        return $this->listUrl($source, ['ds' => $source, 'h' => $this->handoff($source, trim($term), [])]);
    }

    private function listUrl(string $source, array $query): string
    {
        $section = Sections::sectionForSource($source);

        return route('explore.index', ['locale' => app()->getLocale(), ...array_filter(['s' => $section, ...$query], fn ($v) => $v !== null && $v !== '' && $v !== [])]);
    }

    /** The session entry the lists read on opening (ExplorePage::takeHandoff()). */
    private function handoff(string $source, string $search, array $textFilters): string
    {
        $kept = session(ExplorePage::HANDOFF_KEY, []);
        $token = Str::random(16);
        $kept = [...(is_array($kept) ? $kept : []), $token => ['source' => $source, 'search' => $search, 'textFilters' => $textFilters]];
        session([ExplorePage::HANDOFF_KEY => array_slice($kept, -ExplorePage::HANDOFF_KEEP, null, true)]);

        return $token;
    }

    // ---------------------------------------------------------------- the question

    /** @return array{0: Dataset, 1: ParseResult, 2: string}|null the source, what was understood, and the project numbers named */
    private function read(WebAccount $account, string $term): ?array
    {
        if (mb_strlen($term) < self::ASK_FROM || ProjectNumberAllocator::parse($term) !== null || preg_match('/\A[\d\s+\-]+\z/', $term) === 1) {
            return null;
        }
        $found = $this->ask->guess($account, $term);
        if ($found === null || ($found[1]->filters === [] && $found[1]->report === null)) {
            return null;
        }
        $terms = array_filter(SearchTerms::split($found[1]->search), fn (string $t) => preg_match('/\d{10,}/', $t) !== 1);

        return [DatasetRegistry::find($found[0]), $found[1], implode(', ', $terms)];
    }

    /** @return array{title: string, count: ?string, unknown: list<string>, report: bool}|null */
    private function question(WebAccount $account, string $term): ?array
    {
        $read = $this->read($account, $term);
        if ($read === null) {
            return null;
        }
        [$dataset, $result, $terms] = $read;
        $chips = array_map(fn (array $c) => ['key' => $c['field'], 'label' => $c['label'], 'summary' => $c['summary']], AskChips::for($dataset, $result->filters));
        $title = ListTitle::make($dataset, array_column($result->filters, null, 'field'), $chips, $terms);
        if (count($chips) > ListTitle::MAX_TAILS && str_starts_with($title, ListTitle::noun($dataset)) && ! $this->saysAll($title, $chips)) {
            // Too many conditions for a sentence: here they are all said, since the box has no chips.
            $title = ListTitle::noun($dataset).': '.implode(app()->isLocale('en') ? '; ' : '؛ ', array_map(fn (array $c) => $c['label'].' '.$c['summary'], $chips));
        }
        if ($result->report !== null) {
            $table = $this->table($result->report);
            $by = implode(__('lists.and'), array_filter([$dataset->field($table['rows'])?->label(), $dataset->field($table['pc'])?->label()]));

            return ['title' => __('hc.cmdk_table', ['title' => $title]).($by === '' ? '' : ' '.__('hc.cmdk_by', ['field' => $by])), 'count' => null, 'unknown' => $result->unknown, 'report' => true];
        }

        return ['title' => $title, 'count' => ListTitle::count($dataset, $this->count($account, $dataset, $result->filters, $terms)), 'unknown' => $result->unknown, 'report' => false];
    }

    private function saysAll(string $title, array $chips): bool
    {
        return ! str_contains($title, trans_choice('lists.conditions_count', count($chips), ['count' => count($chips)]));
    }

    /** The grouping of a question as the workbench's address names it (ExplorePage::askWords() reads the same shape). */
    private function table(array $report): array
    {
        $part = fn (mixed $v, string $key) => is_array($v) ? (string) ($v[$key] ?? '') : ($key === 'field' ? (string) $v : '');
        $measure = $report['measure'] ?? 'count';
        [$type, $field] = is_array($measure) ? [(string) ($measure['type'] ?? 'count'), (string) ($measure['field'] ?? '')] : [...explode(':', (string) $measure, 2), ''];

        return ['rows' => $part($report['rows'] ?? '', 'field'), 'rg' => $part($report['rows'] ?? '', 'grain'), 'pc' => $part($report['columns'] ?? '', 'field'),
            'cg' => $part($report['columns'] ?? '', 'grain'), 'm' => $type, 'mf' => $field];
    }

    /** How many rows the list shows for these conditions and words: the same source, cities and search as the list. */
    private function count(WebAccount $account, Dataset $dataset, array $filters, string $words): int
    {
        $cities = $this->reports->cityIds($account, $dataset);
        $query = $dataset->query()->whereIn($dataset->cityColumn(), $cities === [] ? [0] : $cities);
        $dataset->search($query, $words);

        return $dataset->countRows((new QuerySpec($filters))->apply($query, $dataset, [], false)->toBase());
    }

    // ---------------------------------------------------------------- order and best answer

    /** @param array<string, list<array<string, mixed>>> $groups */
    private function best(string $term, array $groups, ?array $only, ?array $question, array $total, bool $number): ?string
    {
        $id = fn (string $group, string $url) => collect($groups[$group])->firstWhere('url', $url)['id'] ?? null;
        if ($number) {
            return $only !== null ? $id('projects', $only['url']) : ($this->has($groups, 'projects', 'projects-all') ? 'projects-all' : ($groups['people'] !== [] && $groups['projects'] === [] ? $this->people($groups, $total) : null));
        }
        foreach (['pages', 'commands'] as $group) {
            foreach ($groups[$group] as $item) {
                if ($this->plain($item['title']) === $this->plain($term)) {
                    return $item['id'];
                }
            }
        }
        if ($groups['projects'] !== [] || $groups['people'] !== []) {
            if ($only !== null) {
                return count($groups['people']) <= 1 ? $id('projects', $only['url']) : $this->people($groups, $total);
            }

            return match (true) {
                $this->has($groups, 'projects', 'projects-all') => 'projects-all',
                $groups['projects'] === [] => $this->people($groups, $total),
                default => null, // several files and no list that holds them all
            };
        }
        if ($question !== null) {
            return $question['unknown'] === [] ? 'question' : null;
        }

        return $groups['context'][0]['id'] ?? $groups['pages'][0]['id'] ?? $groups['commands'][0]['id'] ?? null;
    }

    private function people(array $groups, array $total): ?string
    {
        return $this->has($groups, 'people', 'people-all') ? 'people-all' : ($total['people'] === 1 ? $groups['people'][0]['id'] : null);
    }

    private function has(array $groups, string $group, string $id): bool
    {
        return in_array($id, array_column($groups[$group], 'id'), true);
    }

    /** Whether the typed text is the whole number of this project ("1041", "DAM-1041", "dam 1041"). */
    private function isNumber(string $term, string $number): bool
    {
        [$code, $value] = ProjectNumberAllocator::parse($term);
        [$ownCode, $ownValue] = ProjectNumberAllocator::parse($number) ?? [null, null];

        return (int) $value === (int) $ownValue && ($code === null || $code === $ownCode);
    }

    /** Every typed word begins a word of the label; the Arabic article does not count. */
    private function wordsMatch(string $term, string $label): bool
    {
        $own = explode(' ', $this->plain($label));
        foreach (explode(' ', $this->plain($term)) as $word) {
            if (mb_strlen($word) < 2 || array_filter($own, fn (string $w) => str_starts_with($w, $word)) === []) {
                return false;
            }
        }

        return true;
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace(['/\s+/u', '/(?<=\s|\A)ال(?=\S{2})/u'], [' ', ''], Str::lower(ArabicSearch::fold($text))));
    }

    /** @param list<string> $without addresses already offered above */
    private function keyed(string $group, array $items, array $without = []): array
    {
        $out = [];
        foreach ($items as $item) {
            if (! in_array($item['url'], $without, true)) {
                $without[] = $item['url'];
                $out[] = ['id' => $group.'-'.count($out), ...$item];
            }
        }

        return $out;
    }

    /** @return list<string> questions the account can ask, to be pressed */
    private function examples(WebAccount $account): array
    {
        return array_slice(AskExamples::for($account, 'projects', $this->ask->cities($account, 'projects')->all()), 0, 3);
    }

    private function ready(array $groups, ?string $best, ?array $question, ?array $context, array $examples, array $lists): array
    {
        $labels = ['context' => $context === null ? '' : __('hc.cmd_this_project', ['number' => $context['number']]), 'question' => __('hc.cmdk_question')];
        $out = [];
        foreach (array_filter($groups) as $key => $items) {
            $out[] = ['key' => $key, 'label' => $labels[$key] ?? __('hc.cmdk_'.($key === 'actions' ? 'commands' : $key)), 'items' => $items];
        }
        // The group that holds the best answer comes first, and the answer first in it.
        $rank = fn (array $g) => $best !== null && in_array($best, array_column($g['items'], 'id'), true) ? 0 : 1;
        usort($out, fn (array $a, array $b) => $rank($a) <=> $rank($b));
        if (isset($out[0]) && $rank($out[0]) === 0) {
            usort($out[0]['items'], fn (array $a, array $b) => ($a['id'] === $best ? 0 : 1) <=> ($b['id'] === $best ? 0 : 1));
        }

        return ['groups' => $out, 'best' => $best, 'question' => $question, 'examples' => $examples, 'lists' => $lists];
    }
}
