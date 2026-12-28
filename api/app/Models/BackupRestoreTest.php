<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A system owner's record that a backup was restored and checked (L242.5): the date, the result and
 * notes. Platform-wide like `backups`, so no conference scope.
 */
class BackupRestoreTest extends Model
{
    use SoftDeletes;

    protected $table = 'backup_restore_tests';

    protected $guarded = ['id', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return ['tested_on' => 'date'];
    }

    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    public function tester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tested_by');
    }
}
