<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One backup run of the whole database (L242). Not a tenant row: a backup holds every conference,
 * so it has no conference scope; `conference_id` is the conference of the person who ran it.
 * A row made before phase 9 is a plaintext dump (`encrypted` false), never served again.
 */
class Backup extends Model
{
    use SoftDeletes;

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    protected $table = 'backups';

    /** Generated and system columns are never mass-assigned. */
    protected $guarded = ['id', 'alive_key', 'conference_key', 'subject_key', 'active_pastor_district', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return [
            'downloaded_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'encrypted' => 'boolean',
            'manifest' => 'array',
            'size' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function restoreTests(): HasMany
    {
        return $this->hasMany(BackupRestoreTest::class);
    }
}
