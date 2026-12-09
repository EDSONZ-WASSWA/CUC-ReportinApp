<?php

namespace App\Models\Concerns;

use App\Models\Conference;
use App\Support\CurrentConference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant tables: queries only ever see rows of the current conference, and new rows are stamped with
 * it. With no conference in context (a guest or the Platform Owner) nothing tenant-scoped is visible.
 */
trait BelongsToConference
{
    public static function bootBelongsToConference(): void
    {
        static::addGlobalScope('conference', function (Builder $query) {
            $query->where($query->qualifyColumn('conference_id'), app(CurrentConference::class)->id() ?? 0);
        });

        static::creating(function ($model) {
            $model->conference_id ??= app(CurrentConference::class)->id();
        });
    }

    public function conference(): BelongsTo
    {
        return $this->belongsTo(Conference::class);
    }
}
