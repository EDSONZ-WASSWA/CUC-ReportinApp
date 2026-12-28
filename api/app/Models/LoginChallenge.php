<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * L238.3: the challenge a right password returns to an account with the second step on. Only its
 * sha256 is stored. Read at sign-in, before any conference is in context, by its hash: no tenant
 * scope, like users. No soft deletes (it holds secrets); pruned a day after it expires.
 */
class LoginChallenge extends Model
{
    use MassPrunable;

    /** Valid this long after the password step (L238.3). */
    public const MINUTES = 10;

    /** Wrong codes over every method before the challenge ends (L238.3). */
    public const MAX_ATTEMPTS = 5;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $hidden = ['token_hash', 'device_id_hash', 'email_code_hash'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'email_code_expires_at' => 'datetime',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attemptsLeft(): int
    {
        return max(0, self::MAX_ATTEMPTS - $this->attempts);
    }

    /** Unused, unexpired and with tries left. */
    public function isLive(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture() && $this->attemptsLeft() > 0;
    }

    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', now()->subDay());
    }
}
