<?php

namespace App\Support\Datasets;

use App\Models\ProjectStrengthAssessment as Assessment;
use App\Services\ProjectNumberAllocator;
use App\Services\Reports\ProjectReportFilters;
use App\Services\Reports\Search\SearchMode;
use App\Services\Staff\AuditLogService;
use App\Services\Strength\StrengthListQuery;
use App\Services\Strength\StrengthScoring;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use WeakMap;

/**
 * X9.5: the project strength assessments (the Strength scores list, StrengthListQuery) as a source of the data page, one row per assessment,
 * read where the account holds `projects.view` (the list's rule) and exported where it also holds `reports.export`. National number and
 * mobile are never offered.
 *
 * The score, the status and the net monthly profit are not stored: they are worked out per row with StrengthScoring::compute from the
 * stored answers (selected through `with`), like the list does. So they are shown and exported, but cannot be filtered, sorted, grouped or
 * summed here; the Strength scores list keeps its status tabs for that. Every stored answer and amount is a normal field (filter, sort,
 * group; amounts summed per currency). A row that cannot be scored (no exchange rate) has those three cells empty.
 *
 * Not a desktop search type (no SearchMode); it extends SearchTypeDataset so the workspace streams its export, as the Kobo source.
 * Aliases: project_strength_assessments (the base, unaliased so CityScope and soft deletes qualify), pr (project), ci (city),
 * ua (account that last updated), bp (the project's beneficiary).
 */
final class StrengthSearchDataset extends SearchTypeDataset
{
    private const T = 'project_strength_assessments';

    /** @var WeakMap<object, array{score: ?float, status: ?string, profit: ?float}>|null scored rows, so the three cells compute once per row */
    private static ?WeakMap $scored = null;

    public function mode(): string
    {
        return 'strength';
    }

    public function label(): string
    {
        return (string) __('data.source_label.search_strength');
    }

    public function searchMode(): SearchMode
    {
        throw new LogicException('The strength source is not a Search page type.');
    }

    public function group(): string
    {
        return 'applications';
    }

    public function viewCapabilities(): array
    {
        return ['projects.view'];
    }

    public function exportCapabilities(): array
    {
        return ['reports.export'];
    }

    public function cityColumn(): string
    {
        return self::T.'.city_id';
    }

    public function currencyField(): ?string
    {
        return 'currency';
    }

    /** The count only: amounts of different assessments are not a meaningful total for the head of the page. */
    public function kpiMoney(): ?array
    {
        return [];
    }

    /** ua on its id. */
    protected function optionalJoins(): array
    {
        return [...parent::optionalJoins(), 'ua'];
    }

    public function query(): Builder
    {
        $role = ProjectReportFilters::BENEFICIARY_ROLE;
        $applicant = DB::table('project_applicants as pa')->join('people as pp', 'pp.id', '=', 'pa.person_id')->whereNull('pa.deleted_at')->whereNull('pp.deleted_at')
            ->select('pa.project_id')->selectRaw("COALESCE(MIN(CASE WHEN pa.role = '{$role}' THEN pa.id END), MIN(pa.id)) as applicant_id")->groupBy('pa.project_id');

        return Assessment::query()
            ->join('projects as pr', fn ($j) => $j->on('pr.id', '=', self::T.'.project_id')->whereNull('pr.deleted_at'))
            ->join('cities as ci', 'ci.id', '=', self::T.'.city_id')
            ->leftJoin('web_accounts as ua', 'ua.id', '=', self::T.'.updated_by_account_id')
            ->leftJoinSub($applicant, 'bap', 'bap.project_id', '=', 'pr.id')
            ->leftJoin('project_applicants as ba', 'ba.id', '=', 'bap.applicant_id')
            ->leftJoin('people as bp', 'bp.id', '=', 'ba.person_id');
    }

    /** @return array<string, string> alias => column: every stored answer the score needs */
    private static function answers(): array
    {
        $out = [];
        foreach ([...array_keys(Assessment::CHOICES), 'currency', 'exchange_rate', ...Assessment::AMOUNTS] as $column) {
            $out['row_sa_'.$column] = self::T.'.'.$column;
        }

        return $out;
    }

    /** @return array{score: ?float, status: ?string, profit: ?float} the row's computed score, status and net monthly profit */
    public static function scored(object $row): array
    {
        self::$scored ??= new WeakMap;
        if (isset(self::$scored[$row])) {
            return self::$scored[$row];
        }
        $answers = [];
        foreach (array_keys(self::answers()) as $alias) {
            $answers[substr($alias, 7)] = $row->{$alias} ?? null;
        }
        try {
            $result = StrengthScoring::compute($answers);
            $out = ['score' => round((float) $result['total'], 1), 'status' => (string) $result['status'],
                'profit' => $result['financials']['monthlyNetProfit'] === null ? null : round((float) $result['financials']['monthlyNetProfit'], 2)];
        } catch (InvalidArgumentException) {
            $out = ['score' => null, 'status' => null, 'profit' => null];
        }

        return self::$scored[$row] = $out;
    }

    private static function choices(string $column): \Closure
    {
        $group = $column === 'profession_type' ? 'profession' : $column;

        return fn () => array_combine(Assessment::CHOICES[$column], array_map(fn ($v) => (string) __("strength.options.{$group}.{$v}"), Assessment::CHOICES[$column]));
    }

    protected function define(): array
    {
        $t = self::T;
        [$beneficiary, $father, $career, $city] = $this->projectFields('project', ['beneficiary', 'father', 'career', 'city']);
        $tones = ['excellent' => 'ok', 'good' => 'info', 'fair' => 'warn', 'weak' => 'warn', 'rejected' => 'danger'];
        $number = fn (?float $v, int $digits) => $v === null ? ['text' => '', 'export' => null] : ['text' => number_format($v, $digits), 'export' => (string) ($v + 0)];

        $fields = [
            new Field('number', 'search.columns.number', 'number', 'pr.project_number', with: ['row_city_code' => 'ci.code', 'row_project_id' => 'pr.id'],
                cell: fn (object $row) => [
                    'text' => ProjectNumberAllocator::display((string) $row->row_city_code, (int) $row->col_number),
                    'href' => route('strength.show', ['locale' => app()->getLocale(), 'project' => $row->row_project_id]), 'ltr' => false, 'class' => 'hc-pnum',
                ]),
            $beneficiary,
            $father,
            $career->withSql('pr.career_id'),
            new Field('neighbourhood', 'strength.list.neighbourhood', 'lookup', 'pr.street_id', groupable: true, options: self::names('streets')),
            $city->withSql("{$t}.city_id"),
            new Field('score', 'strength.list.score', 'number', 'NULL', filterable: false, sortable: false, with: self::answers(), exportNumber: true,
                cell: fn (object $row) => $number(self::scored($row)['score'], 1)),
            new Field('status', 'strength.list.status', 'enum', 'NULL', filterable: false, sortable: false, with: self::answers(),
                options: fn () => array_combine(StrengthListQuery::STATUSES, array_map(fn ($s) => (string) __('strength.status.'.$s), StrengthListQuery::STATUSES)),
                cell: function (object $row) use ($tones) {
                    $status = self::scored($row)['status'];

                    return $status === null ? ['text' => ''] : ['text' => (string) __('strength.status.'.$status), 'badge' => true, 'tone' => $tones[$status] ?? null];
                }),
            new Field('profit', 'strength.list.profit', 'money', 'NULL', filterable: false, sortable: false, with: self::answers(), exportNumber: true,
                cell: fn (object $row) => $number(self::scored($row)['profit'], 2) + ['ltr' => true]),
            new Field('currency', 'strength.list.currency', 'enum', "{$t}.currency", groupable: true, options: fn () => ['USD' => 'USD', 'SYP' => 'SYP']),
            new Field('exchange_rate', 'strength.columns.exchange_rate', 'number', "{$t}.exchange_rate"),
        ];
        foreach (Assessment::AMOUNTS as $amount) {
            $fields[] = new Field($amount, 'strength.columns.'.$amount, 'money', "{$t}.{$amount}", aggregatable: true);
        }
        foreach (array_keys(Assessment::CHOICES) as $column) {
            $fields[] = new Field($column, 'strength.columns.'.$column, 'enum', "{$t}.{$column}", groupable: true, options: self::choices($column));
        }

        return [
            ...$fields,
            new Field('version', 'strength.list.version', 'text', "{$t}.rules_version"),
            // Stored in UTC, shown in local time as the list and the audit log do.
            new Field('updated', 'strength.list.updated', 'date', "{$t}.updated_at", groupable: true,
                cell: fn (object $row) => ['text' => $row->col_updated === null ? '' : CarbonImmutable::parse((string) $row->col_updated, 'UTC')
                    ->setTimezone(AuditLogService::TIMEZONE)->format('Y-m-d H:i')]),
            new Field('by', 'strength.list.by', 'text', 'ua.username'),
        ];
    }

    /** The Strength scores list's columns. */
    public function defaultColumns(): array
    {
        return ['number', 'beneficiary', 'career', 'neighbourhood', 'city', 'score', 'status', 'profit', 'currency', 'version', 'updated', 'by'];
    }

    protected function rowSelect(): array
    {
        return [self::T.'.id as id'];
    }

    /** The list's order: city, then project number. */
    protected function defaultOrder(Builder $query): void
    {
        $query->orderBy('ci.code')->orderBy('pr.project_number');
    }

    public function projectColumn(): ?string
    {
        return 'pr.id';
    }
}
