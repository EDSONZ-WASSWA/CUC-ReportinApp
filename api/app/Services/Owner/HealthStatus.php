<?php

namespace App\Services\Owner;

use App\Services\SystemHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Up or down (L276.2): the database answers and the scheduler ticked in the last 10 minutes. */
final class HealthStatus
{
    public const TICK_MINUTES = 10;

    /** @return array{ok: bool, database: bool, scheduler: bool, last_tick_at: ?string} */
    public static function check(): array
    {
        try {
            DB::select('select 1');
            $database = true;
        } catch (Throwable) {
            $database = false;
        }
        $tick = $database ? SystemHealth::scheduler()['last_tick_at'] : null;
        $scheduler = $tick !== null && CarbonImmutable::parse($tick)->greaterThanOrEqualTo(CarbonImmutable::now()->subMinutes(self::TICK_MINUTES));

        return ['ok' => $database && $scheduler, 'database' => $database, 'scheduler' => $scheduler, 'last_tick_at' => $tick];
    }
}
