<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One issue of the IT admin's support log (L253). The description and the resolution are the IT
 * admin's own words; they never go into the audit log. No report content.
 */
class SupportIssue extends Model
{
    use BelongsToConference, SoftDeletes;

    public const OPEN = 'open';

    public const IN_PROGRESS = 'in_progress';

    public const ESCALATED = 'escalated';

    public const RESOLVED = 'resolved';

    public const STATUSES = [self::OPEN, self::IN_PROGRESS, self::ESCALATED, self::RESOLVED];

    /** Not yet resolved: the console's queue (L250.1). */
    public const UNRESOLVED = [self::OPEN, self::IN_PROGRESS, self::ESCALATED];

    public const CATEGORIES = ['sign_in', 'submission', 'upload', 'offline_sync', 'security', 'other'];

    protected $table = 'support_issues';

    protected $guarded = ['id', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return ['escalated_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
