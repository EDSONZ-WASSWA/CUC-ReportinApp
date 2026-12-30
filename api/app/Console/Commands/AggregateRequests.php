<?php

namespace App\Console\Commands;

use App\Services\Owner\ErrorSpike;
use App\Services\Owner\RequestAggregator;
use Illuminate\Console\Command;

/** L268.2, L276.3: the new request lines into the hourly statistics and the samples; then the error spike check. */
class AggregateRequests extends Command
{
    protected $signature = 'requests:aggregate';

    protected $description = 'Read the new request lines into the statistics and samples, and check for an error spike';

    public function handle(RequestAggregator $aggregator): int
    {
        $result = $aggregator->run();
        $alert = ErrorSpike::check();
        $this->line("Read {$result['lines']} request lines, kept {$result['samples']} samples".($alert !== null ? "; error spike alert sent ({$alert})." : '.'));

        return self::SUCCESS;
    }
}
