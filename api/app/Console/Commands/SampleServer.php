<?php

namespace App\Console\Commands;

use App\Services\Owner\ServerSampler;
use Illuminate\Console\Command;

/** L268.5, L276.4: the server's load, memory and disks; hourly the database and storage sizes and the disk alert. */
class SampleServer extends Command
{
    protected $signature = 'server:sample';

    protected $description = 'Sample the server load, memory and disks';

    public function handle(ServerSampler $sampler): int
    {
        $sample = $sampler->run();
        $this->line('Sampled the server at '.$sample->at?->toIso8601String().'.');

        return self::SUCCESS;
    }
}
