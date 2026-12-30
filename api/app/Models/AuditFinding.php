<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An auditor's (or the Executive Treasurer's) finding on a weekly report (L310.4): raised, answered by
 * a treasurer, confirmed by a pastor. An accepted correction becomes an audit adjustment.
 */
class AuditFinding extends Model
{
    use BelongsToConference, SoftDeletes;

    public const OPEN = 'open';

    public const ACCEPTED = 'accepted';

    public const DISPUTED = 'disputed';

    public const CLOSED = 'closed';

    /** L336.9: closed not applied because the row its correction names was no longer in the report. */
    public const REASON_ROW_REMOVED = 'row_removed';

    protected $table = 'audit_findings';

    protected $guarded = ['id', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return ['correction' => 'array', 'answered_at' => 'datetime', 'confirmed_at' => 'datetime'];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class)->withTrashed();
    }

    public function raiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    public function answerer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
