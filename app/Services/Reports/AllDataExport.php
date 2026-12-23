<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Staff\AuditLogService;
use App\Support\CityContext;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\QuerySpec;
use App\Support\SharedFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * X5.6 "All data": any mix of the sources, or all of them, as ONE file: an Excel workbook with a sheet per group and a definitions
 * sheet, or a zip of CSV files. A large file would outlast one web request, so it is prepared in short steps: each step reads some
 * rows and appends them to the group's part file; the last step packs the parts. The parts live on the private disk, belong to the
 * account that asked, are removed after the download and expire after STALE_MINUTES.
 *
 * Authorisation is the workspace's, held per group and per city: a group covers only the cities where the account holds its view
 * AND export capabilities (and the request may read). It is checked when the preparation starts, again on every step and again
 * before the download; losing a city throws the preparation away. One audit event per group is written before the first byte.
 */
final class AllDataExport
{
    public const FORMATS = ['xlsx', 'csv'];

    public const DIRECTORY = 'all-data';

    public const STALE_MINUTES = 60;

    /** Records of the base table read per query. */
    public int $chunk = 500;

    /** Data rows an Excel sheet may hold under its heading; a longer group continues on a further sheet. */
    public int $sheetRows = 1_048_575;

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private ReportQuery $reports,
        private WorkspaceListExport $lists, private StagedWorkbook $workbook, private CsvExport $csv) {}

    /** @return list<int> the cities a preview of the group covers */
    public function viewCities(WebAccount $account, Dataset $dataset): array
    {
        $ids = $this->reports->cityIds($account, $dataset);
        $context = app(CityContext::class);

        return array_values($context->active() ? array_intersect($ids, $context->cityIds()) : $ids);
    }

    /** @return list<int> the cities the group's part of a file covers */
    public function exportCities(WebAccount $account, Dataset $dataset): array
    {
        return $this->lists->cities($account, $dataset);
    }

    /** One group's rows: its base query on the given cities, narrowed by the shared filters. */
    public function query(Dataset $dataset, array $cities, array $filters): Builder
    {
        return SharedFilters::apply($dataset->query()->whereIn($dataset->cityColumn(), $cities ?: [0]), $dataset, $filters);
    }

    /**
     * @param  array<string, list<string>>  $selection  source key => columns (empty: every column)
     * @return string the token of the preparation
     */
    public function start(WebAccount $account, array $selection, array $filters, string $format): string
    {
        abort_unless(in_array($format, self::FORMATS, true), 422);
        $filters = SharedFilters::clean($filters);
        $groups = [];
        foreach (DatasetRegistry::keys() as $key) {
            if (! array_key_exists($key, $selection)) {
                continue;
            }
            $dataset = DatasetRegistry::find($key);
            $cities = $this->exportCities($account, $dataset);
            if ($cities === []) {
                $this->deny($account);
            }
            $columns = $selection[$key] === [] ? array_keys($dataset->columns()) : $selection[$key];
            abort_unless($dataset->columnErrors($columns) === [], 422);
            $groups[] = ['key' => $key, 'columns' => array_values($columns), 'cities' => $cities, 'total' => null, 'done' => 0, 'rows' => 0,
                'parts' => [], 'finished' => false];
        }
        abort_if($groups === [] || count($groups) !== count($selection), 422);

        $this->purge();
        $this->discardOf($account);
        $token = Str::random(40);
        File::ensureDirectoryExists($this->directory($token), 0700);
        $this->save($token, ['account' => $account->id, 'format' => $format, 'locale' => app()->getLocale(), 'filters' => $filters,
            'status' => 'preparing', 'groups' => $groups]);

        return $token;
    }

    /**
     * Works for about `$seconds` (always at least one unit of work), then answers how far the preparation is.
     *
     * @return array{status: string, group: ?string, finished: int, groups: int, rows: int, done: int, total: ?int}
     */
    public function step(WebAccount $account, string $token, float $seconds = 6.0): array
    {
        $state = $this->state($account, $token);
        $lock = Cache::lock('all-data:'.$token, 300);
        if (! $lock->get()) {
            return $this->progress($state);
        }
        try {
            $state = $this->state($account, $token); // as the step that held the lock left it
            $this->recheck($account, $token, $state);
            @set_time_limit(0);
            $until = microtime(true) + $seconds;
            if ($state['status'] === 'assembling') {
                $this->assemble($token, $state);
                $state['status'] = 'ready';
                $this->save($token, $state);
                // Only now: a packing step that died half-way finds its parts again.
                File::delete($this->partsOf($token, $state));
            }
            while ($state['status'] === 'preparing') {
                $index = $this->unfinished($state);
                if ($index === null) {
                    $state['status'] = 'assembling';
                    $this->save($token, $state);
                    break;
                }
                $this->advance($token, $state, $index);
                $this->save($token, $state);
                if (microtime(true) >= $until) {
                    break;
                }
            }

            return $this->progress($state);
        } finally {
            $lock->release();
        }
    }

    public function download(WebAccount $account, string $token): StreamedResponse
    {
        $state = $this->state($account, $token);
        $this->recheck($account, $token, $state);
        abort_unless($state['status'] === 'ready', 404);
        $format = $state['format'];
        $path = $this->directory($token).'/file';
        abort_unless(is_file($path), 404);
        // One download per preparation: a second request finds nothing, even while the first is still being sent.
        $sending = $path.'-sending';
        abort_unless(@rename($path, $sending), 404);

        foreach ($state['groups'] as $group) {
            $this->record($account, $state, $group);
        }
        $directory = $this->directory($token);
        $name = 'micro-all-data-'.now()->format('Ymd-His').($format === 'csv' ? '.zip' : '.xlsx');

        return new StreamedResponse(function () use ($sending, $directory) {
            try {
                $in = fopen($sending, 'rb');
                $out = fopen('php://output', 'wb');
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
            } finally {
                File::deleteDirectory($directory);
            }
        }, 200, [
            'Content-Type' => $format === 'csv' ? 'application/zip' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Content-Length' => (string) filesize($sending),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Whether the account's preparation is still there (a later one, or an hour without a touch, removes it). */
    public function exists(WebAccount $account, string $token): bool
    {
        $state = $this->read($token);

        return $state !== null && (int) $state['account'] === $account->id;
    }

    public function discard(WebAccount $account, string $token): void
    {
        $state = $this->read($token);
        if ($state !== null && (int) $state['account'] === $account->id) {
            File::deleteDirectory($this->directory($token));
        }
    }

    /** Removes preparations nobody touched for STALE_MINUTES. */
    public function purge(): void
    {
        $limit = now()->subMinutes(self::STALE_MINUTES)->getTimestamp();
        foreach ($this->tokens() as $token) {
            $state = $this->directory($token).'/state.json';
            clearstatcache(true, $state);
            if ((is_file($state) ? filemtime($state) : filemtime($this->directory($token))) < $limit) {
                File::deleteDirectory($this->directory($token));
            }
        }
    }

    // ---------------------------------------------------------------- the work

    private function unfinished(array $state): ?int
    {
        foreach ($state['groups'] as $index => $group) {
            if (! $group['finished']) {
                return $index;
            }
        }

        return null;
    }

    /** One unit of work on one group: list its records, or read the next chunk of them. */
    private function advance(string $token, array &$state, int $index): void
    {
        $locale = app()->getLocale();
        app()->setLocale($state['locale']);
        try {
            $group = &$state['groups'][$index];
            $dataset = DatasetRegistry::find($group['key']);
            $directory = $this->directory($token);
            $list = "{$directory}/g{$index}.keys";
            $fields = array_map(fn ($c) => $dataset->field($c), $group['columns']);

            if ($group['total'] === null) {
                // The records in the order the source shows them; a record that gives several rows is listed once.
                $query = $this->query($dataset, $group['cities'], $state['filters']);
                $key = $query->getModel()->getQualifiedKeyName();
                $keys = [];
                foreach ($dataset->order($query->select(DB::raw("{$key} as k")), new QuerySpec)->toBase()->cursor() as $row) {
                    $keys[(int) $row->k] = true;
                }
                File::put($list, json_encode(array_keys($keys)));
                $group['total'] = count($keys);
                $this->openPart($token, $state, $index, $fields);
            } else {
                $keys = json_decode(File::get($list), true);
                $slice = array_slice($keys, $group['done'], $this->chunk);
                if ($slice !== []) {
                    $query = $this->query($dataset, $group['cities'], $state['filters']);
                    $key = $query->getModel()->getQualifiedKeyName();
                    $query->whereIn($key, $slice);
                    $rows = $dataset->order($dataset->selectColumns($query, $group['columns']), new QuerySpec)->toBase()->get();
                    $dataset->prime($rows);
                    $this->append($token, $state, $index, $fields, $rows);
                    $group['done'] += count($slice);
                }
            }
            if ($group['done'] >= $group['total']) {
                $this->closePart($token, $state, $index);
                $group['finished'] = true;
                File::delete($list);
            }
        } finally {
            app()->setLocale($locale);
        }
    }

    /** Starts a further part (an Excel sheet or the CSV file) with the headings. */
    private function openPart(string $token, array &$state, int $index, array $fields): void
    {
        $group = &$state['groups'][$index];
        $number = count($group['parts']);
        $file = "g{$index}-{$number}.part";
        $headings = array_map(fn ($f) => $f->label(), $fields);
        $content = $state['format'] === 'csv'
            ? "\xEF\xBB\xBF".$this->csvLine($headings)
            : $this->workbook->open($headings, $state['locale'] === 'ar');
        File::put($this->directory($token).'/'.$file, $content);
        $group['parts'][] = ['file' => $file, 'rows' => 0, 'bytes' => strlen($content)];
    }

    private function closePart(string $token, array &$state, int $index): void
    {
        if ($state['format'] !== 'xlsx') {
            return;
        }
        $group = &$state['groups'][$index];
        $last = count($group['parts']) - 1;
        $this->write($token, $group['parts'][$last], $this->workbook->close());
    }

    private function append(string $token, array &$state, int $index, array $fields, iterable $rows): void
    {
        $group = &$state['groups'][$index];
        $csv = $state['format'] === 'csv';
        $numeric = array_keys(array_filter($fields, fn ($f) => $f->exportsNumber()));
        $buffer = '';
        $last = count($group['parts']) - 1;
        foreach ($rows as $row) {
            if (! $csv && $group['parts'][$last]['rows'] >= $this->sheetRows) {
                $this->write($token, $group['parts'][$last], $buffer.$this->workbook->close());
                $buffer = '';
                $this->openPart($token, $state, $index, $fields);
                $last++;
            }
            $values = array_map(fn ($f) => $f->cell($row)['export'], $fields);
            $buffer .= $csv ? $this->csvLine($values) : $this->workbook->row($values, $numeric);
            $group['parts'][$last]['rows']++;
            $group['rows']++;
        }
        $this->write($token, $group['parts'][$last], $buffer);
    }

    /** Appends to a part at the length the saved state knows, so a step that died half-way never leaves rows twice. */
    private function write(string $token, array &$part, string $content): void
    {
        $handle = fopen($this->directory($token).'/'.$part['file'], 'c+b');
        ftruncate($handle, $part['bytes']);
        fseek($handle, $part['bytes']);
        fwrite($handle, $content);
        fclose($handle);
        $part['bytes'] += strlen($content);
    }

    private function csvLine(array $values): string
    {
        $out = fopen('php://temp', 'w+b');
        fputcsv($out, array_map(fn ($v) => $this->csv->cell($v), $values), ',', '"', '', "\r\n");
        rewind($out);
        $line = stream_get_contents($out);
        fclose($out);

        return $line;
    }

    private function assemble(string $token, array $state): void
    {
        $locale = app()->getLocale();
        app()->setLocale($state['locale']);
        try {
            $directory = $this->directory($token);
            $sheets = [];
            foreach ($state['groups'] as $group) {
                $label = DatasetRegistry::find($group['key'])->label();
                foreach ($group['parts'] as $n => $part) {
                    $sheets[] = ['name' => $n === 0 ? $label : $label.' '.($n + 1), 'key' => $group['key'].($n === 0 ? '' : '-'.($n + 1)),
                        'path' => $directory.'/'.$part['file'], 'group' => $group['key']];
                }
            }
            $names = $this->workbook->sheetNames([...array_column($sheets, 'name'), __('data.definitions_sheet')]);
            $definitions = $this->definitions($state, array_combine(array_column($sheets, 'key'), array_slice($names, 0, count($sheets))));
            if ($state['format'] === 'csv') {
                $text = "\xEF\xBB\xBF".implode('', array_map(fn ($line) => $this->csvLine($line), $definitions));
                $files = ['00-definitions.csv' => ['text' => $text]];
                foreach ($sheets as $n => $sheet) {
                    $files[sprintf('%02d-%s.csv', $n + 1, str_replace('_', '-', $sheet['key']))] = ['path' => $sheet['path']];
                }
                $this->workbook->zip($directory.'/file', $files);
            } else {
                $this->workbook->save($directory.'/file', $names, array_column($sheets, 'path'), $definitions, $state['locale'] === 'ar');
            }
        } finally {
            app()->setLocale($locale);
        }
    }

    /** @return list<string> */
    private function partsOf(string $token, array $state): array
    {
        return array_merge(...array_map(fn ($group) => array_map(fn ($part) => $this->directory($token).'/'.$part['file'], $group['parts']), $state['groups']));
    }

    /** @return list<array{0: string, 1: string}> */
    private function definitions(array $state, array $sheetNames): array
    {
        $en = app()->isLocale('en');
        $comma = $en ? ', ' : '، ';
        $options = SharedFilters::options();
        $lines = [
            [__('data.def_file'), __('data.all.title')],
            [__('data.def_content'), __('data.all.content')],
            [__('data.def_date'), now()->setTimezone(AuditLogService::TIMEZONE)->format('Y-m-d H:i')],
        ];
        $conditions = [];
        foreach ($state['filters'] as $filter => $value) {
            $conditions[] = __('data.all.filter.'.$filter).': '
                .(is_array($value) ? implode($comma, array_map(fn ($v) => $options[$filter][$v] ?? $v, $value)) : $value);
        }
        $lines[] = [__('data.all.filters'), $conditions === [] ? __('data.all.no_filters') : implode(' · ', $conditions)];
        foreach ($state['groups'] as $group) {
            $dataset = DatasetRegistry::find($group['key']);
            $cities = DB::table('cities')->whereIn('id', $group['cities'])->orderBy('id')->get(['name_ar', 'name_en'])
                ->map(fn ($c) => $en ? $c->name_en : $c->name_ar)->implode($comma);
            $line = [__('data.rows', ['count' => number_format($group['rows'])]), __('data.def_cities').': '.$cities];
            if (array_diff(array_keys($state['filters']), ['city']) !== []) {
                $line[] = __('data.all.link.'.$dataset->projectLink());
            }
            if (count($group['parts']) > 1) {
                $line[] = __('data.all.split', ['count' => count($group['parts'])]);
            }
            $lines[] = [$sheetNames[$group['key']] ?? $dataset->label(), implode(' · ', $line)];
        }
        $lines[] = [__('data.def_sensitive'), __('data.def_sensitive_text')];

        return $lines;
    }

    // ---------------------------------------------------------------- checks, audit, state

    /** The account still holds every city of every group; otherwise the preparation is thrown away. */
    private function recheck(WebAccount $account, string $token, array $state): void
    {
        foreach ($state['groups'] as $group) {
            $dataset = DatasetRegistry::find($group['key']);
            if ($dataset === null || array_diff($group['cities'], $this->exportCities($account, $dataset)) !== []) {
                File::deleteDirectory($this->directory($token));
                $this->deny($account);
            }
        }
    }

    private function deny(WebAccount $account): never
    {
        $this->audit->record($account->id, 'access.denied', 'denied');
        abort(403);
    }

    private function record(WebAccount $account, array $state, array $group): void
    {
        $dataset = DatasetRegistry::find($group['key']);
        $sensitive = array_values(array_filter($group['columns'], fn ($c) => $dataset->field($c)->sensitive));
        $decision = fn (string $columns, array $personal) => implode('/', array_filter([
            'alldata:'.$group['key'], 'format:'.$state['format'], 'rows:'.$group['rows'], 'cities:'.implode('.', $group['cities']),
            $state['filters'] !== [] ? 'fields:'.implode('.', array_keys($state['filters'])) : null,
            'cols:'.$columns, $personal !== [] ? 'sensitive:'.implode('.', $personal) : null,
        ]));
        $text = $decision(implode('.', $group['columns']), $sensitive);
        if (! AccountAuditTrail::validDecision($text)) {
            // Too long for the record: the number of columns, and still every personal one.
            $text = $decision('count.'.count($group['columns']), $sensitive);
        }
        $event = $dataset->group() === '' ? $dataset->key().'.exported' : 'reports.exported';
        $this->audit->record($account->id, $event, 'succeeded', decision: $text);
    }

    /** @return array{status: string, group: ?string, finished: int, groups: int, rows: int, done: int, total: ?int} */
    private function progress(array $state): array
    {
        $index = $this->unfinished($state);
        $group = $index === null ? null : $state['groups'][$index];

        return ['status' => $state['status'], 'group' => $group['key'] ?? null,
            'finished' => count(array_filter($state['groups'], fn ($g) => $g['finished'])), 'groups' => count($state['groups']),
            'rows' => array_sum(array_column($state['groups'], 'rows')), 'done' => $group['done'] ?? 0, 'total' => $group['total'] ?? null];
    }

    private function root(): string
    {
        return Storage::disk('local')->path(self::DIRECTORY);
    }

    private function directory(string $token): string
    {
        abort_unless(preg_match('/\A[A-Za-z0-9]{40}\z/', $token) === 1, 404);

        return $this->root().'/'.$token;
    }

    /** @return list<string> */
    private function tokens(): array
    {
        if (! is_dir($this->root())) {
            return [];
        }

        return array_values(array_filter(array_map('basename', File::directories($this->root())),
            fn (string $name) => preg_match('/\A[A-Za-z0-9]{40}\z/', $name) === 1));
    }

    /** One preparation per account: a new one replaces the one before. */
    private function discardOf(WebAccount $account): void
    {
        foreach ($this->tokens() as $token) {
            $this->discard($account, $token);
        }
    }

    private function read(string $token): ?array
    {
        $path = $this->directory($token).'/state.json';
        $state = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($state) ? $state : null;
    }

    private function state(WebAccount $account, string $token): array
    {
        $state = $this->read($token);
        abort_unless($state !== null && (int) $state['account'] === $account->id, 404);

        return $state;
    }

    private function save(string $token, array $state): void
    {
        $path = $this->directory($token).'/state.json';
        File::replace($path, json_encode($state, JSON_UNESCAPED_UNICODE));
    }
}
