<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A giver's access or correction request (D47, L303.6). The IT admin logs it with the name as the
 * requester gave it; the church's district pastor, an associate or an officer carries it out, because
 * D2 keeps the IT admin away from giving by name.
 */
class GiverRightsRequest extends Model
{
    use BelongsToConference, SoftDeletes;

    public const TYPES = ['access', 'correction'];

    public const OPEN = 'open';

    protected $table = 'giver_rights_requests';

    protected $guarded = ['id', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return ['handled_at' => 'datetime'];
    }

    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class)->withTrashed();
    }

    public function giver(): BelongsTo
    {
        return $this->belongsTo(Giver::class)->withTrashed();
    }

    public function logger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'logged_by');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
