<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A treasurer's proposal to merge two givers of a church, decided by a pastor (D93, L303.4). */
class GiverMergeProposal extends Model
{
    use BelongsToConference, SoftDeletes;

    public const PENDING = 'pending';

    public const STATUSES = ['pending', 'confirmed', 'refused', 'withdrawn'];

    protected $table = 'giver_merge_proposals';

    protected $guarded = ['id', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function keep(): BelongsTo
    {
        return $this->belongsTo(Giver::class, 'keep_giver_id')->withTrashed();
    }

    public function merge(): BelongsTo
    {
        return $this->belongsTo(Giver::class, 'merge_giver_id')->withTrashed();
    }

    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class);
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
