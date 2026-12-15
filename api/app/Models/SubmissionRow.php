<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Per-church row status inside a district submission (church_monthly):
 * the submission is one row per church, each row marches through
 * not_started → in_progress → filled independently.
 */
class SubmissionRow extends Model
{
    use BelongsToConference, SoftDeletes;

    protected $table = 'submission_rows';

    protected $guarded = ['id', 'alive_key', 'conference_key', 'created_at', 'updated_at', 'deleted_at'];

    public const STATUSES = ['not_started', 'in_progress', 'filled', 'needs_correction'];

    protected function casts(): array
    {
        return ['row_updated_at' => 'datetime', 'completeness_pct' => 'float'];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
