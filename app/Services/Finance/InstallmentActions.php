<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use App\Services\Staff\ProjectNotices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * X15 (owner, 17 Dec 2026): what happens to one instalment of a loan, without retyping the grid — postpone (optionally shifting the later
 * ones), waive (a compensating instalment goes to the end), cancel (optionally compensated), part payment, advance payment, rebuild the
 * unpaid part and append a group. Waived and canceled rows stay in the history (`adjustment`), are never late and never counted.
 * Every action runs under the project row lock with the page version, needs `finance.manage`, keeps the payment notices in step and is audited.
 */
final class InstallmentActions
{
    public function __construct(private FinanceService $finance, private ProjectNotices $notices, private AccountAuditTrail $audit) {}

    /** Runs one action on the locked loan. $fn receives (project, loan, rows) and returns the audit event and its details. */
    private function run(WebAccount $account, int $projectId, string $version, callable $fn): void
    {
        $this->finance->writable($account, $projectId);
        DB::transaction(function () use ($account, $projectId, $version, $fn) {
            [$project, , $current, $loan, $rows] = $this->finance->begin($projectId, $version);
            $loan === null && $this->finance->fail('rows', 'no_loan');
            $refusal = $this->finance->ineligible($current, $project->donor_id);
            $refusal !== null && $this->finance->fail('rows', 'ineligible_'.$refusal);
            [$event, $details] = $fn($project, $loan, $rows, $current);
            if ($details !== []) {
                $this->audit->record($account->id, $event, 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: $projectId, details: $details);
            }
        });
    }

    /** A row that can still be changed: it exists, is not paid and is not waived or canceled. */
    private function open(Collection $rows, int $id): object
    {
        $row = $rows->firstWhere('id', $id);
        $row === null && $this->finance->fail('rows', 'row_missing');
        $row->is_paid && $this->finance->fail('rows', 'installment_paid');
        $row->adjustment !== null && $this->finance->fail('rows', 'installment_adjusted');

        return $row;
    }

    private function label(Collection $rows, object $row): string
    {
        $position = $rows->whereNull('adjustment')->values()->search(fn ($r) => $r->id === $row->id);

        return '#'.($position === false ? $row->id : $position + 1).' '.$row->amount.' · '.$row->due_on;
    }

    /** The latest due date among the rows that are still payable (the end of the schedule), or null. */
    private function lastDue(Collection $rows, ?int $except = null): ?string
    {
        return $rows->whereNull('adjustment')->reject(fn ($r) => $r->id === $except)->pluck('due_on')->filter()->max();
    }

    /** Adds the compensating instalment of a waived or canceled one at the end of the schedule. $nth: 1 for the first compensation of a loan in one operation. */
    public function addMakeup(object $project, object $loan, object $origin, ?string $lastDue, ?int $waiverId, ?int $sender, int $nth = 1): int
    {
        $base = max(array_filter([$lastDue, $origin->due_on])) ?: now()->toDateString();
        $due = CarbonImmutable::parse($base)->addMonthsNoOverflow($nth)->toDateString();
        $amount = Money::canonical($origin->amount) ?? '0';
        $now = now();
        $id = (int) DB::table('loan_installments')->insertGetId(['city_id' => $project->city_id, 'loan_id' => $loan->id, 'amount' => $amount, 'due_on' => $due, 'is_paid' => false,
            'kind' => 'makeup', 'origin_id' => $origin->id, 'waiver_id' => $waiverId, 'created_at' => $now, 'updated_at' => $now]);
        $this->notices->paymentDue($project, (object) ['id' => $id], $amount, $due, $sender);

        return $id;
    }

    /** Postpones one instalment to a later date; with $shift the later unpaid ones move by the same period (whole months when the day matches). */
    public function postpone(WebAccount $account, int $projectId, int $id, string $newDue, bool $shift, string $version): void
    {
        $this->run($account, $projectId, $version, function ($project, $loan, Collection $rows) use ($id, $newDue, $shift) {
            $row = $this->open($rows, $id);
            Fields::isDate($newDue) || $this->finance->fail('rows', 'payment_due');
            $old = CarbonImmutable::parse($row->due_on);
            $new = CarbonImmutable::parse($newDue);
            $new->greaterThan($old) || $this->finance->fail('rows', 'postpone_later');
            $months = ($new->year - $old->year) * 12 + ($new->month - $old->month);
            $move = fn (string $due) => $months > 0 && $old->addMonthsNoOverflow($months)->toDateString() === $new->toDateString()
                ? CarbonImmutable::parse($due)->addMonthsNoOverflow($months)->toDateString()
                : CarbonImmutable::parse($due)->addDays((int) round($old->diffInDays($new, true)))->toDateString();
            $label = $this->label($rows, $row);
            $targets = collect([[$row, $newDue]]);
            if ($shift) {
                foreach ($rows->whereNull('adjustment')->where('is_paid', false) as $later) {
                    if ($later->id !== $row->id && ($later->due_on > $row->due_on || ($later->due_on === $row->due_on && $later->id > $row->id))) {
                        $targets->push([$later, $move($later->due_on)]);
                    }
                }
            }
            $now = now();
            foreach ($targets as [$target, $to]) {
                DB::table('loan_installments')->where('id', $target->id)->update(['due_on' => $to, 'original_due_on' => $target->original_due_on ?: $target->due_on, 'updated_at' => $now]);
                $this->notices->paymentChanged($target, $target->amount, $to, false);
            }

            return ['finance.installment_postponed', [['field' => 'installment', 'before' => $label, 'after' => $row->amount.' · '.$newDue.($targets->count() > 1 ? ' (+'.($targets->count() - 1).')' : '')]]];
        });
    }

    /** Waives one unpaid instalment: it is no longer due or late, and a compensating instalment is added at the end. */
    public function waive(WebAccount $account, int $projectId, int $id, ?string $note, string $version): void
    {
        $project = $this->finance->writable($account, $projectId);
        if (! $this->finance->canWaive($account, (int) $project->city_id)) {
            $this->audit->record($account->id, 'access.denied', 'denied', (int) $project->city_id);
            abort(403);
        }
        $this->run($account, $projectId, $version, function ($project, $loan, Collection $rows) use ($account, $id, $note) {
            $row = $this->open($rows, $id);
            $label = $this->label($rows, $row);
            $payload = ['adjustment' => 'waived', 'updated_at' => now()];
            $note !== null && trim($note) !== '' && $payload['note'] = trim(Fields::text($note));
            DB::table('loan_installments')->where('id', $row->id)->update($payload);
            $this->notices->ofInstallment($row)->delete();
            $makeup = $this->addMakeup($project, $loan, $row, $this->lastDue($rows, $row->id), null, $account->id);

            return ['finance.installment_waived', [['field' => 'installment', 'before' => $label, 'after' => 'waived · compensated #'.$makeup]]];
        });
    }

    /** Cancels one unpaid instalment (kept in the history); with $compensate a replacement goes to the end of the schedule. */
    public function cancel(WebAccount $account, int $projectId, int $id, bool $compensate, string $version): void
    {
        $this->run($account, $projectId, $version, function ($project, $loan, Collection $rows) use ($account, $id, $compensate) {
            $row = $this->open($rows, $id);
            $label = $this->label($rows, $row);
            DB::table('loan_installments')->where('id', $row->id)->update(['adjustment' => 'canceled', 'updated_at' => now()]);
            $this->notices->ofInstallment($row)->delete();
            $after = 'canceled';
            if ($compensate) {
                $after .= ' · replaced #'.$this->addMakeup($project, $loan, $row, $this->lastDue($rows, $row->id), null, $account->id);
            }

            return ['finance.installment_canceled', [['field' => 'installment', 'before' => $label, 'after' => $after]]];
        });
    }

    /** A part payment: the row keeps the paid part (paid), and the rest becomes a new unpaid instalment with the same date. */
    public function split(WebAccount $account, int $projectId, int $id, string $paid, string $receivedOn, string $version): void
    {
        $this->run($account, $projectId, $version, function ($project, $loan, Collection $rows) use ($account, $id, $paid, $receivedOn) {
            $row = $this->open($rows, $id);

            return ['finance.installment_split', [$this->splitRow($project, $loan, $rows, $row, $paid, $receivedOn, $account->id)]];
        });
    }

    private function splitRow(object $project, object $loan, Collection $rows, object $row, string $paid, string $receivedOn, int $sender): array
    {
        $paid = Money::normalize(Fields::text($paid));
        (Money::isDecimal($paid, 2) && ! Money::isZero($paid) && bccomp($paid, $row->amount, 2) < 0) || $this->finance->fail('rows', 'split_amount');
        $receivedOn === '' || Fields::isDate($receivedOn) || $this->finance->fail('rows', 'payment_received');
        $rest = Money::canonical(bcsub($row->amount, $paid, 2)) ?? '0';
        $now = now();
        $label = $this->label($rows, $row);
        DB::table('loan_installments')->where('id', $row->id)->update(['amount' => Money::canonical($paid), 'is_paid' => true, 'received_on' => $receivedOn !== '' ? $receivedOn : $row->due_on, 'updated_at' => $now]);
        $this->notices->paymentChanged($row, Money::canonical($paid) ?? '0', $row->due_on, true);
        $id = (int) DB::table('loan_installments')->insertGetId(['city_id' => $project->city_id, 'loan_id' => $loan->id, 'amount' => $rest, 'due_on' => $row->due_on, 'is_paid' => false,
            'kind' => 'split', 'origin_id' => $row->id, 'created_at' => $now, 'updated_at' => $now]);
        $this->notices->paymentDue($project, (object) ['id' => $id], $rest, $row->due_on, $sender);

        return ['field' => 'installment', 'before' => $label, 'after' => 'paid '.Money::canonical($paid).' · rest '.$rest.' #'.$id];
    }

    /** An advance payment: the amount settles the next unpaid instalments in order; a last partial one is split. */
    public function payAdvance(WebAccount $account, int $projectId, string $amount, string $receivedOn, string $version): void
    {
        $this->run($account, $projectId, $version, function ($project, $loan, Collection $rows, $current) use ($account, $amount, $receivedOn) {
            $left = Money::normalize(Fields::text($amount));
            (Money::isDecimal($left, 2) && ! Money::isZero($left)) || $this->finance->fail('rows', 'split_amount');
            $receivedOn === '' || Fields::isDate($receivedOn) || $this->finance->fail('rows', 'payment_received');
            $details = [];
            $now = now();
            foreach ($rows->whereNull('adjustment')->where('is_paid', false)->sortBy([['due_on', 'asc'], ['id', 'asc']]) as $row) {
                if (bccomp($left, '0', 2) <= 0) {
                    break;
                }
                if (bccomp($left, $row->amount, 2) >= 0) {
                    DB::table('loan_installments')->where('id', $row->id)->update(['is_paid' => true, 'received_on' => $receivedOn !== '' ? $receivedOn : $row->due_on, 'updated_at' => $now]);
                    $this->notices->paymentChanged($row, $row->amount, $row->due_on, true);
                    $details[] = ['field' => 'installment', 'before' => $this->label($rows, $row), 'after' => 'paid'];
                    $left = bcsub($left, $row->amount, 2);
                } else {
                    $details[] = $this->splitRow($project, $loan, $rows, $row, $left, $receivedOn, $account->id);
                    $left = '0';
                }
            }
            bccomp($left, '0', 2) > 0 && $this->finance->fail('rows', 'advance_too_much');
            $this->finance->noticeWhenRepaid($project, $current, $loan, $account->id);

            return ['finance.installment_split', $details];
        });
    }

    /**
     * What a rebuild of the unpaid part would produce: the amount still to be returned, the rows that go and the rows that come.
     *
     * @return array{remaining: string, replaces: int, rows: list<array>}
     */
    public function previewRebuild(WebAccount $account, int $projectId, int $count, string $payment, string $firstDue): array
    {
        $this->finance->project($account, $projectId);
        $loan = $this->finance->loan($projectId);
        $loan === null && $this->finance->fail('rows', 'no_loan');

        return $this->plan($loan, $this->finance->installments($loan), $count, $payment, $firstDue);
    }

    /** @return array{remaining: string, replaces: int, rows: list<array>} */
    private function plan(object $loan, Collection $rows, int $count, string $payment, string $firstDue): array
    {
        $active = $rows->whereNull('adjustment');
        $paid = Money::sum($active->where('is_paid', true)->pluck('amount')->all());
        $remaining = Money::canonical(bcsub(Money::canonical($loan->returned_amount) ?? '0', $paid, 2)) ?? '0';
        bccomp($remaining, '0', 2) > 0 || $this->finance->fail('generate.count', 'rebuild_nothing_left');
        $payment = Money::normalize(Fields::text($payment));

        return ['remaining' => $remaining, 'replaces' => $active->where('is_paid', false)->count(), 'rows' => FinanceService::schedule($remaining, $payment, $count, trim($firstDue))];
    }

    /** Rebuilds the unpaid part of the schedule from what is still to be returned; paid, waived and canceled rows stay as they are. */
    public function rebuild(WebAccount $account, int $projectId, int $count, string $payment, string $firstDue, string $version): void
    {
        $this->run($account, $projectId, $version, function ($project, $loan, Collection $rows) use ($account, $count, $payment, $firstDue) {
            $plan = $this->plan($loan, $rows, $count, $payment, $firstDue);
            $now = now();
            foreach ($rows->whereNull('adjustment')->where('is_paid', false) as $row) {
                DB::table('loan_installments')->where('id', $row->id)->update(['deleted_at' => $now, 'updated_at' => $now]);
                $this->notices->ofInstallment($row)->delete();
            }
            $this->insertRows($project, $loan, $plan['rows'], $account->id);

            return ['finance.schedule_rebuilt', [['field' => 'installments', 'before' => $plan['replaces'], 'after' => count($plan['rows'])]]];
        });
    }

    /** Appends a group of instalments (count × amount from the first date) after the existing ones. */
    public function append(WebAccount $account, int $projectId, int $count, string $amount, string $firstDue, string $version): void
    {
        $this->run($account, $projectId, $version, function ($project, $loan) use ($account, $count, $amount, $firstDue) {
            $amount = Money::normalize(Fields::text($amount));
            Money::isDecimal($amount, 2) || $this->finance->fail('generate.count', 'generate_amounts');
            $rows = FinanceService::schedule(bcmul($amount, (string) max($count, 0), 2), $amount, $count, trim($firstDue));
            $this->insertRows($project, $loan, $rows, $account->id);

            return ['finance.installments_appended', [['field' => 'installments', 'before' => null, 'after' => count($rows).' × '.Money::canonical($amount)]]];
        });
    }

    /** @param  list<array>  $rows */
    private function insertRows(object $project, object $loan, array $rows, int $sender): void
    {
        $now = now();
        foreach ($rows as $row) {
            $id = (int) DB::table('loan_installments')->insertGetId(['city_id' => $project->city_id, 'loan_id' => $loan->id, 'amount' => $row['amount'], 'due_on' => $row['due_on'], 'is_paid' => false, 'created_at' => $now, 'updated_at' => $now]);
            $this->notices->paymentDue($project, (object) ['id' => $id], $row['amount'], $row['due_on'], $sender);
        }
    }
}
