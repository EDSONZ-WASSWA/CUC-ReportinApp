<?php

namespace App\Services;

use App\Models\Period;
use Carbon\CarbonImmutable;

/**
 * Creates reporting periods one year ahead (spec section 10):
 *  - monthly:   due the 5th day after the month ends
 *  - quarterly: calendar quarters, due the 5th day after the quarter ends
 *  - biannual:  January–June due 5 July, July–December due 5 January
 * Idempotent: re-running never duplicates (the unique key is conference+cycle+year+number).
 */
final class PeriodService
{
    public static function generate(int $conferenceId, ?int $throughYear = null): int
    {
        $now = CarbonImmutable::now();
        $throughYear ??= $now->year + 1;
        $created = 0;
        // Due-date rule (settings.manage): offset in days after period end; applies to periods
        // generated now — already-created periods keep their due_on.
        $offset = (int) (\App\Models\Setting::withoutGlobalScope('conference')
            ->where('conference_id', $conferenceId)->where('key', 'reporting.due_offset_days')
            ->value('value') ?? 5);

        for ($year = $now->year; $year <= $throughYear; $year++) {
            for ($month = 1; $month <= 12; $month++) {
                $created += self::make(
                    $conferenceId, 'monthly', $year, $month,
                    CarbonImmutable::create($year, $month, 1),
                    CarbonImmutable::create($year, $month, 1)->endOfMonth(),
                    CarbonImmutable::create($year, $month, 1)->endOfMonth()->addDays($offset),
                    CarbonImmutable::create($year, $month, 1)->format('F Y'),
                );
            }
            for ($quarter = 1; $quarter <= 4; $quarter++) {
                $startMonth = ($quarter - 1) * 3 + 1;
                $start = CarbonImmutable::create($year, $startMonth, 1);
                $end = $start->addMonths(2)->endOfMonth();
                $created += self::make(
                    $conferenceId, 'quarterly', $year, $quarter,
                    $start, $end, $end->addDays($offset),
                    "Q{$quarter} {$year}",
                );
            }
            foreach ([1 => [1, 6, 'January – June'], 2 => [7, 12, 'July – December']] as $half => [$startMonth, $endMonth, $name]) {
                $start = CarbonImmutable::create($year, $startMonth, 1);
                $end = CarbonImmutable::create($year, $endMonth, 1)->endOfMonth();
                $due = $half === 1
                    ? CarbonImmutable::create($year, 7, $offset)
                    : CarbonImmutable::create($year + 1, 1, $offset);
                $created += self::make($conferenceId, 'biannual', $year, $half, $start, $end, $due, "{$name} {$year}");
            }
        }

        return $created;
    }

    private static function make(
        int $conferenceId,
        string $cycle,
        int $year,
        int $number,
        CarbonImmutable $startsOn,
        CarbonImmutable $endsOn,
        CarbonImmutable $dueOn,
        string $label,
    ): int {
        $exists = Period::withoutGlobalScope('conference')
            ->where('conference_id', $conferenceId)
            ->where('cycle', $cycle)->where('year', $year)->where('number', $number)
            ->exists();
        if ($exists) {
            return 0;
        }
        Period::create([
            'conference_id' => $conferenceId,
            'cycle' => $cycle,
            'year' => $year,
            'number' => $number,
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $endsOn->toDateString(),
            'due_on' => $dueOn->toDateString(),
            'label' => $label,
        ]);

        return 1;
    }
}
