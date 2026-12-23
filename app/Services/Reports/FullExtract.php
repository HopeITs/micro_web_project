<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Staff\AuditLogService;
use App\Support\CityContext;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\FamilyMembersDataset;
use App\Support\Datasets\InstallmentsDataset;
use App\Support\Datasets\PeopleDataset;
use App\Support\Datasets\ProjectsDataset;
use App\Support\Datasets\QuerySpec;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * X4 W2 "download everything" (owner, 28 Nov 2026: no place to download all application forms or all families). One file per extract,
 * every row and every column the account may read, for the cities where it holds the extract's view AND export capabilities (and,
 * on a request, only the cities the request may read). Sensitive columns are included for those accounts, marked in the audit, as on
 * the lists (owner decision 28 Nov 2026). Audited before the first byte. The Excel file carries a "Definitions" sheet: what the file
 * holds, the cities, the date of extraction and how each count is made.
 *
 *   applications  every application form, one row per project (ApplicationDetailsExport: every field, each internal table as a cell)
 *   families      every family member with their household (FamilyMembersDataset)
 *   projects      every project (ProjectsDataset, all columns)
 *   people        every person (PeopleDataset, all columns)
 *   payments      every instalment (InstallmentsDataset, all columns; finance.export)
 */
final class FullExtract
{
    public const DATASETS = [
        'families' => FamilyMembersDataset::class,
        'projects' => ProjectsDataset::class,
        'people' => PeopleDataset::class,
        'payments' => InstallmentsDataset::class,
    ];

    public const KEYS = ['applications', 'families', 'projects', 'people', 'payments'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private TableExport $export, private ApplicationDetailsExport $details) {}

    /** @return list<string> the extracts the account may download, in order */
    public function available(WebAccount $account): array
    {
        return array_values(array_filter(self::KEYS, fn (string $key) => $this->allowed($account, $key)));
    }

    public function allowed(WebAccount $account, string $key): bool
    {
        if ($key === 'applications') {
            return $this->details->canExport($account);
        }
        $dataset = self::dataset($key);

        return $dataset !== null && $this->cities($account, $dataset) !== [];
    }

    public static function dataset(string $key): ?Dataset
    {
        $class = self::DATASETS[$key] ?? null;

        return $class === null ? null : new $class;
    }

    /** @return list<int> where the account holds every view capability of the dataset and its export capability (narrowed by the request) */
    public function cities(WebAccount $account, Dataset $dataset): array
    {
        $ids = $this->access->citiesWithAll($account, [...$dataset->viewCapabilities(), $dataset->exportCapability()])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $context = app(CityContext::class);

        return array_values($context->active() ? array_intersect($ids, $context->cityIds()) : $ids);
    }

    /** @return int|null rows the extract would hold now (null for the application forms, counted when downloaded) */
    public function size(WebAccount $account, string $key): ?int
    {
        $dataset = self::dataset($key);
        if ($dataset === null) {
            return null;
        }
        $cities = $this->cities($account, $dataset);

        return $cities === [] ? 0 : (int) $dataset->query()->whereIn($dataset->cityColumn(), $cities)->toBase()->count();
    }

    public function download(WebAccount $account, string $key, string $format): StreamedResponse
    {
        abort_unless(in_array($key, self::KEYS, true), 404);
        $format = TableExport::format($format);
        @set_time_limit(0); // a full extract streams every row; the request must not stop half-way through the file
        $name = 'micro-'.$key.'-'.now()->format('Ymd-His');

        if ($key === 'applications') {
            [$headings, $rows, $count] = $this->details->export($account, []);

            return $this->export->stream($format, $name, $headings, $rows, [], app()->isLocale('ar'), $this->definitions($key, $count, []));
        }

        $dataset = self::dataset($key);
        $cities = $this->cities($account, $dataset);
        if ($cities === []) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
        $columns = array_keys($dataset->columns());
        $fields = array_map(fn ($c) => $dataset->field($c), $columns);
        $query = $dataset->query()->whereIn($dataset->cityColumn(), $cities);
        $count = (int) (clone $query)->toBase()->count();
        $sensitive = array_values(array_map(fn ($f) => $f->key, array_filter($fields, fn ($f) => $f->sensitive)));
        $this->audit->record($account->id, $dataset->key().'.exported', 'succeeded', decision: implode('/', array_filter([
            'export:'.$dataset->key(), 'extract:full', 'format:'.$format, 'rows:'.$count, 'cols:'.implode('.', $columns),
            $sensitive !== [] ? 'sensitive:'.implode('.', $sensitive) : null,
        ])));

        $query = $dataset->order($dataset->selectColumns($query, $columns), new QuerySpec)->toBase();
        $rows = (function () use ($dataset, $query, $fields) {
            foreach ($dataset->exportRows($query) as $row) {
                yield array_map(fn ($f) => $f->cell($row)['export'], $fields);
            }
        })();
        $numeric = array_keys(array_filter($fields, fn ($f) => $f->exportsNumber()));

        return $this->export->stream($format, $name, array_map(fn ($f) => $f->label(), $fields), $rows, array_values($numeric), app()->isLocale('ar'),
            $this->definitions($key, $count, $cities));
    }

    /** @return list<array{0: string, 1: string}> the lines of the Definitions sheet */
    private function definitions(string $key, int $count, array $cities): array
    {
        $en = app()->isLocale('en');
        $names = $cities === [] ? __('data.all_permitted_cities')
            : DB::table('cities')->whereIn('id', $cities)->orderBy('id')->get(['name_ar', 'name_en'])->map(fn ($c) => $en ? $c->name_en : $c->name_ar)->implode('، ');

        return [
            [__('data.def_file'), __('data.extract.'.$key)],
            [__('data.def_content'), __('data.extract_hint.'.$key)],
            [__('data.def_rows'), number_format($count)],
            [__('data.def_cities'), $names],
            [__('data.def_date'), now()->setTimezone(AuditLogService::TIMEZONE)->format('Y-m-d H:i')],
            [__('hc.reach_projects'), __('hc.reach_projects_def')],
            [__('hc.reach_beneficiaries'), __('hc.reach_beneficiaries_def')],
            [__('hc.reach_reached'), __('hc.reach_reached_def')],
            [__('data.def_sensitive'), __('data.def_sensitive_text')],
        ];
    }
}
