<?php

namespace App\Console\Commands;

use App\Services\Accounts\Suspensions;
use Illuminate\Console\Command;

/**
 * Hourly (L246.4): a suspension lifts on the day after its `until`, in its conference's time. Each
 * lift is audited `user.unsuspend {automatic: true}` with no user. Hourly, so each conference's
 * suspensions lift within the hour after its own midnight; a sign-in lifts one at once.
 */
class LiftSuspensions extends Command
{
    protected $signature = 'users:lift-suspensions';

    protected $description = 'Lift the suspensions whose last day has passed';

    public function handle(): int
    {
        $count = Suspensions::liftEnded();
        $this->info("Lifted {$count} suspension(s).");

        return self::SUCCESS;
    }
}
