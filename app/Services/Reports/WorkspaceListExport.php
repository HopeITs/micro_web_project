<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Support\CityContext;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\QuerySpec;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * X4 W2b part 2: the workspace list of a source that has no list page of its own (the search types) as an Excel or CSV file: exactly
 * the shown columns, conditions and sort, for the cities where the account holds the source's view capabilities and every export
 * capability of the search type (loans: reports and finance export), as the Search page did. Handed over by a single-use token kept
 * server-side for five minutes (a typed name never appears in an address); audited as `reports.exported` before the first byte.
 * X5.5: it also streams the family members as shown (audited as `family_members.exported`) and a search type's whole file.
 */
final class WorkspaceListExport
{
    public const TOKEN_PREFIX = 'workspace-list-export:';

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private TableExport $export) {}

    /**
     * @param  list<string>  $more  further capabilities (the relations of the conditions)
     * @return list<int>
     */
    public function cities(WebAccount $account, Dataset $dataset, array $more = []): array
    {
        $ids = $this->access->citiesWithAll($account, [...$dataset->viewCapabilities(), ...$dataset->exportCapabilities(), ...$more])
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $context = app(CityContext::class);

        return array_values($context->active() ? array_intersect($ids, $context->cityIds()) : $ids);
    }

    public function allowed(WebAccount $account, Dataset $dataset): bool
    {
        return $this->cities($account, $dataset) !== [];
    }

    /** @return int the rows the whole file would hold: the permitted cities, no condition */
    public function size(WebAccount $account, Dataset $dataset): int
    {
        $cities = $this->cities($account, $dataset);

        return $cities === [] ? 0 : (int) $dataset->query()->whereIn($dataset->cityColumn(), $cities)->toBase()->count();
    }

    /** @param  array{dataset: string, format: string, spec: array<string, mixed>, columns: list<string>, search?: string, where?: ?array}  $payload */
    public function issue(WebAccount $account, array $payload): string
    {
        $token = Str::random(40);
        Cache::put(self::TOKEN_PREFIX.$token, ['account' => $account->id, ...$payload], now()->addMinutes(5));

        return $token;
    }

    public function download(WebAccount $account, string $token): StreamedResponse
    {
        $payload = Cache::pull(self::TOKEN_PREFIX.$token);
        abort_unless(is_array($payload) && (int) ($payload['account'] ?? 0) === $account->id, 404);
        $dataset = DatasetRegistry::find((string) ($payload['dataset'] ?? ''));
        abort_if($dataset === null, 404);
        $where = $payload['where'] ?? null;
        abort_if($where !== null && Conditions::errors($dataset, $where) !== [], 422);
        $cities = $this->cities($account, $dataset, Conditions::capabilities($dataset, $where));
        if ($cities === []) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
        try {
            $spec = QuerySpec::fromArray((array) ($payload['spec'] ?? []))->validate($dataset);
            $columns = $dataset->validColumns($payload['columns'] ?? []);
        } catch (InvalidQuerySpec) {
            abort(422);
        }
        $format = TableExport::format((string) ($payload['format'] ?? 'xlsx'));
        @set_time_limit(0);
        $fields = array_map(fn ($c) => $dataset->field($c), $columns);
        $query = $dataset->search($dataset->query()->whereIn($dataset->cityColumn(), $cities), (string) ($payload['search'] ?? ''));
        $query = $spec->apply($query, $dataset, [], false);
        if ($where !== null) {
            Conditions::apply($query, $dataset, $where);
        }
        $count = (int) (clone $query)->toBase()->count();
        $sensitive = array_values(array_map(fn ($f) => $f->key, array_filter($fields, fn ($f) => $f->sensitive)));
        $event = $dataset->group() === '' ? $dataset->key().'.exported' : 'reports.exported';
        $this->audit->record($account->id, $event, 'succeeded', decision: implode('/', array_filter([
            'workspace:'.$dataset->key(), 'format:'.$format, 'rows:'.$count, 'cols:'.implode('.', $columns),
            $spec->filters !== [] ? 'fields:'.implode('.', array_unique(array_column($spec->filters, 'field'))) : null,
            $sensitive !== [] ? 'sensitive:'.implode('.', $sensitive) : null,
        ])));

        $rows = $dataset->order($dataset->selectColumns($query, $columns), new QuerySpec([], $spec->sort))->toBase();
        $lines = (function () use ($dataset, $rows, $fields) {
            foreach ($dataset->exportRows($rows) as $row) {
                yield array_map(fn ($f) => $f->cell($row)['export'], $fields);
            }
        })();
        $numeric = array_keys(array_filter($fields, fn ($f) => $f->exportsNumber()));

        return $this->export->stream($format, 'micro-'.str_replace('_', '-', $dataset->key()).'-'.now()->format('Ymd-His'),
            array_map(fn ($f) => $f->label(), $fields), $lines, array_values($numeric), app()->isLocale('ar'));
    }
}
