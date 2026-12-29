<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A person's request to close their own account (L254.2), and the IT admin's decision. */
class AccountDeletionRequest extends Model
{
    use BelongsToConference, SoftDeletes;

    public const PENDING = 'pending';

    public const CLOSED = 'closed';

    public const REFUSED = 'refused';

    public const WITHDRAWN = 'withdrawn';

    public const STATUSES = [self::PENDING, self::CLOSED, self::REFUSED, self::WITHDRAWN];

    protected $table = 'account_deletion_requests';

    /** Generated and system columns are never mass-assigned. */
    protected $guarded = ['id', 'pending_key', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    /** The account, soft-deleted ones included, so the queue always names it (a closed one is "Former user #id"). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }
}
