<?php

namespace App\Support\Datasets;

use App\Models\Loan;
use App\Services\Reports\ProjectReportFilters;
use App\Services\Reports\Search\ApplicationSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * X4 W2b part 2: "Loans and payments" (LoanSearch) as a workspace source, one row per loan, every figure per loan and in the loan's own
 * currency (amounts are never added across currencies: `currency` is forced as a grouping of any money measure). The figures LoanSearch
 * works out in PHP are SQL here, with the same rules:
 *   paid = sum of the paid instalments; remaining = max(0, amount to return − paid);
 *   remaining instalments = max(0, amount × rate % − paid) ÷ instalment; instalments = amount to return ÷ instalment;
 *   months late = 0 when nothing remains, else whole months from the latest unpaid due date to today + 1 month
 *   (none for cancelled or closed projects and when no instalment is unpaid);
 *   SYP / USD = the loan converted by its own rate.
 */
final class LoansSearchDataset extends SearchTypeDataset
{
    public function mode(): string
    {
        return 'loans';
    }

    public function currencyField(): ?string
    {
        return 'currency';
    }

    /** The tiles: lent, paid and remaining (the last two with finance.manage), per currency (the other figures are columns and pivot measures). */
    public function kpiMoney(): ?array
    {
        return ['amount', 'paid', 'remaining'];
    }

    public function exportCapability(): string
    {
        return 'finance.export';
    }

    public function query(): Builder
    {
        // Loan::query() carries CityScope and soft deletes.
        return $this->withProject(Loan::query(), 'loans.project_id');
    }

    protected function define(): array
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $inst = fn (string $where) => "FROM loan_installments i WHERE i.loan_id = loans.id AND i.deleted_at IS NULL AND i.adjustment IS NULL{$where}";
        $paid = '(SELECT COALESCE(SUM(i.amount), 0) '.$inst(' AND i.is_paid = 1').')';
        $returned = 'COALESCE(loans.returned_amount, 0)';
        $instalment = 'COALESCE(loans.installment_amount, 0)';
        $amount = 'COALESCE(loans.amount, 0)';
        $remaining = "(CASE WHEN {$returned} - {$paid} < 0 THEN 0 ELSE {$returned} - {$paid} END)";
        $byRate = "(1.0 * {$amount} * COALESCE(loans.rate, 0) / 100 - {$paid})"; // 1.0: no whole-number division on SQLite
        $lastDue = '(SELECT MAX(i.due_on) '.$inst(' AND i.is_paid = 0').')';
        $closed = "'".implode("', '", ApplicationSearch::CLOSED)."'";
        $months = $sqlite ? $this->sqliteMonths($lastDue) : "TIMESTAMPDIFF(MONTH, {$lastDue}, NOW() + INTERVAL 1 MONTH)";
        $state = 'st.name_en';

        return [
            ...$this->projectFields('finance', ['number', 'beneficiaries', 'beneficiary', 'mobile', 'career', 'category', 'subcategory', 'state']),
            new Field('loan_date', 'search.columns.loan_date', 'date', 'loans.taken_on', groupable: true),
            new Field('currency', 'search.columns.currency', 'enum', "(CASE WHEN loans.currency IN ('SYP', 'SP') THEN 'SYP' ELSE loans.currency END)", groupable: true,
                options: fn () => ['SYP' => 'SYP', 'USD' => 'USD']),
            new Field('amount', 'hc.loan_amount', 'money', 'loans.amount', aggregatable: true),
            new Field('exchange_rate', 'search.columns.exchange_rate', 'number', 'loans.exchange_rate'),
            new Field('loan_sp', 'search.columns.loan_sp', 'number', "(CASE WHEN loans.currency IN ('SYP', 'SP') THEN loans.amount WHEN loans.currency = 'USD' THEN ROUND({$amount} * COALESCE(loans.exchange_rate, 0), 2) END)", aggregatable: true),
            new Field('loan_usd', 'search.columns.loan_usd', 'number', ProjectReportFilters::usdSql('loans'), aggregatable: true),
            new Field('return_rate', 'search.columns.return_rate', 'number', "(CASE WHEN {$amount} = 0 THEN NULL ELSE ROUND(1.0 * {$returned} * 100 / {$amount}, 2) END)"),
            new Field('to_return', 'search.columns.to_return', 'money', $returned, aggregatable: true),
            new Field('installment', 'search.columns.installment', 'money', $instalment, aggregatable: true),
            new Field('paid', 'search.columns.paid', 'money', $paid, aggregatable: true, money: true),
            new Field('remaining', 'search.columns.remaining', 'money', $remaining, aggregatable: true, money: true),
            new Field('total_installments', 'search.columns.total_installments', 'number', "(CASE WHEN {$instalment} = 0 THEN NULL ELSE ROUND(1.0 * {$returned} / {$instalment}, 2) END)"),
            new Field('paid_installments', 'search.columns.paid_installments', 'number', '(SELECT COUNT(*) '.$inst(' AND i.is_paid = 1').')', aggregatable: true, money: true),
            new Field('remaining_installments', 'search.columns.remaining_installments', 'number',
                "(CASE WHEN {$instalment} = 0 THEN NULL ELSE ROUND((CASE WHEN {$byRate} < 0 THEN 0 ELSE {$byRate} END) / {$instalment}, 2) END)", money: true),
            new Field('first_due', 'search.columns.first_due', 'date', '(SELECT MIN(i.due_on) '.$inst('').')', money: true),
            new Field('last_paid', 'search.columns.last_paid', 'date', '(SELECT MAX(i.received_on) '.$inst(' AND i.is_paid = 1').')', money: true),
            new Field('due_date', 'search.columns.due_date', 'date', "(CASE WHEN {$state} = 'Financed' THEN {$lastDue} END)", money: true),
            new Field('months_late', 'search.columns.months_late', 'number',
                "(CASE WHEN {$remaining} = 0 THEN 0 WHEN {$lastDue} IS NULL OR {$state} IN ({$closed}) THEN NULL ELSE {$months} END)", aggregatable: true, money: true),
            new Field('unpaid_installments', 'search.columns.unpaid_installments', 'number', '(SELECT COUNT(*) '.$inst(' AND i.is_paid = 0').')', aggregatable: true, money: true),
            new Field('note', 'search.columns.note', 'text', 'loans.note'),
            ...$this->projectFields('finance', ['donor', 'group']),
            new Field('receipt', 'search.columns.receipt', 'text', 'loans.receipt_number'),
            ...$this->projectFields('finance', ['city', 'project_type', 'request_date']),
        ];
    }

    /** Whole months from $from to now + 1 month, cut toward zero (as Carbon's diffInMonths and MariaDB's TIMESTAMPDIFF). */
    private function sqliteMonths(string $from): string
    {
        $to = "datetime('now', '+1 month')";
        $m = "((CAST(strftime('%Y', {$to}) AS INTEGER) - CAST(strftime('%Y', {$from}) AS INTEGER)) * 12 + CAST(strftime('%m', {$to}) AS INTEGER) - CAST(strftime('%m', {$from}) AS INTEGER))";
        $rest = fn (string $d) => "strftime('%d %H:%M:%S', {$d})";

        return "(CASE WHEN {$m} > 0 AND {$rest($to)} < {$rest($from)} THEN {$m} - 1 WHEN {$m} < 0 AND {$rest($to)} > {$rest($from)} THEN {$m} + 1 ELSE {$m} END)";
    }

    public function defaultColumns(): array
    {
        return array_values(array_intersect(['number', 'beneficiary', 'state', 'loan_date', 'currency', 'amount', 'paid', 'remaining', 'months_late'], array_keys($this->columns())));
    }

    protected function rowSelect(): array
    {
        return ['loans.id as id'];
    }

    protected function defaultOrder(Builder $query): void
    {
        parent::defaultOrder($query);
        $query->orderBy('loans.id');
    }
}
