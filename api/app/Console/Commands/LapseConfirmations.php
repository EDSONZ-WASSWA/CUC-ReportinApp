<?php

namespace App\Console\Commands;

use App\Models\Conference;
use App\Services\Accounts\Confirmations;
use App\Services\Treasury\AuditorAssignments;
use App\Support\CurrentConference;
use Illuminate\Console\Command;

/**
 * Hourly (L265.2): a seat or a delegation the officer named has not confirmed within 7 days lapses,
 * audited with no person, and whoever prepared it is told.
 */
class LapseConfirmations extends Command
{
    protected $signature = 'confirmations:lapse';

    protected $description = 'Lapse the seats and delegations their officer has not confirmed within 7 days';

    public function handle(): int
    {
        $count = 0;
        Conference::query()->each(function (Conference $conference) use (&$count) {
            $count += app(CurrentConference::class)->within($conference->id, fn () => Confirmations::lapse($conference->id));
            // Phase 11 (L310.2): an IT admin's auditor assignment the Executive Treasurer has not confirmed.
            $count += app(CurrentConference::class)->within($conference->id, fn () => AuditorAssignments::lapse($conference->id));
        });
        $this->info("Lapsed {$count} request(s).");

        return self::SUCCESS;
    }
}
