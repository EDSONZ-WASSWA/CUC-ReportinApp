<?php

namespace App\Console\Commands;

use App\Exceptions\AppException;
use App\Models\Backup;
use App\Services\BackupService;
use Illuminate\Console\Command;

/** Scheduled daily (L242.3), and by hand: `php artisan backup:run`. */
class RunBackup extends Command
{
    protected $signature = 'backup:run';

    protected $description = 'Dump the database to an encrypted file under storage/app/backups';

    public function handle(): int
    {
        try {
            $backup = BackupService::run(null, 'schedule');
        } catch (AppException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($backup->status !== Backup::SUCCEEDED) {
            $this->error("Backup {$backup->id} failed: {$backup->error_code}");

            return self::FAILURE;
        }
        $this->info("Backup written: {$backup->file_name} ({$backup->size} bytes, sha256 {$backup->sha256})");

        return self::SUCCESS;
    }
}
