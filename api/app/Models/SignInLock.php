<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * L240.2: a growing lockout of one sign-in identifier, or of one account's second step. Read at
 * sign-in by its hash, before any conference is in context: no tenant scope. No soft deletes: an
 * unlock deletes it; the rest are pruned a week after their lock ended (App\Services\Auth\SignInLocks).
 */
class SignInLock extends Model
{
    use MassPrunable;

    public const IDENTIFIER = 'identifier';

    public const SECOND_STEP = 'second_step';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['level' => 'integer', 'locked_until' => 'datetime', 'last_locked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prunable(): Builder
    {
        return static::query()->where(fn (Builder $q) => $q->whereNull('locked_until')->orWhere('locked_until', '<', now()->subDays(7)));
    }
}
