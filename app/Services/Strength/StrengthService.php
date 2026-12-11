<?php

declare(strict_types=1);

namespace App\Services\Strength;

use App\Models\ProjectStrengthAssessment as Assessment;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Applications\ApplicationService;
use App\Services\Finance\FinanceService;
use App\Services\Finance\Money;
use App\Services\People\PeopleService;
use App\Services\ProjectNumberAllocator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The project strength score (X9.3): one assessment per project, edited in place, scored by {@see StrengthScoring} from the rules in
 * config/strength.php.
 *
 * Who may do what (owner decisions of 4 December 2026): viewing and printing = whoever may see the project in its city (`projects.view`,
 * as the project page); entering and editing = an account that enters application forms, checklists or visits in the city, i.e. holds
 * `applications.manage` OR `assessments.manage` OR `visits.manage` there. No new capability. The right is checked again on every save.
 * The assessment never writes the project file: place status and debts are only suggestions for a new assessment.
 */
final class StrengthService
{
    /** Capabilities that may enter the assessment (any one of them is enough). */
    public const WRITERS = ['applications.manage', 'assessments.manage', 'visits.manage'];

    /** place_types name (asset_types.name_ar) => place_status answer; any other name gives no suggestion. */
    private const PLACE_NAMES = ['ملك' => 'owned', 'إيجار' => 'rent', 'إعارة' => 'loan', 'فروغ' => 'furoogh'];

    /** Largest amount the decimal(15,2) columns hold. */
    private const MAX_AMOUNT = '9999999999999.99';

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit) {}

    // ---------------------------------------------------------------- access

    /** The live project when the account may see it in its city; any other project is a 404 (never reveals other cities). */
    public function project(WebAccount $account, int $projectId): object
    {
        $project = DB::table('projects')->where('id', $projectId)->whereNull('deleted_at')->first();
        abort_if($project === null || ! $this->access->check($account, (int) $project->city_id, 'projects.view'), 404);

        return $project;
    }

    public function canWrite(WebAccount $account, int $city): bool
    {
        foreach (self::WRITERS as $capability) {
            if ($this->access->check($account, $city, $capability)) {
                return true;
            }
        }

        return false;
    }

    /** X9.13 (owner decision of 4 December 2026): only the system administrator deletes an assessment (`strength.delete`). */
    public function canDelete(WebAccount $account, int $city): bool
    {
        return $this->access->check($account, $city, 'strength.delete');
    }

    // ---------------------------------------------------------------- reading

    /** The stored assessment row of the project, or null. */
    /** The computed score of the project's saved assessment, or null. Callers authorize. @return ?array<string, mixed> */
    public function result(int $projectId): ?array
    {
        $row = $this->find($projectId);

        return $row === null ? null : $this->score($row);
    }

    public function find(int $projectId): ?object
    {
        return DB::table('project_strength_assessments')->where('project_id', $projectId)->whereNull('deleted_at')->first();
    }

    /**
     * What the header of the form and of the report shows, read from the project file (owner decision 5): owner name, trade, number,
     * neighbourhood and the project subtype. Never the national number or the mobile.
     *
     * @return array{number: string, owner: string, trade: string, neighbourhood: string, subtype: string, city: string, city_code: string}
     */
    public function header(object $project): array
    {
        $ar = app()->isLocale('ar');
        $pick = fn (?object $row) => $row === null ? '' : (string) (($ar ? $row->name_ar : ($row->name_en ?: $row->name_ar)) ?? '');
        $city = DB::table('cities')->where('id', $project->city_id)->first(['code', 'name_ar', 'name_en']);
        $owner = DB::table('project_applicants as a')->join('people as p', 'p.id', '=', 'a.person_id')->where('a.project_id', $project->id)->whereNull('a.deleted_at')
            ->orderByRaw('CASE WHEN a.role = ? THEN 0 ELSE 1 END', [ApplicationService::BENEFICIARY])->orderBy('a.id')->first(['p.first_name', 'p.father_name', 'p.last_name']);

        return [
            'number' => ProjectNumberAllocator::display((string) $city->code, (int) $project->project_number),
            'owner' => $owner === null ? '' : PeopleService::fullName($owner),
            'trade' => $pick($project->career_id ? DB::table('careers')->where('id', $project->career_id)->first(['name_ar', 'name_en']) : null),
            'neighbourhood' => $pick($project->street_id ? DB::table('streets')->where('id', $project->street_id)->first(['name_ar', 'name_en']) : null),
            'subtype' => $pick($project->project_subtype_id ? DB::table('project_subtypes')->where('id', $project->project_subtype_id)->first(['name_ar', 'name_en']) : null),
            'city' => $pick($city),
            'city_code' => (string) $city->code,
        ];
    }

    /**
     * Answers offered to a NEW assessment from the project file: the place status from the project's place type and the debt answer
     * and amount from the main applicant. Nothing is written to the project file.
     *
     * @return array<string, string>
     */
    public function suggestions(object|int $project): array
    {
        $project = is_int($project) ? DB::table('projects')->where('id', $project)->first() : $project;
        $out = [];
        if ($project === null) {
            return $out;
        }
        if ($project->place_type_id) {
            $name = trim((string) DB::table('asset_types')->where('id', $project->place_type_id)->value('name_ar'));
            if (isset(self::PLACE_NAMES[$name])) {
                $out['place_status'] = self::PLACE_NAMES[$name];
            }
        }
        $main = DB::table('project_applicants')->where('project_id', $project->id)->whereNull('deleted_at')
            ->orderByRaw('CASE WHEN role = ? THEN 0 ELSE 1 END', [ApplicationService::BENEFICIARY])->orderBy('id')->first(['has_debts', 'debts_amount']);
        if ($main !== null && $main->has_debts !== null) {
            if ((bool) $main->has_debts) {
                $out['debt'] = 'needs';
                $amount = Money::normalize(trim((string) $main->debts_amount));
                // Only a plain number is taken over; free text in the old field is left for the staff to read and type.
                if ($amount !== '' && preg_match('/\A[0-9]+(\.[0-9]{1,2})?\z/', $amount) === 1 && ! Money::isZero($amount)) {
                    $out['debt_amount'] = Money::canonical($amount) ?? '';
                }
            } else {
                $out['debt'] = 'no_need';
            }
        }

        return $out;
    }

    /**
     * How many OTHER projects of the same city, trade (career) and neighbourhood (street) are funded now (current state in
     * FinanceService::FUNDED). 0 when the project has no trade or no neighbourhood.
     */
    public function similarFunded(object|int $project): int
    {
        $project = is_int($project) ? DB::table('projects')->where('id', $project)->first() : $project;
        if ($project === null || $project->career_id === null || $project->street_id === null) {
            return 0;
        }
        $ids = DB::table('projects')->where('city_id', $project->city_id)->where('career_id', $project->career_id)->where('street_id', $project->street_id)
            ->where('id', '!=', $project->id)->whereNull('deleted_at')->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }
        $rows = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->whereIn('h.project_id', $ids->all())->whereNull('h.deleted_at')->orderByDesc('h.changed_on')->orderByDesc('h.id')
            ->get(['h.project_id', 'h.is_current', 's.name_en as state_en'])->groupBy('project_id');

        return $rows->filter(function ($history) {
            $current = $history->first(fn ($r) => (bool) $r->is_current) ?? $history->first();

            return in_array($current->state_en, FinanceService::FUNDED, true);
        })->count();
    }

    /**
     * The form state: the stored assessment as text, or a blank one prefilled with the suggestions. `lock_version` is 0 for a new one.
     *
     * @return array<string, string>
     */
    public function load(WebAccount $account, int $projectId): array
    {
        $project = $this->project($account, $projectId);
        $row = $this->find($projectId);
        if ($row === null) {
            return array_merge($this->blank(), $this->suggestions($project), ['lock_version' => '0']);
        }
        $state = [];
        foreach ($this->columns() as $column) {
            $value = $row->{$column};
            $state[$column] = $value === null ? '' : (in_array($column, [...Assessment::AMOUNTS, 'exchange_rate'], true) ? (string) Money::canonical($value) : (string) $value);
        }

        return $state + ['lock_version' => (string) $row->lock_version];
    }

    /** @return array<string, string> */
    public function blank(): array
    {
        $state = ['currency' => 'USD', 'exchange_rate' => ''];
        foreach (array_keys(Assessment::CHOICES) as $column) {
            $state[$column] = '';
        }
        foreach (Assessment::AMOUNTS as $column) {
            $state[$column] = '';
        }

        return $state;
    }

    /** The scored result of a stored row or of form state (null when the figures cannot be scored yet, e.g. a missing exchange rate). */
    public function score(array|object $answers): ?array
    {
        try {
            return StrengthScoring::compute((array) $answers);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    // ---------------------------------------------------------------- writing

    /**
     * Creates or updates the project's assessment. `lock_version` in $state is the version the form was loaded with (0 = no assessment
     * yet); a save over a newer one is refused.
     *
     * @param  array<string, mixed>  $state
     */
    public function save(WebAccount $account, int $projectId, array $state): object
    {
        $project = $this->project($account, $projectId);
        $city = (int) $project->city_id;
        if (! $this->canWrite($account, $city)) {
            $this->audit->record($account->id, 'access.denied', 'denied', $city);
            abort(403);
        }
        $values = $this->validated($state);
        $expected = $state['lock_version'] ?? '0';
        $expected = is_scalar($expected) && preg_match('/\A[0-9]{1,10}\z/', (string) $expected) === 1 ? (int) $expected : 0;
        $stale = fn () => throw ValidationException::withMessages(['lock_version' => __('strength.errors.stale')]);
        $now = now();

        return DB::transaction(function () use ($account, $project, $city, $values, $expected, $stale, $now) {
            $current = DB::table('project_strength_assessments')->where('project_id', $project->id)->whereNull('deleted_at')->lockForUpdate()->first();
            if (($current === null) !== ($expected === 0) || ($current !== null && (int) $current->lock_version !== $expected)) {
                $stale();
            }
            $payload = $values + ['rules_version' => (string) config('strength.rules_version'), 'updated_by_account_id' => $account->id, 'updated_at' => $now];
            // X9.13: project_id is unique, so a new assessment after a deletion takes the deleted row back with the fresh answers, a new author
            // and a lock version that continues from the deleted one.
            $deleted = $current === null ? DB::table('project_strength_assessments')->where('project_id', $project->id)->whereNotNull('deleted_at')->lockForUpdate()->first() : null;
            if ($deleted !== null) {
                $id = (int) $deleted->id;
                DB::table('project_strength_assessments')->where('id', $id)->update($payload + [
                    'deleted_at' => null, 'lock_version' => (int) $deleted->lock_version + 1, 'created_by_account_id' => $account->id, 'created_at' => $now,
                ]);
            } elseif ($current === null) {
                $id = DB::table('project_strength_assessments')->insertGetId($payload + [
                    'city_id' => $city, 'project_id' => $project->id, 'lock_version' => 1, 'created_by_account_id' => $account->id, 'created_at' => $now,
                ]);
            } else {
                $id = (int) $current->id;
                $changed = DB::table('project_strength_assessments')->where('id', $id)->where('lock_version', $expected)->update($payload + ['lock_version' => $expected + 1]);
                $changed === 1 || $stale();
            }
            $details = AccountAuditTrail::changes((array) ($current ?? []), $values + ['rules_version' => $payload['rules_version']]);
            $this->audit->record($account->id, 'strength.saved', 'succeeded', $city, subjectType: 'application_entity', subjectId: (int) $project->id, details: $details);

            return DB::table('project_strength_assessments')->where('id', $id)->first();
        });
    }

    /**
     * X9.13 (owner decision of 4 December 2026): the system administrator deletes the project's assessment. `strength.delete` is checked in the
     * project's city on every call; the row is soft-deleted (a later assessment takes it back, see save()) and `strength.deleted` is audited
     * with the answers it held as "before". `$lockVersion` is the version the page was loaded with; a newer one is refused.
     */
    public function delete(WebAccount $account, int $projectId, int $lockVersion): void
    {
        $project = $this->project($account, $projectId);
        $city = (int) $project->city_id;
        if (! $this->canDelete($account, $city)) {
            $this->audit->record($account->id, 'access.denied', 'denied', $city);
            abort(403);
        }
        DB::transaction(function () use ($account, $project, $city, $lockVersion) {
            $current = DB::table('project_strength_assessments')->where('project_id', $project->id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if($current === null, 404);
            if ((int) $current->lock_version !== $lockVersion) {
                throw ValidationException::withMessages(['lock_version' => __('strength.errors.stale')]);
            }
            $now = now();
            DB::table('project_strength_assessments')->where('id', $current->id)->update(['deleted_at' => $now, 'updated_by_account_id' => $account->id, 'updated_at' => $now]);
            $held = array_intersect_key((array) $current, array_flip([...$this->columns(), 'rules_version']));
            $details = AccountAuditTrail::changes($held, array_fill_keys(array_keys($held), null));
            $this->audit->record($account->id, 'strength.deleted', 'succeeded', $city, subjectType: 'application_entity', subjectId: (int) $project->id, details: $details);
        });
    }

    /** @return list<string> */
    private function columns(): array
    {
        return [...array_keys(Assessment::CHOICES), 'currency', 'exchange_rate', ...Assessment::AMOUNTS];
    }

    /**
     * Validates the form state into column values. Ten answers are required; amounts are at least 0 and the monthly revenue above 0;
     * a debt need requires a debt amount above 0, no need forces 0; a currency other than USD requires an exchange rate above 0.
     *
     * @return array<string, mixed>
     */
    private function validated(array $state): array
    {
        $errors = [];
        $out = [];
        $text = fn (string $key): string => is_string($state[$key] ?? null) ? trim($state[$key]) : (is_numeric($state[$key] ?? null) ? (string) $state[$key] : '');
        foreach (Assessment::CHOICES as $column => $allowed) {
            $value = $text($column);
            if (! in_array($value, $allowed, true)) {
                $errors[$column] = __('strength.errors.choose');
            }
            $out[$column] = $value;
        }
        $currency = strtoupper($text('currency'));
        if (! in_array($currency, FinanceService::CURRENCIES, true)) {
            $errors['currency'] = __('strength.errors.currency');
        }
        $out['currency'] = $currency;

        $money = function (string $key, int $scale, int $digits) use ($text, &$errors): ?string {
            $value = Money::normalize($text($key));
            if ($value === '' || ! Money::isDecimal($value, $scale) || strlen(explode('.', $value)[0]) > $digits) {
                $errors[$key] = __($value === '' ? 'strength.errors.required' : 'strength.errors.amount');

                return null;
            }

            return Money::canonical($value) ?? '0';
        };
        foreach (Assessment::AMOUNTS as $column) {
            if ($column === 'debt_amount') {
                continue;
            }
            $out[$column] = $money($column, 2, 13);
        }
        if (isset($out['monthly_revenue']) && Money::isZero($out['monthly_revenue'])) {
            $errors['monthly_revenue'] = __('strength.errors.revenue');
        }

        // Debt: a need needs an amount above zero; no need means zero.
        if (($out['debt'] ?? '') === 'no_need') {
            $out['debt_amount'] = '0';
        } else {
            $debt = Money::normalize($text('debt_amount'));
            if ($debt === '' || ! Money::isDecimal($debt, 2) || strlen(explode('.', $debt)[0]) > 13 || Money::isZero(Money::canonical($debt))) {
                $errors['debt_amount'] = __('strength.errors.debt_amount');
            }
            $out['debt_amount'] = Money::canonical($debt) ?? '0';
        }

        // The exchange rate is units of the currency per US dollar; USD needs none.
        if ($currency === 'USD') {
            $out['exchange_rate'] = null;
        } else {
            $rate = Money::normalize($text('exchange_rate'));
            if ($rate === '' || ! Money::isDecimal($rate, 4) || strlen(explode('.', $rate)[0]) > 11 || Money::isZero(Money::canonical($rate))) {
                $errors['exchange_rate'] = __('strength.errors.rate');
            }
            $out['exchange_rate'] = Money::canonical($rate) ?? null;
        }
        if ($errors === []) {
            foreach (Assessment::AMOUNTS as $column) {
                Money::compare((string) $out[$column], self::MAX_AMOUNT) <= 0 || $errors[$column] = __('strength.errors.amount');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    // ---------------------------------------------------------------- printing

    /**
     * Everything the report shows; records the print. 404 when the project has no assessment yet.
     *
     * @return array<string, mixed>
     */
    public function printable(WebAccount $account, int $projectId): array
    {
        $project = $this->project($account, $projectId);
        $row = $this->find($projectId);
        abort_if($row === null, 404);
        $result = $this->score($row);
        abort_if($result === null, 404);
        $this->audit->record($account->id, 'strength.printed', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: (int) $project->id);

        $names = fn (?int $id) => $id === null ? '' : (string) DB::table('web_accounts')->where('id', $id)->value('username');

        return [
            'project' => $project, 'header' => $this->header($project), 'row' => $row, 'result' => $result, 'similar' => $this->similarFunded($project),
            'currency' => $row->currency, 'createdBy' => $names($row->created_by_account_id === null ? null : (int) $row->created_by_account_id),
            'updatedBy' => $names($row->updated_by_account_id === null ? null : (int) $row->updated_by_account_id),
        ];
    }
}
