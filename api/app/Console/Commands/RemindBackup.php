<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Services\BackupService;
use App\Services\NotificationService;
use App\Support\ConferenceClock;
use Illuminate\Console\Command;

/**
 * Daily reminder when no backup has succeeded in the last 26 hours (L242.3; was 7 days). Each conference's
 * IT admins are told under their own conference (L215.4), at most once a day per conference:
 * data.key 'backup-reminder:{date}' (that conference's date) dedupes.
 */
class RemindBackup extends Command
{
    protected $signature = 'backup:remind';

    protected $description = 'Remind backups.manage holders when the latest backup is stale';

    public function handle(): int
    {
        $hours = BackupService::hoursSinceLastSuccess();
        if ($hours !== null && $hours < BackupService::OVERDUE_HOURS) {
            return self::SUCCESS;
        }
        $age = $hours === null ? null : $hours / 24;

        // Users holding backups.manage — it_admin per Access::grants.
        $admins = BackupService::itAdmins();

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
