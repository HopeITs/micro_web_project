<?php

namespace App\Models;

use App\Models\Base\CityModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @handwritten X14: one partial sale, free handover or destruction; a later recovery keeps its link here.
 */
class RestoredDisposition extends CityModel
{
    protected $table = 'restored_dispositions';

    protected function casts(): array
    {
        return [
            'city_id' => 'integer', 'legacy_id' => 'integer', 'restored_item_id' => 'integer',
            'target_project_id' => 'integer', 'quantity' => 'integer', 'amount' => 'decimal:2',
            'occurred_on' => 'date', 'source_refs' => 'array',
        ];
    }

    public function restoredItem(): BelongsTo
    {
        return $this->belongsTo(RestoredItem::class);
    }

    public function targetProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'target_project_id');
    }

    public function returnedLots(): HasMany
    {
        return $this->hasMany(RestoredItem::class, 'source_disposition_id');
    }
}
