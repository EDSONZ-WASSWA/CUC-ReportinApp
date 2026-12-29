<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * L207.1: a token deleted because its account was deactivated or rejected, by the sha256 hash
 * Sanctum stores. A log: no soft deletes, pruned after KEEP_DAYS by `model:prune` (routes/console.php).
 */
class RevokedToken extends Model
{
    use BelongsToConference, MassPrunable;

    /** L246.4: a suspension's tokens answer `401 account_suspended` while the account stays suspended. */
    public const REASONS = ['deactivated', 'rejected', 'suspended'];

    public const KEEP_DAYS = 180;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Older than KEEP_DAYS, in every conference (the schedule runs with no conference in context). */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope('conference')->where('revoked_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
