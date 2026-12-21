<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Mail\WaiverListMail;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\ProjectNumberAllocator;
use App\Services\Reports\Document\Writers\Workbook;
use App\Services\Staff\ProjectNotices;
use App\Support\ContactAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * X15 (owner, 17 Dec 2026): a waiver excuses the instalments due in a period (a holiday month, several months) for a whole city, one donor group
 * or one project. The excused instalments are marked waived (never late, not counted) and each loan gets compensating instalments at the end of
 * its schedule, so the number and the sum the beneficiary pays do not change. The manager of the governorate, the general manager and the
 * financial role may do it (`finance.waive`, per city). A waiver is undone while none of its compensating instalments is paid.
 * The beneficiaries to tell are exported to Excel (one number per row, the leading zero kept) and may be e-mailed to the address typed in the
 * waiver (IT); mobile numbers are read only for accounts that manage people in the city (rule of 30 Nov 2026) and are never stored here.
 */
final class InstallmentWaivers
{
    public const SCOPES = ['city', 'group', 'project'];

    /** Months a single waiver may span. */
    public const MAX_MONTHS = 12;

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private InstallmentActions $actions, private ProjectNotices $notices) {}

    /** @return Collection<int, object> the cities where the account may waive */
    public function cities(WebAccount $account): Collection
    {
        return $this->access->cities($account, 'finance.waive');
    }

    private function authorize(WebAccount $account, int $city): void
    {
        if (! $this->access->check($account, $city, 'finance.waive')) {
            $this->audit->record($account->id, 'access.denied', 'denied', $city);
            abort(403);
        }
    }

    private function fail(string $field, string $key, array $replace = []): never
    {
        throw ValidationException::withMessages([$field => __('finance.waivers.errors.'.$key, $replace)]);
    }

    /**
     * Validated parameters: city, scope, group_id, project_id, from, to.
     *
     * @return array{city: int, scope: string, group_id: ?int, project_id: ?int, from: string, to: string}
     */
    private function params(WebAccount $account, array $in): array
    {
        $city = (int) ($in['city'] ?? 0);
        $this->authorize($account, $city);
        $scope = (string) ($in['scope'] ?? '');
        in_array($scope, self::SCOPES, true) || $this->fail('scope', 'scope');
        $from = trim((string) ($in['from'] ?? ''));
        $to = trim((string) ($in['to'] ?? ''));
        (Fields::isDate($from) && Fields::isDate($to)) || $this->fail('from', 'period');
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        $end->lessThan($start) && $this->fail('to', 'period');
        $start->addMonths(self::MAX_MONTHS)->lessThan($end) && $this->fail('to', 'period_long', ['max' => self::MAX_MONTHS]);
        $group = null;
        $project = null;
        if ($scope === 'group') {
            $group = (int) ($in['group_id'] ?? 0);
            DB::table('donor_groups')->where('id', $group)->exists() || $this->fail('group_id', 'group');
        }
        if ($scope === 'project') {
            $project = $this->resolveProject($city, trim((string) ($in['project'] ?? '')));
            $project === null && $this->fail('project', 'project');
        }

        return ['city' => $city, 'scope' => $scope, 'group_id' => $group, 'project_id' => $project, 'from' => $from, 'to' => $to];
    }

    /** "DAM-2354", "dam2354" or "2354" inside the city; the project id, or null. */
    private function resolveProject(int $city, string $input): ?int
    {
        $parsed = ProjectNumberAllocator::parse($input);
        if ($parsed === null) {
            return null;
        }
        $query = DB::table('projects')->where('city_id', $city)->where('project_number', $parsed[1])->whereNull('deleted_at');
        if ($parsed[0] !== null && DB::table('cities')->where('id', $city)->value('code') !== strtoupper((string) $parsed[0])) {
            return null;
        }

        return $query->value('id') === null ? null : (int) $query->value('id');
    }

    /** The unpaid, still payable instalments due in the period for the scope. */
    private function candidates(array $p): Collection
    {
        $query = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('projects as p', 'p.id', '=', 'l.project_id')
            ->where('p.city_id', $p['city'])->whereNull('i.deleted_at')->whereNull('l.deleted_at')->whereNull('p.deleted_at')
            ->whereNull('i.adjustment')->where('i.is_paid', false)->whereBetween('i.due_on', [$p['from'], $p['to']]);
        if ($p['scope'] === 'group') {
            $query->where('p.donor_group_id', $p['group_id']);
        } elseif ($p['scope'] === 'project') {
            $query->where('p.id', $p['project_id']);
        }

        return $query->orderBy('p.id')->orderBy('i.due_on')->orderBy('i.id')->get(['i.id as installment_id', 'i.loan_id', 'i.amount', 'i.due_on', 'l.currency', 'p.id as project_id', 'p.project_number'])
            ->map(function ($r) {
                $r->amount = Money::canonical($r->amount) ?? '0';

                return $r;
            });
    }

    /**
     * What applying would do, before anything is written: projects, instalments and the sums per currency (never added across currencies).
     *
     * @return array{projects: int, installments: int, totals: array<string, string>, rows: list<array{project: string, count: int, amount: string, currency: string}>}
     */
    public function preview(WebAccount $account, array $in): array
    {
        $p = $this->params($account, $in);
        $rows = $this->candidates($p);
        $code = (string) DB::table('cities')->where('id', $p['city'])->value('code');
        $perProject = $rows->groupBy('project_id')->map(fn (Collection $set) => [
            'project' => ProjectNumberAllocator::display($code, (int) $set->first()->project_number), 'count' => $set->count(),
            'amount' => Money::sum($set->pluck('amount')->all()), 'currency' => (string) $set->first()->currency,
        ])->values();

        return [
            'projects' => $perProject->count(), 'installments' => $rows->count(),
            'totals' => $rows->groupBy('currency')->map(fn (Collection $set) => Money::sum($set->pluck('amount')->all()))->all(),
            'rows' => $perProject->take(100)->all(),
        ];
    }

    /** Applies the waiver; returns its id. */
    public function apply(WebAccount $account, array $in): int
    {
        $p = $this->params($account, $in);
        $reason = trim(Fields::text((string) ($in['reason'] ?? '')));
        ($reason !== '' && mb_strlen($reason) <= 255) || $this->fail('reason', 'reason');
        $message = trim(Fields::text((string) ($in['message'] ?? '')));
        mb_strlen($message) <= 2000 || $this->fail('message', 'message');
        $email = trim((string) ($in['email'] ?? ''));
        $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) || $this->fail('email', 'email');

        return DB::transaction(function () use ($account, $p, $reason, $message, $email) {
            $rows = $this->candidates($p);
            $rows->isEmpty() && $this->fail('from', 'nothing');
            $now = now();
            $waiverId = (int) DB::table('installment_waivers')->insertGetId([
                'city_id' => $p['city'], 'scope' => $p['scope'], 'donor_group_id' => $p['group_id'], 'project_id' => $p['project_id'], 'period_from' => $p['from'], 'period_to' => $p['to'],
                'reason' => $reason, 'message_text' => $message === '' ? null : $message, 'notify_email' => $email === '' ? null : $email, 'created_by_account_id' => $account->id,
                'applied_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($rows->groupBy('loan_id') as $loanId => $set) {
                $loan = DB::table('loans')->where('id', $loanId)->lockForUpdate()->first();
                $project = DB::table('projects')->where('id', $loan->project_id)->first();
                $ids = $set->pluck('installment_id')->all();
                DB::table('loan_installments')->whereIn('id', $ids)->update(['adjustment' => 'waived', 'waiver_id' => $waiverId, 'updated_at' => $now]);
                $waived = DB::table('loan_installments')->whereIn('id', $ids)->orderBy('due_on')->orderBy('id')->get();
                foreach ($waived as $origin) {
                    $this->notices->ofInstallment($origin)->delete();
                }
                $last = DB::table('loan_installments')->where('loan_id', $loanId)->whereNull('deleted_at')->whereNull('adjustment')->max('due_on');
                $nth = 0;
                foreach ($waived as $origin) {
                    $this->actions->addMakeup($project, $loan, $origin, $last, $waiverId, $account->id, ++$nth);
                }
            }
            $this->audit->record($account->id, 'finance.waiver_applied', 'succeeded', $p['city'], details: [
                ['field' => 'waiver', 'before' => null, 'after' => $p['scope'].' · '.$p['from'].' → '.$p['to'].' · '.$rows->pluck('project_id')->unique()->count().' / '.$rows->count()],
                ['field' => 'reason', 'before' => null, 'after' => $reason],
            ]);

            return $waiverId;
        });
    }

    /** Undoes a waiver while none of its compensating instalments is paid: the waived ones are payable again, the compensating ones go. */
    public function revert(WebAccount $account, int $waiverId): void
    {
        $waiver = DB::table('installment_waivers')->where('id', $waiverId)->whereNull('deleted_at')->first();
        $waiver === null && abort(404);
        $this->authorize($account, (int) $waiver->city_id);
        DB::transaction(function () use ($account, $waiver) {
            $fresh = DB::table('installment_waivers')->where('id', $waiver->id)->lockForUpdate()->first();
            $fresh->reverted_at !== null && $this->fail('waiver', 'reverted');
            $rows = DB::table('loan_installments')->where('waiver_id', $waiver->id)->whereNull('deleted_at')->get();
            $makeups = $rows->where('kind', 'makeup');
            $makeups->contains(fn ($r) => (bool) $r->is_paid) && $this->fail('waiver', 'revert_paid');
            $now = now();
            foreach ($makeups as $row) {
                DB::table('loan_installments')->where('id', $row->id)->update(['deleted_at' => $now, 'updated_at' => $now]);
                $this->notices->ofInstallment($row)->delete();
            }
            foreach ($rows->where('adjustment', 'waived') as $row) {
                DB::table('loan_installments')->where('id', $row->id)->update(['adjustment' => null, 'waiver_id' => null, 'updated_at' => $now]);
                $project = DB::table('projects')->join('loans', 'loans.project_id', '=', 'projects.id')->where('loans.id', $row->loan_id)->first(['projects.*']);
                $this->notices->paymentDue($project, (object) ['id' => $row->id], Money::canonical($row->amount) ?? '0', (string) Fields::day($row->due_on), $account->id);
            }
            DB::table('installment_waivers')->where('id', $waiver->id)->update(['reverted_at' => $now, 'reverted_by_account_id' => $account->id, 'updated_at' => $now]);
            $this->audit->record($account->id, 'finance.waiver_reverted', 'succeeded', (int) $waiver->city_id, details: [
                ['field' => 'waiver', 'before' => $waiver->scope.' · '.Fields::day($waiver->period_from).' → '.Fields::day($waiver->period_to), 'after' => null],
            ]);
        });
    }

    /** The waivers of the account's cities, latest first, with what each one touched. */
    public function history(WebAccount $account): Collection
    {
        $cities = $this->cities($account)->pluck('id')->map(fn ($i) => (int) $i)->all();

        return DB::table('installment_waivers as w')->join('cities as c', 'c.id', '=', 'w.city_id')->whereIn('w.city_id', $cities ?: [0])->whereNull('w.deleted_at')
            ->orderByDesc('w.id')->limit(50)->get(['w.*', 'c.name_ar as city_ar', 'c.name_en as city_en'])->map(function ($w) {
                $w->waived = DB::table('loan_installments')->where('waiver_id', $w->id)->where('adjustment', 'waived')->whereNull('deleted_at')->count();
                $w->projects = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->where('i.waiver_id', $w->id)->where('i.adjustment', 'waived')->whereNull('i.deleted_at')->distinct()->count('l.project_id');

                return $w;
            });
    }

    /**
     * One line per phone number of each affected beneficiary (a project without a number still gets a line, so IT sees the gap). Numbers are
     * included only when the account manages people in the waiver's city.
     *
     * @return array{waiver: object, withPhones: bool, lines: list<array{phone: string, name: string, project: string, count: int, amount: string, currency: string, from: string, to: string}>}
     */
    public function list(WebAccount $account, int $waiverId): array
    {
        $waiver = DB::table('installment_waivers')->where('id', $waiverId)->whereNull('deleted_at')->first();
        $waiver === null && abort(404);
        $city = (int) $waiver->city_id;
        $this->authorize($account, $city);
        $withPhones = ContactAccess::sees($city, $account);
        $code = (string) DB::table('cities')->where('id', $city)->value('code');
        $rows = DB::table('loan_installments as i')->join('loans as l', 'l.id', '=', 'i.loan_id')->join('projects as p', 'p.id', '=', 'l.project_id')
            ->where('i.waiver_id', $waiverId)->where('i.adjustment', 'waived')->whereNull('i.deleted_at')->orderBy('p.project_number')->orderBy('i.due_on')
            ->get(['i.amount', 'i.due_on', 'l.currency', 'p.id as project_id', 'p.project_number'])->map(function ($r) {
                $r->amount = Money::canonical($r->amount) ?? '0';

                return $r;
            });
        $lines = [];
        foreach ($rows->groupBy('project_id') as $projectId => $set) {
            $person = DB::table('project_applicants as a')->join('people as pe', 'pe.id', '=', 'a.person_id')->where('a.project_id', $projectId)->whereNull('a.deleted_at')
                ->orderByRaw("CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END")->orderBy('a.id')->first(['pe.first_name', 'pe.last_name', 'pe.father_name', 'pe.mobile', 'pe.mobile_2']);
            $base = [
                'name' => $person === null ? '' : trim(($person->first_name ?? '').' '.($person->father_name ?? '').' '.($person->last_name ?? '')),
                'project' => ProjectNumberAllocator::display($code, (int) $set->first()->project_number), 'count' => $set->count(),
                'amount' => Money::sum($set->pluck('amount')->all()), 'currency' => (string) $set->first()->currency,
                'from' => (string) Fields::day($set->min('due_on')), 'to' => (string) Fields::day($set->max('due_on')),
            ];
            $numbers = $withPhones && $person !== null ? array_values(array_unique(array_filter([self::digits($person->mobile), self::digits($person->mobile_2)]))) : [];
            foreach ($numbers === [] ? [''] : $numbers as $number) {
                $lines[] = ['phone' => $number] + $base;
            }
        }

        return ['waiver' => $waiver, 'withPhones' => $withPhones, 'lines' => $lines];
    }

    /** Digits only, the leading zero kept; empty when there is no number. */
    private static function digits(?string $number): string
    {
        return preg_replace('/\D+/', '', (string) $number) ?? '';
    }

    /** The Excel file of the list: every number is a text cell, so Excel keeps the leading zero. Returns [file name, bytes]. */
    public function workbook(WebAccount $account, int $waiverId): array
    {
        $data = $this->list($account, $waiverId);
        $waiver = $data['waiver'];
        $headings = array_map(fn ($k) => __('finance.waivers.cols.'.$k), array_combine($keys = ['phone', 'name', 'project', 'count', 'amount', 'currency', 'period', 'message'], $keys));
        if (! $data['withPhones']) {
            unset($headings['phone']);
        }
        $bytes = Workbook::build(function (Writer $writer) use ($data, $headings, $waiver) {
            $writer->getCurrentSheet()->setName('waiver');
            $writer->addRow(new Row(array_map(fn ($h) => Workbook::text($h), array_values($headings))));
            foreach ($data['lines'] as $line) {
                $cells = [];
                foreach (array_keys($headings) as $key) {
                    $cells[] = match ($key) {
                        'period' => Workbook::text($line['from'].' → '.$line['to']),
                        'message' => Workbook::text((string) $waiver->message_text),
                        'count' => Workbook::cell((int) $line['count']),
                        default => Workbook::text((string) $line[$key]),
                    };
                }
                $writer->addRow(new Row($cells));
            }
        });

        return ['waiver-'.$waiverId.'-'.now()->format('Y-m-d').'.xlsx', $bytes, $data];
    }

    /** Sends the Excel file to the address typed for IT and remembers the address and the time. */
    public function mail(WebAccount $account, int $waiverId, string $email): void
    {
        $email = trim($email);
        filter_var($email, FILTER_VALIDATE_EMAIL) || $this->fail('email', 'email');
        [$name, $bytes, $data] = $this->workbook($account, $waiverId);
        $waiver = $data['waiver'];
        Mail::to($email)->send(new WaiverListMail($name, $bytes, count($data['lines']), Fields::day($waiver->period_from).' → '.Fields::day($waiver->period_to), (string) $waiver->reason, (string) $waiver->message_text, $data['withPhones'], app()->getLocale()));
        DB::table('installment_waivers')->where('id', $waiverId)->update(['notify_email' => $email, 'notified_at' => now(), 'updated_at' => now()]);
        $this->audit->record($account->id, 'finance.waiver_mailed', 'succeeded', (int) $waiver->city_id, details: [['field' => 'email', 'before' => null, 'after' => $email]]);
    }
}
