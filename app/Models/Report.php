<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @handwritten Table `reports` (explicit, schema v1.9): a saved report of the Reports page. `pages` holds the author's text and
 * data definitions only, never computed values or records; `params` holds city ids and a year range. No city: values are computed
 * at view time within the cities and permissions of whoever views it. Write only through App\Services\Reports\Saved\SavedReportStore,
 * which checks the owner, the definitions and the text, and audits.
 */
class Report extends Model
{
    protected $table = 'reports';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'params' => 'array',
            'pages' => 'array',
            'is_shared' => 'boolean',
            'lock_version' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WebAccount::class, 'account_id');
    }

    /** The account's own reports plus those other accounts shared. */
    public function scopeReadableBy(Builder $query, int $accountId): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('account_id', $accountId)->orWhere('is_shared', true));
    }
}
