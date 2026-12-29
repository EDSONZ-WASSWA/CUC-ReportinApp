<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The last run of one scheduled command (L252.1), updated in place by the scheduler's hooks
 * (App\Support\ScheduledTasks). Platform-wide, like backups: no conference scope.
 */
class ScheduledTaskRun extends Model
{
    use SoftDeletes;

    public const SUCCESS = 'success';

    public const FAILURE = 'failure';

    protected $table = 'scheduled_task_runs';

    protected $guarded = ['id', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return [
            'last_started_at' => 'datetime',
            'last_finished_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'last_exit_code' => 'integer',
            'last_duration_ms' => 'integer',
        ];
    }
}
