<?php

namespace App\Support\Datasets;

use App\Models\Attachment;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * X4 W2b part 2: "Attachments" (AttachmentSearch) as a workspace source: what is recorded for each project, by attachment type. Only the
 * list (never a stored path or a file). As on the Search page, per city only the attachments whose category the signed-in account holds the
 * grant for (attachments.personal, .legal, .financial); a type of no known category, or no type, needs all three.
 * Aliases: attachments, aty (its type), plus the shared project aliases.
 */
final class AttachmentsSearchDataset extends SearchTypeDataset
{
    public function mode(): string
    {
        return 'attachments';
    }

    /** aty on its id. */
    protected function optionalJoins(): array
    {
        return [...parent::optionalJoins(), 'aty'];
    }

    public function query(): Builder
    {
        $query = $this->withProject(Attachment::query(), 'attachments.project_id')
            ->leftJoin('attachment_types as aty', 'aty.id', '=', 'attachments.attachment_type_id');
        $account = auth()->user();
        $access = app(AccountAccess::class);
        $types = DB::table('attachment_types')->get(['id', 'category']);
        $cities = DB::table('cities')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $query->where(function (Builder $any) use ($account, $access, $types, $cities) {
            $any->whereRaw('1 = 0');
            if (! $account instanceof WebAccount) {
                return;
            }
            foreach ($cities as $city) {
                $granted = array_keys(array_filter(AccountAccess::ATTACHMENT_CATEGORIES, fn (string $grant) => $access->check($account, $city, $grant)));
                if ($granted === []) {
                    continue;
                }
                $all = count($granted) === count(AccountAccess::ATTACHMENT_CATEGORIES);
                $allowed = $types->filter(fn ($t) => in_array((string) $t->category, $granted, true) || ($all && ! isset(AccountAccess::ATTACHMENT_CATEGORIES[(string) $t->category])))->pluck('id')->all();
                $any->orWhere(fn (Builder $c) => $c->where('pr.city_id', $city)->where(function (Builder $t) use ($allowed, $all) {
                    $t->whereIn('attachments.attachment_type_id', $allowed ?: [0]);
                    $all && $t->orWhereNull('attachments.attachment_type_id');
                }));
            }
        });
    }

    protected function define(): array
    {
        return [
            ...$this->projectFields('project', ['number']),
            $this->applicantsField('beneficiary'), // the Search page lists every applicant here
            ...$this->projectFields('project', ['career']),
            $this->lookupField('attachment_type', 'attachments.attachment_type_id', 'attachment_types'),
            new Field('category', 'search.columns.category', 'enum', 'aty.category', groupable: true,
                options: fn () => DB::table('attachment_types')->whereNotNull('category')->distinct()->orderBy('category')->pluck('category', 'category')->all()),
            new Field('uploaded_at', 'search.columns.uploaded_at', 'date', 'attachments.uploaded_at', groupable: true),
            // ('category' here is the attachment's category, as on the Search page; the project's is not repeated.)
            ...$this->projectFields('project', ['city', 'state', 'subcategory', 'donor']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['number', 'beneficiary', 'career', 'attachment_type', 'category', 'uploaded_at', 'city'];
    }

    protected function rowSelect(): array
    {
        return ['attachments.id as id'];
    }
}
