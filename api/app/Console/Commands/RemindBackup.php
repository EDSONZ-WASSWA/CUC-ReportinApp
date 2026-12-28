<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\User;
use App\Services\BackupService;
use App\Services\NotificationService;
use App\Support\Access;
use App\Support\ConferenceClock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daily reminder when the newest backup is older than 7 days (or none exists). Each conference's
 * IT admins are told under their own conference (L215.4), at most once a day per conference:
 * data.key 'backup-reminder:{date}' (that conference's date) dedupes.
 */
class RemindBackup extends Command
{
    protected $signature = 'backup:remind';

    protected $description = 'Remind backups.manage holders when the latest backup is stale';

    public function handle(): int
    {
        $age = BackupService::lastBackupAgeDays();
        if ($age !== null && $age < 7) {
            return self::SUCCESS;
        }

        // Users holding backups.manage — it_admin per Access::grants (spatie role,
        // team-scoped; the join sidesteps the per-request team context).
        $admins = User::query()
            ->where('users.status', 'approved')
            ->whereIn('users.id', DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', User::class)
                ->where('roles.name', Access::IT_ADMIN)
                ->select('model_has_roles.model_id'))
            ->get();

        foreach ($admins->groupBy('conference_id') as $conferenceId => $group) {
            $conferenceId = (int) $conferenceId;
            $key = 'backup-reminder:'.ConferenceClock::today($conferenceId);
            $already = AppNotification::withoutGlobalScope('conference')->where('conference_id', $conferenceId)
                ->where('data->key', $key)->exists();
            if ($already) {
                continue;
            }
            NotificationService::notify($group, $conferenceId, 'backup_reminder', [
                'days' => $age === null ? 'no' : (string) ((int) $age),
            ], ['key' => $key]);
        }

        return self::SUCCESS;
    }
}
