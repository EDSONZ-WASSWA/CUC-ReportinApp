<?php

namespace App\Services\Owner;

use App\Support\Logging\MaskSensitive;
use App\Support\Observability\ReverseLines;
use Carbon\CarbonImmutable;

/**
 * The portal's log viewer (L269.4): the daily channel's JSON lines, newest first, read backwards
 * so a large day is never loaded at once. Every value shown is masked again on the way out, so a
 * line written before masking existed shows no more than a new one.
 */
final class LogReader
{
    public const LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    /** The daily files kept (config logging.channels.daily.days). */
    public const DAYS = 14;

    /** At most this many lines are read for one page, so a rare filter cannot read every file whole. */
    private const SCAN_MAX = 50000;

    /** The file of one day: `laravel-YYYY-MM-DD.log` beside the configured path. */
    public static function pathFor(string $day): string
    {
        $base = (string) config('logging.channels.daily.path', storage_path('logs/laravel.log'));
        $info = pathinfo($base);

        return ($info['dirname'] ?? storage_path('logs')).DIRECTORY_SEPARATOR.($info['filename'] ?? 'laravel').'-'.$day.'.'.($info['extension'] ?? 'log');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{lines: list<array<string, mixed>>, older: ?string}
     */
    public static function page(array $filters, ?string $before, int $perPage): array
    {
        $today = CarbonImmutable::now()->format('Y-m-d');
        $oldest = CarbonImmutable::now()->subDays(self::DAYS - 1)->format('Y-m-d');
        $to = $filters['to'] !== null && $filters['to'] < $today ? $filters['to'] : $today;
        $from = $filters['from'] !== null && $filters['from'] > $oldest ? $filters['from'] : $oldest;
        [$startDay, $startOffset] = self::position($before);
        if ($startDay !== null && $startDay < $to) {
            $to = $startDay;
        }
        $lines = [];
        $scanned = 0;
        $older = null;
        for ($day = CarbonImmutable::parse($to); $day->format('Y-m-d') >= $from; $day = $day->subDay()) {
            $key = $day->format('Y-m-d');
            $offset = $key === $startDay ? $startOffset : null;
            foreach (ReverseLines::read(self::pathFor($key), $offset) as $position => $raw) {
                $scanned++;
                $line = self::decode($raw);
                if (self::matches($line, $filters)) {
                    if (count($lines) === $perPage) {
                        return ['lines' => $lines, 'older' => $key.':'.($position + strlen($raw) + 1)];
                    }
                    $lines[] = $line + ['position' => $key.':'.$position];
                }
                if ($scanned >= self::SCAN_MAX) {
                    return ['lines' => $lines, 'older' => $key.':'.$position];
                }
            }
        }

        return ['lines' => $lines, 'older' => $older];
    }

    /** @return array{0: ?string, 1: ?int} */
    private static function position(?string $before): array
    {
        if ($before === null || preg_match('/^(\d{4}-\d{2}-\d{2}):(\d{1,15})$/', $before, $m) !== 1) {
            return [null, null];
        }

        return [$m[1], (int) $m[2]];
    }

    /** @return array<string, mixed> */
    public static function decode(string $raw): array
    {
        $data = json_decode($raw, true);
        if (! is_array($data) || ! isset($data['message'])) {
            // A line from before the JSON format: its text, masked.
            return ['time' => null, 'level' => null, 'message' => mb_substr(MaskSensitive::text($raw), 0, 2000),
                'context' => [], 'extra' => [], 'raw' => true];
        }
        $context = is_array($data['context'] ?? null) ? MaskSensitive::values($data['context']) : [];
        $extra = is_array($data['extra'] ?? null) ? MaskSensitive::values($data['extra']) : [];

        return [
            'time' => is_string($data['datetime'] ?? null) ? $data['datetime'] : null,
            'level' => strtolower((string) ($data['level_name'] ?? '')),
            'message' => mb_substr(MaskSensitive::text((string) $data['message']), 0, 2000),
            'context' => $context,
            'extra' => $extra,
            'raw' => false,
        ];
    }

    /** @param  array<string, mixed>  $filters */
    private static function matches(array $line, array $filters): bool
    {
        $extra = $line['extra'];
        if ($filters['level'] !== null && $line['level'] !== $filters['level']) {
            return false;
        }
        if ($filters['user_id'] !== null && (int) ($extra['user_id'] ?? 0) !== $filters['user_id']) {
            return false;
        }
        if ($filters['route'] !== null && ! str_contains((string) ($extra['route'] ?? ''), $filters['route'])) {
            return false;
        }
        if ($filters['request_id'] !== null && strtoupper($filters['request_id']) !== (string) ($extra['request_id'] ?? '')) {
            return false;
        }
        if ($filters['screen'] !== null && $filters['screen'] !== (string) ($extra['screen'] ?? '')) {
            return false;
        }

        return $filters['q'] === null || mb_stripos($line['message'], $filters['q']) !== false;
    }
}
