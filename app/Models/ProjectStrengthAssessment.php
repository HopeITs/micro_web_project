<?php

namespace App\Models;

use App\Models\Base\CityModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `project_strength_assessments` (city).
 *
 * @handwritten Generated once by tools/schema/generate-models.php from the approved unified schema; X9.3 added the answer lists below.
 * The fixed keys of each answer (the schema note of the table) are the keys of config/strength.php marks and lang/{ar,en}/strength.php options.
 */
class ProjectStrengthAssessment extends CityModel
{
    /** Answer column => allowed values (the order is the order of the choices on the form). */
    public const CHOICES = [
        'profession_type' => ['specialized', 'simple'],
        'experience' => ['none', 'less_1', '1_3', 'more_3', 'strong'],
        'market_demand' => ['none', 'expectations', 'potential', 'actual'],
        'place_status' => ['owned', 'furoogh', 'loan', 'rent'],
        'dedication' => ['none', 'partial', 'full'],
        'employment' => ['needs_wont', 'seasonal', 'one', 'no_need_or_more'],
        'marketing' => ['none', 'luck', 'simple', 'proven'],
        'license' => ['needs_wont', 'will_get', 'have_or_no_need'],
        'competition' => ['saturated', 'high', 'medium', 'low'],
        'debt' => ['needs', 'no_need'],
    ];

    /** The six amounts, in the currency of the assessment. */
    public const AMOUNTS = ['annual_rent', 'setup_cost', 'monthly_operating', 'monthly_salaries', 'monthly_revenue', 'debt_amount'];

    protected $table = 'project_strength_assessments';

    protected function casts(): array
    {
        return [
            'city_id' => 'integer',
            'legacy_id' => 'integer',
            'project_id' => 'integer',
            'exchange_rate' => 'decimal:4',
            'annual_rent' => 'decimal:2',
            'setup_cost' => 'decimal:2',
            'monthly_operating' => 'decimal:2',
            'monthly_salaries' => 'decimal:2',
            'monthly_revenue' => 'decimal:2',
            'debt_amount' => 'decimal:2',
            'lock_version' => 'integer',
            'created_by_account_id' => 'integer',
            'updated_by_account_id' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function createdByAccount(): BelongsTo
    {
        return $this->belongsTo(WebAccount::class, 'created_by_account_id');
    }

    public function updatedByAccount(): BelongsTo
    {
        return $this->belongsTo(WebAccount::class, 'updated_by_account_id');
    }
}
