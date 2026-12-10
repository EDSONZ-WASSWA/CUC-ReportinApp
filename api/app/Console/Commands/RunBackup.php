<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;

/** Scheduled weekly + manual `php artisan backup:run`. */
class RunBackup extends Command
{
    protected $signature = 'backup:run';

    protected $description = 'Dump the database to a gzip file under storage/app/backups';

    public function handle(): int
    {
        $backup = BackupService::run();
        $this->info("Backup written: {$backup->path} ({$backup->size} bytes)");

        return self::SUCCESS;
    }
}
