<?php

namespace App\Console\Commands;

use App\Models\Conference;
use App\Services\InterventionService;
use App\Support\CurrentConference;
use Illuminate\Console\Command;

/**
 * Nightly (L245.1): approved interventions whose grant has ended are marked `expired`, each audited
 * `intervention.expire` with no user. A grant already stops at its end time (`isLive`); this
 * records it, so the lists and filters read the stored status.
 */
class ExpireInterventions extends Command
{
    protected $signature = 'interventions:expire';

    protected $description = 'Mark approved interventions whose grant has ended as expired';

    public function handle(): int
    {
        $count = 0;
        Conference::query()->each(function (Conference $conference) use (&$count) {
            $count += app(CurrentConference::class)->within($conference->id, fn () => InterventionService::expire());
        });
        $this->info("Expired {$count} intervention(s).");

        return self::SUCCESS;
    }
}
