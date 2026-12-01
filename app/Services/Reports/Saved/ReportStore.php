<?php

namespace App\Services\Reports\Saved;

use App\Models\Report;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Support\Datasets\DatasetRegistry;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Saved reports of the Reports page (table `reports`, schema v1.9; docs/planning/x6-simple-ui/reports-plan.md §3).
 *
 * Every call needs an account that may open the Data page (the sidebar's `reports.view` rule: some dataset is readable in some
 * city), else 403. Only the owner updates, deletes and shares; another account reads a shared report and may copy it; a report
 * that is neither one's own nor shared answers 404. Refused input throws ValidationException on `name`, `template_key`, `params`,
 * `pages`, `lock_version` or `format`. The audit log records the report's id and which fields changed, never its text.
 */
final class ReportStore
{
    public const MAX_NAME = 160;

    public const FIRST_YEAR = 1900;

    public const LAST_YEAR = 2100;

    public const DOWNLOAD_FORMATS = ['pdf', 'pptx', 'docx', 'xlsx'];

    public function __construct(
        private AccountAccess $access,
        private AccountAuditTrail $audit,
        private ReportDefinition $definition,
    ) {}

    public function allowed(WebAccount $account): bool
    {
        return $this->cities($account) !== [];
    }

    /** @return list<int> the cities a report's parameters may name: those where the account reads at least one dataset */
    public function cities(WebAccount $account): array
    {
        $sets = [];
        foreach (DatasetRegistry::keys() as $key) {
            $capabilities = DatasetRegistry::find($key)->viewCapabilities();
            $sets[implode('|', $capabilities)] = $capabilities;
        }
        $ids = [];
        foreach ($sets as $capabilities) {
            foreach ($this->access->citiesWithAll($account, $capabilities) as $city) {
                $ids[(int) $city->id] = (int) $city->id;
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * The account's reports and those others shared, by name, without their pages and parameters.
     *
     * @return array{own: Collection<int, Report>, shared: Collection<int, Report>}
     */
    public function list(WebAccount $account): array
    {
        $this->authorize($account);
        $columns = ['id', 'account_id', 'name', 'template_key', 'is_shared', 'lock_version', 'created_at', 'updated_at'];

        return [
            'own' => Report::query()->where('account_id', $account->id)->orderBy('name')->orderBy('id')->get($columns),
            'shared' => Report::query()->where('account_id', '<>', $account->id)->where('is_shared', true)
                ->with('account:id,username')->orderBy('name')->orderBy('id')->get($columns),
        ];
    }

    public function open(WebAccount $account, int $id): OpenedReport
    {
        $visible = $this->authorize($account);
        $report = $this->readable($account, $id);
        $params = $report->params;
        $named = $params['cities'] ?? [];
        $params['cities'] = array_values(array_intersect($named, $visible));

        return new OpenedReport($report, $params, $report->account_id === $account->id,
            count($named) - count($params['cities']), $named !== [] && $params['cities'] === []);
    }

    /**
     * @param  array{cities?: list<int>, year_from?: ?int, year_to?: ?int}  $params  no cities means every city the viewer may see
     * @param  list<array<string, mixed>>  $pages  see ReportDefinition
     */
    public function create(WebAccount $account, string $name, ?string $templateKey, array $params, array $pages): Report
    {
        $visible = $this->authorize($account);
        $name = $this->name($account, $name);
        if ($templateKey !== null && preg_match('/\A[a-z][a-z0-9_.\-]{0,31}\z/', $templateKey) !== 1) {
            $this->invalid('template_key', 'template');
        }
        $params = $this->params($params, $visible);
        $this->definition->validate($pages);

        return $this->write(function () use ($account, $name, $templateKey, $params, $pages) {
            $report = $this->insert($account, $name, $templateKey, $params, $pages);
            $this->audit->record($account->id, 'reports.created', 'succeeded', decision: 'report:'.$report->id);

            return $report;
        });
    }

    /**
     * Saves over the version the editor opened; a save made meanwhile refuses this one (`lock_version`). Nothing changed saves
     * nothing.
     *
     * @param  array{name?: string, params?: array, pages?: array}  $changes
     */
    public function update(WebAccount $account, int $id, int $lockVersion, array $changes): Report
    {
        if (array_diff(array_keys($changes), ['name', 'params', 'pages']) !== []) {
            throw new InvalidArgumentException('Only the name, parameters and pages of a report change.');
        }
        $visible = $this->authorize($account);
        $this->owned($account, $id);
        if (array_key_exists('name', $changes)) {
            $changes['name'] = $this->name($account, $changes['name'], $id);
        }
        if (array_key_exists('params', $changes)) {
            $changes['params'] = $this->params($changes['params'], $visible);
        }
        if (array_key_exists('pages', $changes)) {
            $this->definition->validate($changes['pages']);
        }

        return $this->write(function () use ($account, $id, $lockVersion, $changes) {
            $report = $this->locked($account, $id);
            if ($report->lock_version !== $lockVersion) {
                $this->invalid('lock_version', 'stale');
            }
            $changed = array_filter($changes, fn ($value, $field) => $this->canonical($value) !== $this->canonical($report->{$field}), ARRAY_FILTER_USE_BOTH);
            if ($changed === []) {
                return $report;
            }
            $report->fill($changed + ['lock_version' => $lockVersion + 1])->save();
            $this->audit->record($account->id, 'reports.updated', 'succeeded', decision: 'report:'.$id,
                details: array_map(fn (string $field) => ['field' => 'report.'.$field, 'hidden' => true], array_keys($changed)));

            return $report;
        });
    }

    public function delete(WebAccount $account, int $id): void
    {
        $this->authorize($account);
        $this->owned($account, $id);
        DB::transaction(function () use ($account, $id) {
            $this->locked($account, $id)->delete();
            $this->audit->record($account->id, 'reports.deleted', 'succeeded', decision: 'report:'.$id);
        });
    }

    public function share(WebAccount $account, int $id): Report
    {
        return $this->setShared($account, $id, true);
    }

    public function unshare(WebAccount $account, int $id): Report
    {
        return $this->setShared($account, $id, false);
    }

    /**
     * A private copy of a report the account may read, keeping only the cities it may see (none left: every city it may see).
     * Without a name the source's is used, marked as a copy when the account already has it.
     */
    public function copy(WebAccount $account, int $id, ?string $name = null): Report
    {
        $visible = $this->authorize($account);
        $source = $this->readable($account, $id);
        $name = $name === null ? $this->freeName($account, $source->name) : $this->name($account, $name);
        $params = $source->params;
        $params['cities'] = array_values(array_intersect($params['cities'] ?? [], $visible));

        return $this->write(function () use ($account, $source, $name, $params) {
            $copy = $this->insert($account, $name, $source->template_key, $params, $source->pages);
            $this->audit->record($account->id, 'reports.copied', 'succeeded', decision: 'report:'.$copy->id.'/from:'.$source->id);

            return $copy;
        });
    }

    /**
     * For the export code: call before sending a file, with the saved report's id or null for one not saved. It checks that the
     * account may read the report and audits the download; per-city export permission stays the export's own check.
     */
    public function recordDownload(WebAccount $account, ?int $id, string $format): void
    {
        $this->authorize($account);
        if (! in_array($format, self::DOWNLOAD_FORMATS, true)) {
            $this->invalid('format', 'format');
        }
        if ($id !== null) {
            $this->readable($account, $id);
        }
        $this->audit->record($account->id, 'reports.downloaded', 'succeeded', decision: 'report:'.($id ?? 'unsaved').'/format:'.$format);
    }

    private function setShared(WebAccount $account, int $id, bool $shared): Report
    {
        $this->authorize($account);
        $this->owned($account, $id);

        return DB::transaction(function () use ($account, $id, $shared) {
            $report = $this->locked($account, $id);
            if ($report->is_shared === $shared) {
                return $report;
            }
            $report->fill(['is_shared' => $shared])->save();
            $this->audit->record($account->id, $shared ? 'reports.shared' : 'reports.unshared', 'succeeded', decision: 'report:'.$id,
                details: [['field' => 'report.is_shared', 'before' => ! $shared, 'after' => $shared]]);

            return $report;
        });
    }

    /** @return list<int> the account's cities */
    private function authorize(WebAccount $account): array
    {
        $cities = $this->cities($account);
        if ($cities === []) {
            $this->refuse($account);
        }

        return $cities;
    }

    private function readable(WebAccount $account, int $id): Report
    {
        $report = Report::query()->readableBy($account->id)->with('account:id,username')->find($id);
        abort_if($report === null, 404);

        return $report;
    }

    /** Called before any transaction, so the audit of a refusal is kept. */
    private function owned(WebAccount $account, int $id): void
    {
        if ($this->readable($account, $id)->account_id !== $account->id) {
            $this->refuse($account);
        }
    }

    private function locked(WebAccount $account, int $id): Report
    {
        $report = Report::query()->where('account_id', $account->id)->lockForUpdate()->find($id);
        abort_if($report === null, 404);

        return $report;
    }

    private function refuse(WebAccount $account): never
    {
        $this->audit->record($account->id, 'access.denied', 'denied');
        abort(403);
    }

    private function insert(WebAccount $account, string $name, ?string $templateKey, array $params, array $pages): Report
    {
        return Report::create([
            'account_id' => $account->id, 'name' => $name, 'template_key' => $templateKey, 'params' => $params, 'pages' => $pages,
            'is_shared' => false, 'lock_version' => 1,
        ]);
    }

    /** A transaction in which a name taken a moment ago answers like one taken before. */
    private function write(Closure $work): Report
    {
        try {
            return DB::transaction($work);
        } catch (UniqueConstraintViolationException) {
            $this->invalid('name', 'name_taken');
        }
    }

    private function name(WebAccount $account, mixed $name, ?int $ignore = null): string
    {
        $name = is_string($name) ? trim((string) preg_replace('/\s+/u', ' ', $name)) : '';
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            $this->invalid('name', 'name', ['max' => self::MAX_NAME]);
        }
        if (ContactNumberCheck::found($name)) {
            $this->invalid('name', 'contact_in_name');
        }
        if ($this->taken($account, $name, $ignore)) {
            $this->invalid('name', 'name_taken');
        }

        return $name;
    }

    private function taken(WebAccount $account, string $name, ?int $ignore = null): bool
    {
        return Report::query()->where('account_id', $account->id)->where('name', $name)
            ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore))->exists();
    }

    private function freeName(WebAccount $account, string $name): string
    {
        $candidate = $name;
        for ($n = 1; $this->taken($account, $candidate); $n++) {
            $suffix = $n === 1 ? __('report_saved.copy_suffix') : __('report_saved.copy_suffix_n', ['n' => $n]);
            $candidate = rtrim(mb_substr($name, 0, self::MAX_NAME - mb_strlen($suffix) - 1)).' '.$suffix;
        }

        return $candidate;
    }

    /**
     * @param  list<int>  $visible
     * @return array{cities: list<int>, year_from: ?int, year_to: ?int}
     */
    private function params(mixed $params, array $visible): array
    {
        if (! is_array($params) || array_diff(array_keys($params), ['cities', 'year_from', 'year_to']) !== []) {
            $this->invalid('params', 'params');
        }
        $named = $params['cities'] ?? [];
        if (! is_array($named) || ! array_is_list($named) || count($named) > 100) {
            $this->invalid('params', 'params');
        }
        $cities = [];
        foreach ($named as $city) {
            $city = $this->whole($city);
            if ($city === null || ! in_array($city, $visible, true)) {
                $this->invalid('params', 'cities');
            }
            $cities[$city] = $city;
        }
        $years = [];
        foreach (['year_from', 'year_to'] as $key) {
            $value = $params[$key] ?? null;
            $years[$key] = $value === null || $value === '' ? null : $this->whole($value);
            if ($value !== null && $value !== '' && ($years[$key] === null || $years[$key] < self::FIRST_YEAR || $years[$key] > self::LAST_YEAR)) {
                $this->invalid('params', 'years');
            }
        }
        if ($years['year_from'] !== null && $years['year_to'] !== null && $years['year_from'] > $years['year_to']) {
            $this->invalid('params', 'years');
        }

        return ['cities' => array_values($cities), ...$years];
    }

    private function whole(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && preg_match('/\A\d{1,9}\z/', $value) === 1) ? (int) $value : null;
    }

    /** A comparable form that ignores the order of object keys (MySQL reorders them in a JSON column). */
    private function canonical(mixed $value): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR);
    }

    /** @param  array<string, mixed>  $replace */
    private function invalid(string $field, string $error, array $replace = []): never
    {
        throw ValidationException::withMessages([$field => __('report_saved.errors.'.$error, $replace)]);
    }
}
