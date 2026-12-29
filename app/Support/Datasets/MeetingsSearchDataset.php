<?php

namespace App\Support\Datasets;

use App\Models\ProfessionMeeting;
use App\Support\ArabicSearch;
use Illuminate\Database\Eloquent\Builder;

/**
 * X4 W2b part 2: "Profession meetings" (MeetingSearch) as a workspace source: meetings with career, category, place and attendance, newest
 * first. There is no project. Aliases: profession_meetings, ci (city), cr (career), ps (sub category), pc (its category).
 * The Search page's career filter also matches a meeting's extra careers; here "career" is the meeting's own career, and "extra careers"
 * counts the others.
 */
final class MeetingsSearchDataset extends SearchTypeDataset
{
    public function mode(): string
    {
        return 'meetings';
    }

    public function cityColumn(): string
    {
        return 'profession_meetings.city_id';
    }

    /** A meeting belongs to a career and a city, never to a project. */
    public function projectColumn(): ?string
    {
        return null;
    }

    /** Meetings have no beneficiary. */
    public function personKey(): ?string
    {
        return null;
    }

    public function familyKey(): ?string
    {
        return null;
    }

    /** All on their ids. */
    protected function optionalJoins(): array
    {
        return ['cr', 'ps', 'pc'];
    }

    public function query(): Builder
    {
        return ProfessionMeeting::query()->join('cities as ci', 'ci.id', '=', 'profession_meetings.city_id')
            ->leftJoin('careers as cr', 'cr.id', '=', 'profession_meetings.career_id')
            ->leftJoin('project_subcategories as ps', 'ps.id', '=', 'profession_meetings.project_subcategory_id')
            ->leftJoin('project_categories as pc', 'pc.id', '=', 'ps.project_category_id');
    }

    protected function define(): array
    {
        $count = fn (string $key, string $column) => new Field($key, 'search.columns.'.$key, 'number', "COALESCE(profession_meetings.{$column}, 0)", aggregatable: true);

        return [
            new Field('meeting_id', 'search.columns.meeting_id', 'number', 'profession_meetings.id', filterable: false,
                cell: fn (object $row) => ['text' => (string) $row->col_meeting_id, 'href' => route('meetings.show', ['locale' => app()->getLocale(), 'meeting' => $row->col_meeting_id]), 'ltr' => true]),
            new Field('meeting_date', 'search.columns.meeting_date', 'date', 'profession_meetings.meeting_date', groupable: true),
            $this->lookupField('career', 'profession_meetings.career_id', 'careers'),
            $this->lookupField('category', 'ps.project_category_id', 'project_categories'),
            $this->lookupField('subcategory', 'profession_meetings.project_subcategory_id', 'project_subcategories'),
            new Field('place', 'search.columns.place', 'text', 'profession_meetings.place'),
            $count('invited', 'invited_count'),
            $count('attended', 'attendance_count'),
            $count('absent', 'absence_count'),
            new Field('extra_careers', 'search.columns.extra_careers', 'number',
                '(SELECT COUNT(*) FROM profession_meeting_careers mc WHERE mc.profession_meeting_id = profession_meetings.id AND mc.deleted_at IS NULL)', aggregatable: true),
            new Field('record_state', 'field.meeting.state', 'enum', 'profession_meetings.record_state', groupable: true,
                options: fn () => ['draft' => __('field.meeting.state_draft'), 'final' => __('field.meeting.state_final')]),
            new Field('city', 'search.columns.city', 'lookup', 'profession_meetings.city_id', groupable: true, options: self::names('cities')),
        ];
    }

    /**
     * The meetings list's career filter (X7 T7b): a meeting matches a profession when it is the meeting's own or one of its extra careers,
     * as the Search page does. Applied by the list in place of the plain `career` filter, which only sees the own career.
     *
     * @param  list<mixed>  $values
     */
    public static function applyCareerFilter(Builder $query, string $op, array $values): void
    {
        $listed = fn ($q) => $q->selectRaw('1')->from('profession_meeting_careers as xc')->whereColumn('xc.profession_meeting_id', 'profession_meetings.id')->whereNull('xc.deleted_at');
        $any = fn ($q) => $q->whereNotNull('profession_meetings.career_id')->orWhereExists($listed);
        $matches = fn ($q) => $q->whereIn('profession_meetings.career_id', $values)->orWhereExists(fn ($e) => $listed($e)->whereIn('xc.career_id', $values));
        match ($op) {
            'in' => $query->where($matches),
            'not_in' => $query->whereNot($matches),
            'empty' => $query->whereNot($any),
            'not_empty' => $query->where($any),
            default => null,
        };
    }

    public function defaultColumns(): array
    {
        return ['meeting_id', 'meeting_date', 'career', 'category', 'subcategory', 'place', 'invited', 'attended', 'absent'];
    }

    protected function rowSelect(): array
    {
        return ['profession_meetings.id as id'];
    }

    protected function defaultOrder(Builder $query): void
    {
        $query->orderByDesc('profession_meetings.meeting_date');
    }

    /** As the Search page: every word in the place or the names of the career, the sub category or the category. */
    public function search(Builder $query, string $text): Builder
    {
        foreach (array_slice(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 5) as $word) {
            $query->where(function (Builder $w) use ($word) {
                foreach (['profession_meetings.place', 'cr.name_ar', 'cr.name_en', 'ps.name_ar', 'ps.name_en', 'pc.name_ar', 'pc.name_en'] as $column) {
                    ArabicSearch::orWhereLike($w, $column, $word);
                }
            });
        }

        return $query;
    }
}
