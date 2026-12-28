<?php

namespace App\Support;

use App\Models\Period;
use App\Support\Settings\Settings;

/**
 * L215.2: the day reporting starts in a conference (setting `reporting.starts_on`, the go-live
 * date). A period that ends before it is not expected: it is not missing or owed anywhere and gets
 * no reminder or overdue notice; a report sent for it still shows and counts as expected and sent.
 * Null (the default) expects every period. The one rule the Home, the roster across forms, the
 * district screens, My Forms, the send gate, the reminders and the overdue run share.
 */
final class ReportingStart
{
    /** The conference's reporting start date (Y-m-d), or null when every period is expected. */
    public static function on(?int $conferenceId = null): ?string
    {
        $value = Settings::instance()->get('reporting.starts_on', $conferenceId);

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    /** Is a report expected for the period: does it end on or after the reporting start date? */
    public static function expects(Period $period, ?int $conferenceId = null): bool
    {
        $start = self::on($conferenceId ?? (int) $period->conference_id);

        return $start === null || $period->ends_on->toDateString() >= $start;
    }
}
