<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One fund's (or one combined group's) total of a final weekly report (L307.1). Amounts are
 * decimal(20,4) strings; roll-ups sum them in SQL.
 */
class TreasuryWeekTotal extends Model
{
    use BelongsToConference, SoftDeletes;

    public const LINE_FUND = 'fund';

    public const LINE_GROUP = 'group';

    protected $table = 'treasury_week_totals';

    protected $guarded = ['id', 'alive_key', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return [
            'sabbath_on' => 'date:Y-m-d', 'amount' => 'decimal:4', 'remitted' => 'decimal:4', 'retained' => 'decimal:4',
            'is_final' => 'boolean', 'finalised_at' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class)->withTrashed();
    }
}
