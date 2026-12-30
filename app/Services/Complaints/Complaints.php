<?php

declare(strict_types=1);

namespace App\Services\Complaints;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\ProjectNumberAllocator;
use App\Services\Staff\NoticeService;
use App\Support\AccountLabel;
use App\Support\TableTools\PickedRows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * X13.6 complaints (plan approved 14 Dec 2026). The team enters a complaint (`complaints.manage`): the area, the text, the date and,
 * when it is about one, the project. The city's logistics, M&E and the project manager are told by a notice. The logistician
 * (`complaints.reply`) answers: solved / will be solved / cannot be solved. The project manager (`complaints.confirm`) confirms an
 * answer that settles it, and the complaint is closed. "Will be solved" keeps it open until a later answer settles it.
 * Statuses: new → answered → closed (the schema's `confirmed` is not used: confirming closes). Every change is audited and said on the page.
 */
final class Complaints
{
    public const OUTCOMES = ['solved', 'will_solve', 'cannot_solve'];

    public const CAPABILITIES = ['complaints.manage', 'complaints.reply', 'complaints.confirm'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private NoticeService $notices) {}

    /** @return Collection<int, object> cities where the account may see complaints (any of the three duties) */
    public function cities(WebAccount $account): Collection
    {
        $all = collect();
        foreach (self::CAPABILITIES as $capability) {
            $all = $all->concat($this->access->cities($account, $capability));
        }

        return $all->unique('id')->values();
    }

    /** @return Collection<int, object> cities where the account may enter a complaint */
    public function entryCities(WebAccount $account): Collection
    {
        return $this->access->cities($account, 'complaints.manage');
    }

    public function can(WebAccount $account, int $city, string $capability): bool
    {
        return $this->access->check($account, $city, $capability);
    }

    /**
     * @param  list<int>  $cities
     * @param  array{tab?: string, q?: string}  $filters
     * @return list<array<string, mixed>>
     */
    public function rows(WebAccount $account, array $cities, array $filters = []): array
    {
        $allowed = $this->cities($account)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $cities = array_values(array_intersect($cities === [] ? $allowed : array_map('intval', $cities), $allowed));
        if ($cities === []) {
            return [];
        }
        $q = trim(mb_substr((string) ($filters['q'] ?? ''), 0, 100));
        $en = app()->isLocale('en');
        $rows = DB::table('complaints as m')->join('cities as c', 'c.id', '=', 'm.city_id')->leftJoin('projects as p', 'p.id', '=', 'm.project_id')
            ->whereNull('m.deleted_at')->whereIn('m.city_id', $cities)
            ->when(isset($filters['project']), fn ($w) => $w->where('m.project_id', (int) $filters['project']))
            ->tap(fn ($w) => PickedRows::narrow($w, 'm.id', $filters))
            ->when($q !== '', fn ($w) => $w->where(function ($w) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $w->where('m.body', 'like', $like)->orWhere('m.area', 'like', $like);
                ctype_digit($q) && $w->orWhere('p.project_number', (int) $q);
            }))
            ->orderByDesc('m.received_on')->orderByDesc('m.id')->limit(2000)
            ->get(['m.*', 'c.code', 'c.name_ar as city_ar', 'c.name_en as city_en', 'p.project_number']);
        $last = DB::table('complaint_replies')->whereIn('complaint_id', $rows->pluck('id')->all() ?: [0])->orderBy('id')->get()->groupBy('complaint_id');
        $people = AccountLabel::map(array_values(array_unique(array_filter(array_merge($rows->pluck('created_by_account_id')->all(), $last->flatten()->pluck('account_id')->all())))));

        return $rows->map(function ($m) use ($en, $last, $people) {
            $replies = $last[$m->id] ?? collect();
            $latest = $replies->last();

            return ['id' => (int) $m->id, 'city_id' => (int) $m->city_id, 'city' => $en && $m->city_en ? $m->city_en : $m->city_ar, 'project_id' => $m->project_id,
                'project' => $m->project_id === null ? null : ProjectNumberAllocator::display((string) $m->code, (int) $m->project_number), 'area' => $m->area, 'body' => $m->body,
                'date' => substr((string) $m->received_on, 0, 10), 'status' => $m->status, 'by' => $people[(int) $m->created_by_account_id] ?? '—', 'latest' => $latest?->outcome,
                'replies' => $replies->map(fn ($r) => ['outcome' => $r->outcome, 'body' => $r->body, 'by' => $people[(int) $r->account_id] ?? '—', 'at' => substr((string) $r->created_at, 0, 16)])->all(),
                'closed_on' => $m->confirmed_on ? substr((string) $m->confirmed_on, 0, 10) : null];
        })->filter(fn ($r) => match ($filters['tab'] ?? 'all') {
            'new' => $r['status'] === 'new', 'answered' => $r['status'] === 'answered', 'closed' => $r['status'] === 'closed', 'open' => $r['status'] !== 'closed', default => true,
        })->values()->all();
    }

    /** Enters a complaint; tells the city's logistics, M&E and managers. Returns the number of notices stored. */
    public function add(WebAccount $account, int $city, ?int $projectId, array $data): array
    {
        $this->allowed($account, $city, 'complaints.manage');
        $e = [];
        $body = trim((string) ($data['body'] ?? ''));
        ($body === '' || mb_strlen($body) > 5000) && $e['add.body'] = __('complaints.errors.body');
        $area = trim((string) ($data['area'] ?? ''));
        mb_strlen($area) > 255 && $e['add.area'] = __('complaints.errors.area');
        $date = (string) ($data['date'] ?? '');
        (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > now()->toDateString()) && $e['add.date'] = __('complaints.errors.date');
        $project = $projectId === null ? null : DB::table('projects')->where('id', $projectId)->where('city_id', $city)->whereNull('deleted_at')->first(['id', 'project_number', 'city_id']);
        $projectId !== null && $project === null && $e['projectPick'] = __('complaints.errors.project');
        $e !== [] && throw ValidationException::withMessages($e);
        $id = (int) DB::table('complaints')->insertGetId(['city_id' => $city, 'project_id' => $project?->id, 'area' => $area ?: null, 'body' => $body, 'received_on' => $date, 'status' => 'new',
            'created_by_account_id' => $account->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record($account->id, 'complaint.added', 'succeeded', $city, details: [['field' => 'complaint', 'before' => null, 'after' => '#'.$id]]);
        $n = $this->notices->broadcast($city, 0, $project, 'complaint', NoticeService::MESSAGE, now()->toDateString(), __('complaints.notice.new_title', [], 'ar'),
            __('complaints.notice.new_body', ['area' => $area !== '' ? $area : '—', 'text' => mb_substr($body, 0, 200)], 'ar'), $account->id);

        return ['id' => $id, 'told' => $n];
    }

    /** The logistician's answer. A complaint that is closed takes no more answers. */
    public function reply(WebAccount $account, int $id, string $outcome, string $text): int
    {
        $m = DB::table('complaints')->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404);
        $this->allowed($account, (int) $m->city_id, 'complaints.reply');
        $m->status === 'closed' && throw ValidationException::withMessages(['reply.outcome' => __('complaints.errors.closed')]);
        in_array($outcome, self::OUTCOMES, true) || throw ValidationException::withMessages(['reply.outcome' => __('complaints.errors.outcome')]);
        $text = trim($text);
        mb_strlen($text) > 5000 && throw ValidationException::withMessages(['reply.body' => __('complaints.errors.body')]);
        DB::table('complaint_replies')->insert(['complaint_id' => $id, 'account_id' => $account->id, 'outcome' => $outcome, 'body' => $text ?: null, 'created_at' => now()]);
        DB::table('complaints')->where('id', $id)->update(['status' => 'answered', 'updated_at' => now()]);
        $this->audit->record($account->id, 'complaint.replied', 'succeeded', (int) $m->city_id, details: [['field' => 'complaint', 'before' => $m->status, 'after' => 'answered:'.$outcome]]);
        $project = $m->project_id === null ? null : DB::table('projects')->where('id', $m->project_id)->first(['id', 'project_number']);
        $to = $this->managers((int) $m->city_id)->push((int) $m->created_by_account_id)->filter()->unique()->reject(fn ($a) => $a === $account->id);
        foreach ($to as $a) {
            $this->notices->add((int) $m->city_id, 0, $project, NoticeService::MESSAGE, now()->toDateString(), __('complaints.notice.reply_title', [], 'ar'),
                __('complaints.notice.reply_body', ['outcome' => __('complaints.outcomes.'.$outcome, [], 'ar'), 'text' => mb_substr((string) $m->body, 0, 120)], 'ar'), $a, $account->id);
        }

        return $to->count();
    }

    /** The project manager confirms an answer that settles the complaint, and it is closed. "Will be solved" cannot be confirmed. */
    public function confirm(WebAccount $account, int $id): void
    {
        $m = DB::table('complaints')->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404);
        $this->allowed($account, (int) $m->city_id, 'complaints.confirm');
        $latest = DB::table('complaint_replies')->where('complaint_id', $id)->orderByDesc('id')->value('outcome');
        ($m->status !== 'answered' || $latest === null || $latest === 'will_solve') && throw ValidationException::withMessages(['confirm' => __('complaints.errors.confirm')]);
        DB::table('complaints')->where('id', $id)->update(['status' => 'closed', 'confirmed_by_account_id' => $account->id, 'confirmed_on' => now()->toDateString(), 'updated_at' => now()]);
        $this->audit->record($account->id, 'complaint.closed', 'succeeded', (int) $m->city_id, details: [['field' => 'complaint', 'before' => 'answered', 'after' => 'closed']]);
        $project = $m->project_id === null ? null : DB::table('projects')->where('id', $m->project_id)->first(['id', 'project_number']);
        $repliers = DB::table('complaint_replies')->where('complaint_id', $id)->pluck('account_id')->push((int) $m->created_by_account_id)->filter()->unique()->reject(fn ($a) => (int) $a === $account->id);
        foreach ($repliers as $a) {
            $this->notices->add((int) $m->city_id, 0, $project, NoticeService::MESSAGE, now()->toDateString(), __('complaints.notice.closed_title', [], 'ar'),
                __('complaints.notice.closed_body', ['text' => mb_substr((string) $m->body, 0, 120)], 'ar'), (int) $a, $account->id);
        }
    }

    /** Open complaints waiting for the account's duty: new ones for the logistician, answered ones for the manager. */
    public function waiting(WebAccount $account): int
    {
        $n = 0;
        foreach ($this->cities($account) as $c) {
            $n += (int) DB::table('complaints')->where('city_id', $c->id)->whereNull('deleted_at')->where(function ($w) use ($account, $c) {
                $this->can($account, (int) $c->id, 'complaints.reply') && $w->orWhere('status', 'new');
                $this->can($account, (int) $c->id, 'complaints.confirm') && $w->orWhere('status', 'answered');
            })->count();
        }

        return $n;
    }

    /** @return Collection<int, int> enabled accounts of the city that may confirm */
    private function managers(int $city): Collection
    {
        return DB::table('account_city_capabilities as g')->join('web_accounts as a', 'a.id', '=', 'g.account_id')->where('g.city_id', $city)->where('g.capability', 'complaints.confirm')
            ->whereNull('g.revoked_at')->whereNull('a.disabled_at')->pluck('g.account_id')->map(fn ($i) => (int) $i)->unique()->values();
    }

    private function allowed(WebAccount $account, int $city, string $capability): void
    {
        if (! $this->access->check($account, $city, $capability)) {
            $this->audit->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
    }
}
