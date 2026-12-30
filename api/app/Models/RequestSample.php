<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 10 (L268.2, D90): one sampled request line. `conference_id` without a global scope, as
 * audit_logs (L260.3): written by requests:aggregate outside any conference, read by the system
 * owners only. No soft deletes: pruned after 30 days.
 */
class RequestSample extends Model
{
    public const REASONS = ['5xx', '4xx', 'slow', 'sample'];

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['at' => 'datetime', 'status' => 'integer', 'duration_ms' => 'integer', 'memory_mb' => 'float'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
