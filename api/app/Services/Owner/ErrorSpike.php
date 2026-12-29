<?php

namespace App\Services\Owner;

use App\Notifications\SystemAlertNotification;
use App\Services\BackupService;
use App\Services\OwnerAlerts;
use App\Support\Observability\RequestLines;
use App\Support\Observability\ReverseLines;
use App\Support\Owner\PortalUrl;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * L276.3: `alerts.error_spike_count` (20) or more 5xx answers in the last 15 minutes that are also
 * `alerts.error_spike_pct` (5) % or more of the requests then. Read from the request lines
 * backwards; sent at most once an hour, naming the top routes and error codes with their counts.
 * L283.5: maintenance answers (`error_code: maintenance`) are left out.
 */
final class ErrorSpike
{
    public const MINUTES = 15;

    public const ONCE_EVERY_SECONDS = 3600;

    /**
     * @return array{total: int, errors: int, routes: array<string, int>, codes: array<string, int>}
     */
    public static function window(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $since = $now->utc()->subMinutes(self::MINUTES);
        $out = ['total' => 0, 'errors' => 0, 'routes' => [], 'codes' => []];
        $days = array_unique([$now->utc()->format('Y-m-d'), $since->format('Y-m-d')]);
        foreach ($days as $day) {
            foreach (ReverseLines::read(RequestLines::pathFor(CarbonImmutable::parse($day, 'UTC'))) as $raw) {
                $line = json_decode($raw, true);
                if (! is_array($line)) {
                    continue;
                }
                try {
                    $time = CarbonImmutable::parse((string) ($line['time'] ?? ''));
                } catch (Throwable) {
                    continue;
                }
                if ($time->lt($since)) {
                    break; // the file is in time order: everything before is older
                }
                // L283.5: a maintenance answer is not a server error, and not a request of the window.
                if ($time->gt($now) || ($line['error_code'] ?? null) === 'maintenance') {
                    continue;
                }
                $out['total']++;
                if ((int) ($line['status'] ?? 0) >= 500) {
                    $out['errors']++;
                    $route = (string) ($line['route'] ?? '');
                    $code = (string) ($line['error_code'] ?? '') ?: (string) $line['status'];
                    $out['routes'][$route] = ($out['routes'][$route] ?? 0) + 1;
                    $out['codes'][$code] = ($out['codes'][$code] ?? 0) + 1;
                }
            }
        }
        arsort($out['routes']);
        arsort($out['codes']);

        return $out;
    }

    /** Checks the window and sends the alert when it is a spike. Returns the level used, or null. */
    public static function check(?CarbonImmutable $now = null): ?string
    {
        $settings = Settings::instance();
        $minCount = max(1, (int) $settings->system('alerts.error_spike_count'));
        $minPct = max(1, (int) $settings->system('alerts.error_spike_pct'));
        $window = self::window($now);
        if ($window['errors'] < $minCount || $window['total'] === 0
            || $minPct * $window['total'] > $window['errors'] * 100) {
            return null;
        }
        $pct = (int) round($window['errors'] * 100 / $window['total']);

        return OwnerAlerts::sendAtMostEvery(self::ONCE_EVERY_SECONDS, new SystemAlertNotification('error_spike', [
            'count' => (string) $window['errors'],
            'total' => (string) $window['total'],
            'pct' => (string) $pct,
            'minutes' => (string) self::MINUTES,
            'routes' => self::top($window['routes']),
            'codes' => self::top($window['codes']),
        ], PortalUrl::to('/requests?status=5xx')), BackupService::itAdmins());
    }

    /** "route (n), route (n)": route patterns and error codes only, never a value. */
    private static function top(array $counts, int $limit = 5): string
    {
        $parts = [];
        foreach (array_slice($counts, 0, $limit, true) as $key => $n) {
            $parts[] = "{$key} ({$n})";
        }

        return implode(', ', $parts);
    }
}
