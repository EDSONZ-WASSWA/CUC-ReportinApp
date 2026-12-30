<?php

namespace App\Console\Commands;

use App\Services\Owner\HealthPrune;
use Illuminate\Console\Command;

/** L268.3: what the health pages keep, pruned by age. */
class PruneHealth extends Command
{
    protected $signature = 'health:prune';

    protected $description = 'Prune the request files, request samples, hourly statistics and server samples by age';

    public function handle(HealthPrune $prune): int
    {
        $done = $prune->run();
        $this->line("Pruned {$done['files']} files, {$done['samples']} samples, {$done['stats']} hourly rows and {$done['server']} server samples.");

        return self::SUCCESS;
    }
}
