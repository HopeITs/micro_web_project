<?php

declare(strict_types=1);

namespace App\Services\Kobo;

use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use App\Services\Field\VisitSupport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * X10 T3 (plan `docs/planning/x10-offline-visits/plan.md`, "Send"): one visit filled offline on the phone, sent when the visitor presses
 * Send. The visit goes through {@see KoboVisitService::save()} exactly like the online form, so every check of the online path applies; the
 * phone's visit id is kept as `kobo_submissions.root_uuid`, which makes a repeated send harmless (the project lock serialises the lookup and
 * the save). Results: accepted, already_sent, refused (errors by form key), forbidden, gone, form_changed, deleted_on_server, uuid_conflict.
 * A refusal leaves no rows and is audited with the error keys only, never an answer.
 */
final class OfflineVisitSend
{
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    /** The keys of a refusal kept in the audit decision (the decision holds at most 1024 characters). */
    private const AUDIT_KEYS = 40;

    public function __construct(private KoboVisitService $visits, private VisitSupport $support, private OfflinePack $pack, private AccountAuditTrail $audit) {}

    /**
     * @param  array<string, mixed>  $body  {uuid, forms_version, project, form, person, date, a, r, visitors}
     * @return array<string, mixed> the JSON answer
     */
    public function send(WebAccount $account, array $body): array
    {
        $body = $this->strings($body);
        // The limits of the online form (KoboVisitForm::save), plus the phone's visit id and forms version.
        $validator = Validator::make($body, [
            'uuid' => ['required', 'string', 'regex:'.self::UUID], 'forms_version' => ['required', 'string', 'max:64'], 'project' => ['required', 'integer', 'min:1'],
            'form' => ['required', 'string', 'max:64'], 'person' => ['nullable', 'string', 'max:20'], 'date' => ['nullable', 'string', 'max:10'], 'a' => ['array', 'max:200'],
            'r' => ['array', 'max:10'], 'visitors' => ['array', 'max:'.KoboVisitService::MAX_VISITORS], 'visitors.*' => ['nullable', 'string', 'max:20'],
        ]);
        if ($validator->fails()) {
            return $this->refused($this->shapeErrors($validator->errors()->toArray()));
        }
        if (! hash_equals($this->pack->formsVersion($account), (string) $body['forms_version'])) {
            return $this->result('form_changed');
        }
        $projectId = (int) $body['project'];
        $uuid = (string) $body['uuid'];
        $input = ['form' => (string) $body['form'], 'person' => (string) ($body['person'] ?? ''), 'date' => (string) ($body['date'] ?? ''), 'a' => (array) ($body['a'] ?? []),
            'r' => (array) ($body['r'] ?? []), 'visitors' => (array) ($body['visitors'] ?? []), 'root_uuid' => $uuid];

        // The capability checks run before the transaction, so their `access.denied` audit row is kept.
        try {
            $city = $this->authorise($account, $projectId, $input['form']);
        } catch (HttpExceptionInterface $e) {
            return $this->status($e);
        }

        try {
            return DB::transaction(function () use ($account, $projectId, $uuid, $input) {
                $this->support->lock($projectId);
                $known = $this->known($uuid, $projectId);
                if ($known !== null) {
                    return $known;
                }
                // The stamp computed under the lock always matches: a visit added meanwhile by somebody else does not refuse this one by itself.
                $id = $this->visits->save($account, $projectId, null, $input, $this->visits->version($projectId, null));

                return $this->result('accepted', ['submission_id' => $id, 'url' => $this->url($id)]);
            });
        } catch (ValidationException $e) {
            // Everything written inside the transaction is rolled back; the refusal is audited after it, by its keys only.
            $errors = array_map(fn (array $messages) => (string) $messages[0], $e->errors());
            $keys = array_slice(array_keys($errors), 0, self::AUDIT_KEYS);
            $this->audit->record($account->id, 'offline.visit_refused', 'denied', $city, subjectType: 'application_entity', subjectId: $projectId,
                decision: 'keys:'.implode('/', array_filter($keys, fn ($k) => preg_match('/\A[a-z][a-z0-9.]{0,40}\z/', (string) $k) === 1)));

            return $this->refused($errors);
        } catch (HttpExceptionInterface $e) {
            return $this->status($e);
        }
    }

    /** The project's city after the same checks {@see KoboVisitService::save()} makes (404 unreadable project, 403 missing capability, audited). */
    private function authorise(WebAccount $account, int $projectId, string $formUid): int
    {
        $project = $this->support->project($account, $projectId, 'visits.view');
        $city = (int) $project->city_id;
        $type = DB::table('kobo_forms')->where('city_id', $city)->where('form_uid', trim($formUid))->where('is_active', true)->whereNull('deleted_at')->value('visit_type');
        if ($type !== null) {
            $this->support->require($account, $city, ($type === 'opening' ? 'visits' : 'me_visits').'.manage');
        } elseif (! $this->support->can($account, $city, 'visits.manage') && ! $this->support->can($account, $city, 'me_visits.manage')) {
            $this->support->require($account, $city, 'visits.manage');
        }

        return $city;
    }

    /** What an earlier send with this visit id became (soft-deleted rows included), or null when the id is new. */
    private function known(string $uuid, int $projectId): ?array
    {
        $row = DB::table('kobo_submissions as s')->leftJoin('kobo_monitoring_records as r', 'r.kobo_submission_id', '=', 's.id')
            ->leftJoin('visits as v', fn ($j) => $j->on('v.id', '=', 's.local_record_id')->where('s.local_table', '=', 'visits'))
            ->where('s.root_uuid', $uuid)->orderBy('s.id')->first(['s.id', 's.deleted_at', DB::raw('COALESCE(r.project_id, v.project_id) as project_id')]);

        return match (true) {
            $row === null => null,
            (int) $row->project_id !== $projectId => $this->result('uuid_conflict'),
            $row->deleted_at !== null => $this->result('deleted_on_server'),
            default => $this->result('already_sent', ['submission_id' => (int) $row->id, 'url' => $this->url((int) $row->id)]),
        };
    }

    private function status(HttpExceptionInterface $e): array
    {
        return match ($e->getStatusCode()) {
            403 => $this->result('forbidden'),
            404 => $this->result('gone'),
            default => throw $e,
        };
    }

    /** @param  array<string, string>  $errors */
    private function refused(array $errors): array
    {
        return $this->result('refused', ['errors' => $errors]);
    }

    private function result(string $code, array $extra = []): array
    {
        return ['result' => $code, ...$extra, 'message' => __('offline.results.'.$code)];
    }

    private function url(int $submission): string
    {
        return route('kobo.visit.show', ['locale' => app()->getLocale(), 'submission' => $submission]);
    }

    /**
     * A shape error is shown at the form key the page knows: the person, date, form and visitors at their own key, anything else (the
     * visit id, the version, the project, the answers' containers) at `visit`.
     *
     * @param  array<string, list<string>>  $errors
     * @return array<string, string>
     */
    private function shapeErrors(array $errors): array
    {
        $out = [];
        foreach ($errors as $field => $messages) {
            $top = explode('.', (string) $field)[0];
            $key = in_array($top, ['form', 'person', 'date', 'visitors'], true) ? $top : 'visit';
            $out[$key] ??= (string) $messages[0];
        }

        return $out;
    }

    /** The phone may send numbers for the person and the visitors; the online form holds them as text. */
    private function strings(array $body): array
    {
        $text = fn (mixed $v) => is_int($v) || is_float($v) ? (string) $v : $v;
        foreach (['person', 'date', 'form', 'forms_version', 'uuid'] as $key) {
            array_key_exists($key, $body) && $body[$key] = $text($body[$key]);
        }
        if (isset($body['visitors']) && is_array($body['visitors'])) {
            $body['visitors'] = array_map($text, $body['visitors']);
        }

        return $body;
    }
}
