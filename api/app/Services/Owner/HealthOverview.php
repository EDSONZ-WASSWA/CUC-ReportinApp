<?php

namespace App\Services\Owner;

use App\Models\OwnerAlertSent;
use App\Models\ServerSample;
use App\Services\SystemHealth;
use App\Support\Observability\RequestLines;
use App\Support\Observability\ReverseLines;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The portal's Health page (L268.4): response times from the histogram, the error rate, the
 * busiest and slowest routes over the last hour, day or 30 days with a line each, the server's
 * load, memory and disks, and the platform's checks. Route patterns and counts only.
 */
final class HealthOverview
{
    public const RANGES = ['hour', 'day', 'month'];

    /** @return array{from: CarbonImmutable, line_from: CarbonImmutable, unit: string, points: int} */
    public static function window(string $range, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->utc();

        return match ($range) {
            // The hour: the current hour and the one before; the line shows the last 12 hours.
            'hour' => ['from' => $now->subHour()->startOfHour(), 'line_from' => $now->subHours(11)->startOfHour(), 'unit' => 'hour', 'points' => 12],
            'month' => ['from' => $now->subDays(29)->startOfDay(), 'line_from' => $now->subDays(29)->startOfDay(), 'unit' => 'day', 'points' => 30],
            default => ['from' => $now->subHours(23)->startOfHour(), 'line_from' => $now->subHours(23)->startOfHour(), 'unit' => 'hour', 'points' => 24],
        };
    }

    /** @return array<string, mixed> */
    public static function traffic(string $range, ?CarbonImmutable $now = null): array
    {
        $window = self::window($range, $now);
        $buckets = [...array_keys(RequestAggregator::BUCKETS), RequestAggregator::OVER];
        $sums = array_map(fn ($b) => "coalesce(sum({$b}), 0) as {$b}", $buckets);
        $totals = DB::table('request_stats_hourly')->where('hour', '>=', $window['from'])
            ->selectRaw(implode(', ', ['coalesce(sum(count), 0) as count', 'coalesce(sum(count_4xx), 0) as count_4xx',
                'coalesce(sum(count_5xx), 0) as count_5xx', 'coalesce(sum(total_ms), 0) as total_ms', 'coalesce(max(max_ms), 0) as max_ms', ...$sums]))
            ->first();
        $histogram = [];
        foreach ($buckets as $bucket) {
            $histogram[$bucket] = (int) ($totals->{$bucket} ?? 0);
        }
        $count = (int) ($totals->count ?? 0);
        $routes = DB::table('request_stats_hourly')->where('hour', '>=', $window['from'])
            ->groupBy('method', 'route')
            ->selectRaw('method, route, sum(count) as count, sum(count_5xx) as count_5xx, sum(total_ms) as total_ms, max(max_ms) as max_ms')
            ->get();
        $busiest = $routes->sortByDesc('count')->take(8)->values();
        $slowest = $routes->filter(fn ($r) => (int) $r->count > 0)
            ->sortByDesc(fn ($r) => (int) $r->total_ms / max(1, (int) $r->count))->take(8)->values();

        return [
            'count' => $count,
            'count_4xx' => (int) ($totals->count_4xx ?? 0),
            'count_5xx' => (int) ($totals->count_5xx ?? 0),
            'error_pct' => $count === 0 ? null : round((int) $totals->count_5xx * 100 / $count, 2),
            'avg_ms' => $count === 0 ? null : (int) round((int) $totals->total_ms / $count),
            'max_ms' => (int) ($totals->max_ms ?? 0),
            'p50' => self::percentile($histogram, 50),
            'p95' => self::percentile($histogram, 95),
            'busiest' => $busiest->all(),
            'slowest' => $slowest->all(),
            'series' => self::series($window),
        ];
    }

    /**
     * The upper bound (ms) of the histogram bucket the percentile falls in; null without data.
     * The last bucket has no bound: "over 5000".
     *
     * @param  array<string, int>  $histogram
     */
    public static function percentile(array $histogram, int $pct): ?string
    {
        $total = array_sum($histogram);
        if ($total === 0) {
            return null;
        }
        $rank = (int) ceil($total * $pct / 100);
        $seen = 0;
        foreach ($histogram as $bucket => $n) {
            $seen += $n;
            if ($seen >= $rank) {
                return isset(RequestAggregator::BUCKETS[$bucket]) ? '≤ '.RequestAggregator::BUCKETS[$bucket] : '> 5000';
            }
        }

        return '> 5000';
    }

    /** @return array{labels: list<string>, count: list<int>, errors: list<int>, avg_ms: list<int>} */
    private static function series(array $window): array
    {
        $rows = DB::table('request_stats_hourly')->where('hour', '>=', $window['line_from'])
            ->get(['hour', 'count', 'count_5xx', 'total_ms']);
        $format = $window['unit'] === 'day' ? 'Y-m-d' : 'Y-m-d H:00';
        $points = [];
        for ($i = 0; $i < $window['points']; $i++) {
            $at = $window['unit'] === 'day' ? $window['line_from']->addDays($i) : $window['line_from']->addHours($i);
            $points[$at->format($format)] = ['count' => 0, 'errors' => 0, 'total_ms' => 0];
        }
        foreach ($rows as $row) {
            $key = CarbonImmutable::parse((string) $row->hour, 'UTC')->format($format);
            if (! isset($points[$key])) {
                continue;
            }
            $points[$key]['count'] += (int) $row->count;
            $points[$key]['errors'] += (int) $row->count_5xx;
            $points[$key]['total_ms'] += (int) $row->total_ms;
        }

        return [
            'labels' => array_keys($points),
            'count' => array_values(array_map(fn ($p) => $p['count'], $points)),
            'errors' => array_values(array_map(fn ($p) => $p['errors'], $points)),
            'avg_ms' => array_values(array_map(fn ($p) => $p['count'] > 0 ? (int) round($p['total_ms'] / $p['count']) : 0, $points)),
        ];
    }

    /** @return array{latest: ?ServerSample, load: list<float>, sizes: array{database: ?int, storage_app: ?int}} */
    public static function server(string $range, ?CarbonImmutable $now = null): array
    {
        $window = self::window($range, $now);
        $latest = ServerSample::query()->orderByDesc('at')->orderByDesc('id')->first();
        $sized = ServerSample::query()->whereNotNull('database_bytes')->orderByDesc('at')->orderByDesc('id')->first();
        $load = ServerSample::query()->where('at', '>=', $window['line_from'])->whereNotNull('load_1')
            ->orderBy('at')->limit(2000)->pluck('load_1')->map(fn ($v) => (float) $v)->all();

        return [
            'latest' => $latest,
            'load' => $load,
            'sizes' => ['database' => $sized?->database_bytes, 'storage_app' => $sized?->storage_app_bytes],
        ];
    }

    /**
     * The newest slow queries of the last two days (SQL with placeholders), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function slowQueries(int $limit = 10, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $out = [];
        foreach ([$now, $now->subDay()] as $day) {
            foreach (ReverseLines::read(RequestLines::pathFor($day, RequestLines::SLOW_PREFIX)) as $raw) {
                $line = json_decode($raw, true);
                if (is_array($line)) {
                    $out[] = $line;
                }
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function platform(): array
    {
        return [
            'status' => HealthStatus::check(),
            'queue' => SystemHealth::queue(),
            'tasks' => SystemHealth::tasks(),
            'backup' => SystemHealth::backup(),
            'alerts' => OwnerAlertSent::query()->orderByDesc('sent_at')->orderByDesc('id')->limit(5)->get(),
        ];
    }
}
