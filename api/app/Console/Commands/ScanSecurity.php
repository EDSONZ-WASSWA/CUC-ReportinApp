<?php

namespace App\Console\Commands;

use App\Services\Owner\SecurityScan;
use Illuminate\Console\Command;

/** L271.2, L283.3: the six suspicious-activity rules over the audit log; findings only, never a lock. */
class ScanSecurity extends Command
{
    protected $signature = 'security:scan';

    protected $description = 'Look for suspicious sign-in and giving activity in the audit log';

    public function handle(SecurityScan $scan): int
    {
        $this->line('New findings: '.$scan->run().'.');

        return self::SUCCESS;
    }
}
