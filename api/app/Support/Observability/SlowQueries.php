<?php

namespace App\Support\Observability;

use App\Support\Logging\MaskSensitive;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Slow queries (L268.6): a query that took longer than `health.slow_query_ms` (default 500) is
 * written to `slow-queries-YYYY-MM-DD.jsonl` with its SQL and `?` placeholders, never its bindings,
 * plus the time, the route pattern and the request id. A query under the setting's lowest value
 * costs one comparison; the setting itself is read once per process, only when a query is slower.
 */
final class SlowQueries
{
    /** The lowest value the setting allows: anything faster is never slow. */
    public const FLOOR_MS = 100;

    private static ?int $threshold = null;

    private static bool $reading = false;

    public static function listen(): void
    {
        DB::listen(static function (QueryExecuted $query): void {
            if ($query->time < self::FLOOR_MS || self::$reading) {
                return;
            }
            self::record($query->sql, (float) $query->time);
        });
    }

    public static function record(string $sql, float $ms): void
    {
        if (! (bool) config('cuc.observability.slow_queries', true) || $ms < self::threshold()) {
            return;
        }
        $request = app()->bound('request') ? app('request') : null;
        RequestLines::append([
            'time' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'request_id' => RequestId::current(),
            'route' => $request !== null && $request->route() !== null ? RequestLines::routeOf($request) : null,
            'ms' => round($ms, 1),
            // Placeholders only: the bindings hold the values (L268.6); a literal that looks like a
            // name or a figure is masked as the logs are (L269.2).
            'sql' => mb_substr(MaskSensitive::text($sql), 0, 4000),
        ], RequestLines::SLOW_PREFIX);
    }

    /** The setting, read once (its own query never counts: `$reading`). */
    public static function threshold(): int
    {
        if (self::$threshold !== null) {
            return self::$threshold;
        }
        self::$reading = true;
        try {
            $settings = Settings::instance();
            $value = (int) $settings->get('health.slow_query_ms', $settings->homeConferenceId());
        } catch (Throwable) {
            $value = 500;
        } finally {
            self::$reading = false;
        }

        return self::$threshold = max(self::FLOOR_MS, $value);
    }

    /** Tests and a changed setting: read it again. */
    public static function forget(): void
    {
        self::$threshold = null;
    }
}
