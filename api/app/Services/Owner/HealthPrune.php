<?php

namespace App\Services\Owner;

use App\Models\RequestSample;
use App\Models\ServerSample;
use App\Support\Observability\RequestLines;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `health:prune` (L268.3), daily: the request and slow-query files after 14 days, the request
 * samples after 30 days, the hourly statistics and the server samples after 400 days.
 */
final class HealthPrune
{
    public const FILE_DAYS = 14;

    public const SAMPLE_DAYS = 30;

    public const STATS_DAYS = 400;

    /** @return array{files: int, samples: int, stats: int, server: int} */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $files = 0;
        $oldest = $now->utc()->subDays(self::FILE_DAYS)->format('Y-m-d');
        foreach ([RequestLines::PREFIX, RequestLines::SLOW_PREFIX] as $prefix) {
            foreach (glob(RequestLines::directory().DIRECTORY_SEPARATOR.$prefix.'*'.RequestLines::SUFFIX) ?: [] as $path) {
                $day = substr(basename($path), strlen($prefix), 10);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 && $day < $oldest && @unlink($path)) {
                    $files++;
                }
            }
        }

        return [
            'files' => $files,
            'samples' => RequestSample::query()->where('at', '<', $now->subDays(self::SAMPLE_DAYS))->delete(),
            'stats' => DB::table('request_stats_hourly')->where('hour', '<', $now->subDays(self::STATS_DAYS))->delete(),
            'server' => ServerSample::query()->where('at', '<', $now->subDays(self::STATS_DAYS))->delete(),
        ];
    }
}
