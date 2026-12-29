<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class OfficerAssistant extends Model
{
    use BelongsToConference, SoftDeletes;

    protected $table = 'officer_assistants';

    /** Generated and system columns are never mass-assigned. */
    protected $guarded = ['id', 'alive_key', 'conference_key', 'subject_key', 'active_pastor_district', 'created_at', 'updated_at', 'deleted_at'];

    /** L265.2: a seat grants only once the officer named in it confirms. */
    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const DECLINED = 'declined';

    public const LAPSED = 'lapsed';

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'lapses_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /** The IT admin who prepared the seat (L265.2); null on seats made before. */
    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assistant_user_id');
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_user_id');
    }
}
