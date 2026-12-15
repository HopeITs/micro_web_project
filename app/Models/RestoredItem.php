<?php

namespace App\Models;

use App\Models\Base\CityModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @handwritten X14: one recovery lot; quantities disposed from it remain separate history rows.
 */
class RestoredItem extends CityModel
{
    protected $table = 'restored_items';

    protected function casts(): array
    {
        return [
            'city_id' => 'integer', 'legacy_id' => 'integer', 'purchase_id' => 'integer',
            'source_project_id' => 'integer', 'source_disposition_id' => 'integer',
            'quantity' => 'integer', 'lock_version' => 'integer',
            'current_new_price' => 'decimal:2', 'current_used_price' => 'decimal:2',
            'recovered_on' => 'date', 'priced_on' => 'date', 'source_refs' => 'array',
        ];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function sourceProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'source_project_id');
    }
}
