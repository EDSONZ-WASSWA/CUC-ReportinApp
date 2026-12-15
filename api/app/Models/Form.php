<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Form extends Model
{
    use BelongsToConference, SoftDeletes;

    protected $table = 'forms';

    /** Generated and system columns are never mass-assigned. */
    protected $guarded = ['id', 'alive_key', 'conference_key', 'subject_key', 'active_pastor_district', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return [
            'due_rule' => 'array',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(FormVersion::class, 'current_version_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(FormVersion::class);
    }

    public function draftVersion(): ?FormVersion
    {
        return $this->versions()->whereNull('published_at')->latest('version')->first();
    }

    /** Clean Title-Case name for lists/filters; the verbatim title stays on the form. */
    public function displayName(): string
    {
        return $this->display_name ?? $this->name;
    }

    /**
     * Effective due date for this form in a period. Periods are shared per cycle, so a
     * per-form override (due_rule.offset_days) is applied at read time on top of the
     * period end; otherwise the generated periods.due_on stands.
     *
     * Anchored in Africa/Kampala: deadlines mean "end of that day in Kampala", so callers
     * doing ->endOfDay()->isPast() compare against the right absolute moment regardless of
     * the app timezone. toDateString() still yields the same calendar date.
     */
    public function dueOn(Period $period): \Illuminate\Support\Carbon
    {
        $offset = $this->due_rule['offset_days'] ?? null;
        $date = $offset === null ? $period->due_on : $period->ends_on->copy()->addDays((int) $offset);

        return \Illuminate\Support\Carbon::parse($date->toDateString(), 'Africa/Kampala');
    }

    /**
     * The version a new draft in the given period is filled against: the version that was
     * current when the period opened (latest published before starts_on). Falls back to the
     * earliest published version for periods that predate any publish.
     */
    public function versionForPeriod(Period $period): ?FormVersion
    {
        $published = $this->versions()->whereNotNull('published_at')->orderBy('version')->get();
        $open = $period->starts_on->startOfDay();
        $eligible = $published->filter(fn (FormVersion $v) => $v->published_at->lt($open));

        return $eligible->last() ?? $published->first();
    }
}
