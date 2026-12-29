<?php

namespace App\Services\Owner;

use App\Models\Conference;
use App\Models\RequestSample;
use App\Models\User;
use App\Support\Observability\RequestId;
use App\Support\Observability\RequestLines;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * `requests:aggregate` (L268.2): reads the request lines written since the last run, from the byte
 * offset it keeps per day file, into `request_stats_hourly` (count, errors, durations and a
 * histogram per route pattern and hour) and copies into `request_samples` every 5xx, every 4xx
 * other than 401 and 404, every request over a second and 1 in 20 of the rest. L283.5: a
 * maintenance answer counts in the statistics (as a 5xx) but is never a sample. L283.6: at most
 * 20,000 lines or 8 MB a run, in batches of 2,000, the offset saved after each.
 */
final class RequestAggregator
{
    /** The histogram's upper bounds in ms; the last bucket takes the rest. */
    public const BUCKETS = ['le_100' => 100, 'le_250' => 250, 'le_500' => 500, 'le_1000' => 1000, 'le_2500' => 2500, 'le_5000' => 5000];

    public const OVER = 'over_5000';

    public const SLOW_MS = 1000;

    /** 1 in this many ordinary requests is kept as a sample (chosen by the request id, so a rerun keeps the same ones). */
    public const SAMPLE_ONE_IN = 20;

    /** L283.6: a run reads at most this many lines and bytes, in batches, so a long cron outage is caught up over several runs. */
    public const MAX_LINES = 20000;

    public const MAX_BYTES = 8 * 1024 * 1024;

    public const BATCH_LINES = 2000;

    /**
     * Reads what is new. Returns how many lines were read and how many samples were kept.
     *
     * @return array{lines: int, samples: int}
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $offsets = self::offsets();
        $days = [$now->utc()->subDay()->format('Y-m-d'), $now->utc()->format('Y-m-d')];
        $lines = 0;
        $samples = 0;
        foreach ($days as $day) {
            $path = RequestLines::pathFor(CarbonImmutable::parse($day, 'UTC'));
            if (! is_file($path)) {
                continue;
            }
            $bytes = 0;
            while ($lines < self::MAX_LINES && $bytes < self::MAX_BYTES) {
                $from = (int) ($offsets[$day] ?? 0);
                $read = RequestLines::readFrom($path, $from, min(self::BATCH_LINES, self::MAX_LINES - $lines), self::MAX_BYTES - $bytes);
                if ($read['offset'] === $from) {
                    break; // nothing new (or only a line still being written)
                }
                if ($read['lines'] !== []) {
                    $samples += $this->store($read['lines']);
                    $lines += count($read['lines']);
                }
                // A file replaced since the last run starts again at 0 (readFrom), so the count is of bytes read.
                $bytes += $read['offset'] - ($read['offset'] < $from ? 0 : $from);
                $offsets[$day] = $read['offset'];
                // Saved after each batch, so a long backlog is caught up over several runs. A run stopped
                // between store() and saveOffsets() may count that one batch (at most 2,000 lines) twice.
                self::saveOffsets(array_intersect_key($offsets, array_flip($days)));
            }
        }
        // Only the two days still read are kept.
        self::saveOffsets(array_intersect_key($offsets, array_flip($days)));

        return ['lines' => $lines, 'samples' => $samples];
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function store(array $lines): int
    {
        $stats = [];
        $samples = [];
        foreach ($lines as $line) {
            $time = self::time($line['time'] ?? null);
            $method = strtoupper(substr((string) ($line['method'] ?? ''), 0, 8));
            $route = mb_substr((string) ($line['route'] ?? ''), 0, 191);
            if ($time === null || $method === '' || $route === '') {
                continue;
            }
            $status = (int) ($line['status'] ?? 0);
            $ms = max(0, (int) ($line['duration_ms'] ?? 0));
            $hour = $time->startOfHour()->format('Y-m-d H:i:s');
            $key = $hour.'|'.$method.'|'.$route;
            $row = $stats[$key] ?? ['hour' => $hour, 'method' => $method, 'route' => $route, 'count' => 0, 'count_4xx' => 0,
                'count_5xx' => 0, 'total_ms' => 0, 'max_ms' => 0] + array_fill_keys([...array_keys(self::BUCKETS), self::OVER], 0);
            $row['count']++;
            $row['count_4xx'] += $status >= 400 && $status < 500 ? 1 : 0;
            $row['count_5xx'] += $status >= 500 ? 1 : 0;
            $row['total_ms'] += $ms;
            $row['max_ms'] = max($row['max_ms'], $ms);
            $row[self::bucketOf($ms)]++;
            $stats[$key] = $row;

            $reason = self::reasonOf($status, $ms, (string) ($line['request_id'] ?? ''), is_string($line['error_code'] ?? null) ? $line['error_code'] : null);
            if ($reason !== null) {
                $samples[] = self::sample($line, $time, $method, $route, $status, $ms, $reason);
            }
        }

        DB::transaction(function () use ($stats, &$samples) {
            foreach ($stats as $row) {
                $existing = DB::table('request_stats_hourly')->where('hour', $row['hour'])->where('method', $row['method'])
                    ->where('route', $row['route'])->lockForUpdate()->first();
                if ($existing === null) {
                    DB::table('request_stats_hourly')->insert($row + ['created_at' => now(), 'updated_at' => now()]);

                    continue;
                }
                $update = ['max_ms' => max((int) $existing->max_ms, $row['max_ms']), 'updated_at' => now()];
                foreach (['count', 'count_4xx', 'count_5xx', 'total_ms', ...array_keys(self::BUCKETS), self::OVER] as $column) {
                    $update[$column] = (int) $existing->{$column} + $row[$column];
                }
                DB::table('request_stats_hourly')->where('id', $existing->id)->update($update);
            }
            $samples = self::withKnownIds($samples);
            foreach (array_chunk($samples, 500) as $chunk) {
                RequestSample::query()->insert($chunk);
            }
        });

        return count($samples);
    }

    public static function bucketOf(int $ms): string
    {
        foreach (self::BUCKETS as $column => $bound) {
            if ($ms <= $bound) {
                return $column;
            }
        }

        return self::OVER;
    }

    /** Why a line is kept as a sample, or null. L283.5: a maintenance answer is never a sample. */
    public static function reasonOf(int $status, int $ms, string $requestId, ?string $errorCode = null): ?string
    {
        return match (true) {
            $errorCode === 'maintenance' => null,
            $status >= 500 => '5xx',
            $status >= 400 && ! in_array($status, [401, 404], true) => '4xx',
            $ms > self::SLOW_MS => 'slow',
            $requestId !== '' && crc32($requestId) % self::SAMPLE_ONE_IN === 0 => 'sample',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private static function sample(array $line, CarbonImmutable $time, string $method, string $route, int $status, int $ms, string $reason): array
    {
        $text = fn (string $key, int $max) => is_string($line[$key] ?? null) && $line[$key] !== '' ? mb_substr($line[$key], 0, $max) : null;
        $id = (string) ($line['request_id'] ?? '');

        return [
            'conference_id' => is_int($line['conference_id'] ?? null) ? $line['conference_id'] : null,
            'at' => $time->format('Y-m-d H:i:s.v'),
            'request_id' => RequestId::valid($id) ? $id : str_repeat('0', RequestId::LENGTH),
            'method' => $method,
            'route' => $route,
            'status' => $status,
            'error_code' => $text('error_code', 60),
            'duration_ms' => $ms,
            'memory_mb' => is_numeric($line['memory_mb'] ?? null) ? min(999999.9, (float) $line['memory_mb']) : null,
            'user_id' => is_int($line['user_id'] ?? null) ? $line['user_id'] : null,
            'client' => $text('client', 10),
            'app_version' => $text('app_version', 20),
            'app_build' => $text('app_build', 40),
            'screen' => $text('screen', 100),
            'reason' => $reason,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * An account or conference deleted since the line was written would break the foreign key.
     *
     * @param  list<array<string, mixed>>  $samples
     * @return list<array<string, mixed>>
     */
    private static function withKnownIds(array $samples): array
    {
        $users = array_values(array_unique(array_filter(array_column($samples, 'user_id'))));
        $conferences = array_values(array_unique(array_filter(array_column($samples, 'conference_id'))));
        $knownUsers = $users === [] ? [] : array_flip(User::withTrashed()->whereIn('id', $users)->pluck('id')->all());
        $knownConferences = $conferences === [] ? [] : array_flip(Conference::withTrashed()->whereIn('id', $conferences)->pluck('id')->all());
        foreach ($samples as &$sample) {
            if ($sample['user_id'] !== null && ! isset($knownUsers[$sample['user_id']])) {
                $sample['user_id'] = null;
            }
            if ($sample['conference_id'] !== null && ! isset($knownConferences[$sample['conference_id']])) {
                $sample['conference_id'] = null;
            }
        }

        return $samples;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value)) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, int> */
    public static function offsets(): array
    {
        $path = (string) config('cuc.observability.offsets');
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return is_array($data) ? array_map('intval', array_filter($data, 'is_numeric')) : [];
    }

    /** @param  array<string, int>  $offsets */
    private static function saveOffsets(array $offsets): void
    {
        $path = (string) config('cuc.observability.offsets');
        $directory = dirname($path);
        if (! is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $tmp = $path.'.tmp';
        if (@file_put_contents($tmp, (string) json_encode($offsets), LOCK_EX) !== false) {
            @rename($tmp, $path);
        }
    }
}
