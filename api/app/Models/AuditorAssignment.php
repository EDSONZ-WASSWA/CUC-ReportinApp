<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A church auditor's assignment to a church or a district, between two dates (L310.2, D51). */
class AuditorAssignment extends Model
{
    use BelongsToConference, SoftDeletes;

    protected $table = 'auditor_assignments';

    protected $guarded = ['id', 'created_at', 'updated_at', 'deleted_at'];

    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const DECLINED = 'declined';

    public const LAPSED = 'lapsed';

    /** L319.5: ended the day before its start, so it never granted anything. */
    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d',
            'lapses_at' => 'datetime', 'confirmed_at' => 'datetime', 'declined_at' => 'datetime', 'lapsed_at' => 'datetime',
        ];
    }

    /**
     * L310.2: pending until the Executive Treasurer confirms; only a confirmed assignment grants
     * anything. L319.5: one ended before it started is cancelled, whatever came before.
     */
    public function confirmation(): string
    {
        return match (true) {
            $this->isCancelled() => self::CANCELLED,
            $this->confirmed_at !== null => self::CONFIRMED,
            $this->declined_at !== null => self::DECLINED,
            $this->lapsed_at !== null => self::LAPSED,
            default => self::PENDING,
        };
    }

    public function isCancelled(): bool
    {
        return $this->ends_on !== null && $this->starts_on !== null && $this->ends_on->lessThan($this->starts_on);
    }

    /** L319.5: the assignments not cancelled (an end on or after the start, or none). */
    public function scopeNotCancelled(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhereColumn('ends_on', '>=', 'starts_on'));
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class)->withTrashed();
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class)->withTrashed();
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function ender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    /** Live on $date (Y-m-d). */
    public function liveOn(string $date): bool
    {
        return $this->starts_on->toDateString() <= $date && ($this->ends_on === null || $this->ends_on->toDateString() >= $date);
    }
}
