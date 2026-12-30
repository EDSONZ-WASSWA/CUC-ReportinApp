<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 10 (L270.6): a session's offline queue, as the app reports it (counts, ages and the last
 * error code; never what is queued). A tenant row; the portal reads it without the scope.
 */
class DeviceSyncState extends Model
{
    use BelongsToConference;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'queued' => 'integer', 'failed' => 'integer', 'oldest_queued_at' => 'datetime',
            'last_success_at' => 'datetime', 'reported_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
