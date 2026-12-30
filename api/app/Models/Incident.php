<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 10 (D47, L271.3): a data breach and its checklist. What was affected is a list of
 * categories, never the data. Platform-wide; never deleted.
 */
class Incident extends Model
{
    public const CATEGORIES = ['accounts', 'contact_details', 'giving', 'reports', 'backups', 'hosting', 'other'];

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['found_at' => 'datetime', 'closed_at' => 'datetime', 'categories' => 'array'];
    }

    public function steps(): HasMany
    {
        return $this->hasMany(IncidentStep::class)->orderBy('position');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withTrashed();
    }
}
