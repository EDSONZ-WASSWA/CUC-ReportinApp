<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 10 (L271.3): one step of an incident's checklist, with its tick (the day), note and who did it. */
class IncidentStep extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'done_on' => 'date'];
    }

    public function doer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by')->withTrashed();
    }
}
