<?php

declare(strict_types=1);

namespace App\Services\Website;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Map\ProjectLocations;
use App\Services\Reports\ProjectReportFilters;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The story of a funded project for the foundation website (X12, table `website_stories`). Written by whoever enters applications in the
 * city (owner decision of 11 December 2026). It holds only the words and the place: the project's name, owner, category, donor and
 * funding date stay where they are and are read when shown. "Send" locks the story; nothing is written to the website from here.
 */
final class StoryService
{
    public const WRITER = 'applications.manage';

    /** The states in which a project has a story: from acceptance, where funding starts, through cancelled and closed (owner, 17 December 2026). */
    public const STATES = ['Accepted', 'Financed', 'Finished', 'Canceled', 'Closed'];

    /** City code => the website governorates one chooses from; every other city has only itself. */
    public const GOVERNORATES = ['ALP' => ['aleppo', 'idleb'], 'LAT' => ['latakia', 'tartus']];

    private const TEXTS = ['story', 'skills'];

    public function __construct(private AccountAccess $access, private AccountAuditTrail $audit, private WebsiteProgress $progress) {}

    /** Whether the project page shows the tab. */
    public function offered(WebAccount $account, int $projectId, int $city, ?string $state): bool
    {
        return $this->access->check($account, $city, self::WRITER)
            && (in_array($state, self::STATES, true) || DB::table('website_stories')->where('project_id', $projectId)->whereNull('deleted_at')->exists());
    }

    /** @return array{form: array<string, string>, progress: ?array<string, ?string>, status: ?string, sent_at: ?string, return_note: ?string, governorates: list<string>, facts: array<string, ?string>, loss_story: ?string, web: ?string} */
    public function load(WebAccount $account, int $projectId): array
    {
        $project = $this->project($account, $projectId);
        $row = DB::table('website_stories')->where('project_id', $projectId)->whereNull('deleted_at')->first();
        $online = app(ProjectLocations::class)->forProject((string) $project->code, (int) $project->project_number);

        $form = [];
        foreach (self::TEXTS as $key) {
            $form[$key] = (string) ($row->{$key} ?? '');
        }
        foreach (['latitude' => 'lat', 'longitude' => 'lng'] as $column => $there) {
            // Until the story is saved, the place already entered on the website is the proposal.
            $value = $row === null ? ($online[$there] ?? null) : $row->{$column};
            $form[$column] = $value === null ? '' : rtrim(rtrim(number_format((float) $value, 7, '.', ''), '0'), '.');
        }
        // One story field (owner, 17 December 2026): text kept earlier in the separate hardship field is shown after the story and joined when saved.
        $form['story'] = trim($form['story']."\n\n".(string) ($row->suffering ?? ''));
        $form['governorate'] = (string) ($row->governorate ?? '');

        $ar = app()->isLocale('ar');
        $column = $ar ? 'name_ar' : 'name_en';
        $facts = DB::table('projects as p')->leftJoin('donors as d', 'd.id', '=', 'p.donor_id')
            ->leftJoin('project_categories as g', 'g.id', '=', 'p.project_category_id')->where('p.id', $projectId)
            ->first(['p.name', "d.{$column} as donor", "g.{$column} as category"]);
        $owner = DB::table('project_applicants as a')->join('people as o', 'o.id', '=', 'a.person_id')
            ->where('a.project_id', $projectId)->whereNull('a.deleted_at')->whereNull('o.deleted_at')
            ->orderByRaw('CASE WHEN a.role = ? THEN 0 ELSE 1 END', [ProjectReportFilters::BENEFICIARY_ROLE])->orderBy('a.id')
            ->first(['o.first_name', 'o.father_name', 'o.last_name', 'a.loss_story']);

        return [
            'form' => $form,
            'progress' => $row === null || $row->status === 'draft' ? null : $this->progress->forProject((string) $project->code, (int) $project->project_number),
            'status' => $row->status ?? null,
            'sent_at' => $row->sent_at ?? null,
            'return_note' => $row->return_note ?? null,
            'governorates' => self::GOVERNORATES[$project->code] ?? [],
            'facts' => [
                'name' => $facts->name,
                'owner' => $owner === null ? null : trim(preg_replace('/\s+/u', ' ', $owner->first_name.' '.$owner->father_name.' '.$owner->last_name)),
                'category' => $facts->category,
                'donor' => $facts->donor,
                'funded' => substr((string) DB::table('loans')->where('project_id', $projectId)->whereNull('deleted_at')->min('taken_on'), 0, 10) ?: null,
            ],
            'loss_story' => $owner->loss_story ?? null,
            'web' => $online['web'] ?? null,
        ];
    }

    /** @param array<string, mixed> $input */
    public function save(WebAccount $account, int $projectId, array $input, bool $send = false): void
    {
        $project = $this->project($account, $projectId);
        $row = DB::table('website_stories')->where('project_id', $projectId)->whereNull('deleted_at')->first();
        if (($row->status ?? null) === 'sent') {
            throw ValidationException::withMessages(['form.story' => __('story.errors.locked')]);
        }

        $values = [];
        $errors = [];
        foreach (self::TEXTS as $key) {
            $values[$key] = trim((string) ($input[$key] ?? '')) ?: null;
            if (mb_strlen((string) $values[$key]) > 5000) {
                $errors['form.'.$key] = __('story.errors.long');
            }
        }
        foreach (['latitude' => 90, 'longitude' => 180] as $key => $limit) {
            $typed = trim((string) ($input[$key] ?? ''));
            if ($typed !== '' && (! is_numeric($typed) || abs((float) $typed) > $limit)) {
                $errors['form.'.$key] = __('story.errors.coordinate');
            }
            $values[$key] = $typed === '' ? null : $typed;
        }
        if (($values['latitude'] === null) !== ($values['longitude'] === null)) {
            $errors['form.latitude'] = __('story.errors.both');
        }
        $choices = self::GOVERNORATES[$project->code] ?? [];
        $values['governorate'] = in_array($input['governorate'] ?? null, $choices, true) ? $input['governorate'] : null;
        if ($send) {
            if ($values['story'] === null) {
                $errors['form.story'] = __('story.errors.required');
            }
            if ($choices !== [] && $values['governorate'] === null) {
                $errors['form.governorate'] = __('story.errors.governorate');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($account, $project, $projectId, $row, $values, $send) {
            $now = now();
            $values += ['suffering' => null, 'status' => $send ? 'sent' : ($row->status ?? 'draft'), 'sent_at' => $send ? $now : ($row->sent_at ?? null), 'updated_at' => $now];
            if ($row === null) {
                DB::table('website_stories')->insert($values + ['city_id' => $project->city_id, 'project_id' => $projectId, 'created_at' => $now]);
            } else {
                DB::table('website_stories')->where('id', $row->id)->update($values);
            }
            $this->audit->record($account->id, $send ? 'story.sent' : 'story.saved', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: $projectId);
        });
    }

    /**
     * Takes in the dashboard's returns: a story sent earlier than the dashboard's return note becomes "returned" with that note, open for
     * correction, and the city's writers see it on their desk. Reads the website only; a re-sent story is never touched again.
     *
     * @return int how many stories were returned
     */
    public function syncReturns(): int
    {
        $returns = $this->progress->returns();
        if ($returns === []) {
            return 0;
        }
        $count = 0;
        $stories = DB::table('website_stories as s')->join('projects as p', 'p.id', '=', 's.project_id')->join('cities as c', 'c.id', '=', 'p.city_id')
            ->where('s.status', 'sent')->whereNull('s.deleted_at')->get(['s.id', 's.project_id', 's.sent_at', 'p.city_id', 'p.project_number', 'c.code']);
        foreach ($stories as $story) {
            $back = $returns[$story->code.'-'.(int) $story->project_number] ?? null;
            if ($back === null || strtotime($back['at']) <= strtotime((string) $story->sent_at)) {
                continue;
            }
            DB::transaction(function () use ($story, $back, &$count) {
                $changed = DB::table('website_stories')->where('id', $story->id)->where('status', 'sent')->update(['status' => 'returned', 'return_note' => $back['note'], 'updated_at' => now()]);
                if ($changed > 0) {
                    $count++;
                    $this->audit->record(null, 'story.returned', 'succeeded', (int) $story->city_id, subjectType: 'application_entity', subjectId: (int) $story->project_id);
                }
            });
        }

        return $count;
    }

    /** Opens a sent story again for correction. */
    public function reopen(WebAccount $account, int $projectId): void
    {
        $project = $this->project($account, $projectId);
        DB::transaction(function () use ($account, $project, $projectId) {
            $changed = DB::table('website_stories')->where('project_id', $projectId)->whereNull('deleted_at')->where('status', 'sent')
                ->update(['status' => 'draft', 'updated_at' => now()]);
            $changed > 0 && $this->audit->record($account->id, 'story.reopened', 'succeeded', (int) $project->city_id, subjectType: 'application_entity', subjectId: $projectId);
        });
    }

    /** The live project, for a writer of its city only; any other project is a 404. */
    private function project(WebAccount $account, int $projectId): object
    {
        $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.id', $projectId)->whereNull('p.deleted_at')
            ->first(['p.city_id', 'p.project_number', 'c.code']);
        abort_if($project === null || ! $this->access->check($account, (int) $project->city_id, self::WRITER), 404);

        return $project;
    }
}
