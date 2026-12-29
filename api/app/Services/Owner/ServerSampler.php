<?php

namespace App\Services\Owner;

use App\Models\ServerSample;
use App\Notifications\SystemAlertNotification;
use App\Services\BackupService;
use App\Services\OwnerAlerts;
use App\Support\Owner\PortalUrl;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * `server:sample` (L268.5, L276.4), every 5 minutes: the load, the memory and each disk the app
 * writes to; hourly also the database size and the size of `storage/app`, and the disk alert. A
 * value the host does not give is stored as null ("not available on this server"), never an error.
 */
final class ServerSampler
{
    /** The disk alert at most once a day. */
    public const ALERT_EVERY_SECONDS = 86400;

    /** storage/app is measured up to this many files, so a huge tree cannot stall the run. */
    private const MAX_FILES = 200000;

    /**
     * L283.14: the walk of storage/app is kept for an hour. A host that gives no database size
     * makes every run "hourly", and the walk must not run every 5 minutes then.
     */
    public const WALK_CACHE_KEY = 'owner.server_sample.storage_app_bytes';

    public const WALK_CACHE_SECONDS = 3600;

    public function run(?CarbonImmutable $now = null, ?bool $hourly = null): ServerSample
    {
        $now ??= CarbonImmutable::now();
        $hourly ??= ! ServerSample::query()->whereNotNull('database_bytes')
            ->where('at', '>', $now->subMinutes(55))->exists();
        $load = self::load();
        $memory = self::memory();
        $sample = ServerSample::query()->create([
            'at' => $now,
            'load_1' => $load[0] ?? null,
            'load_5' => $load[1] ?? null,
            'load_15' => $load[2] ?? null,
            'memory_total_mb' => $memory['total'],
            'memory_available_mb' => $memory['available'],
            'disks' => self::disks(),
            'database_bytes' => $hourly ? self::databaseBytes() : null,
            'storage_app_bytes' => $hourly ? self::storageAppBytes() : null,
        ]);
        if ($hourly) {
            self::checkDisk($sample);
        }

        return $sample;
    }

    /** @return list<float>|null */
    public static function load(): ?array
    {
        try {
            if (! function_exists('sys_getloadavg')) {
                return null;
            }
            $load = @sys_getloadavg();

            return is_array($load) && count($load) === 3 ? array_map(fn ($v) => round((float) $v, 2), $load) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{total: ?int, available: ?int} megabytes, from /proc/meminfo */
    public static function memory(): array
    {
        $out = ['total' => null, 'available' => null];
        try {
            if (! @is_readable('/proc/meminfo')) {
                return $out;
            }
            $text = (string) @file_get_contents('/proc/meminfo');
            foreach (['total' => 'MemTotal', 'available' => 'MemAvailable'] as $key => $name) {
                if (preg_match('/^'.$name.':\s+(\d+)\s+kB/m', $text, $m) === 1) {
                    $out[$key] = intdiv((int) $m[1], 1024);
                }
            }
        } catch (Throwable) {
            // not available on this server
        }

        return $out;
    }

    /** @return list<array{name: string, free_bytes: ?int, total_bytes: ?int, used_pct: ?int}> the disks the app writes to */
    public static function disks(): array
    {
        $out = [];
        foreach (['storage' => storage_path(), 'temp' => sys_get_temp_dir()] as $name => $path) {
            $free = self::probe(fn () => @disk_free_space($path));
            $total = self::probe(fn () => @disk_total_space($path));
            $free = is_numeric($free) ? (int) $free : null;
            $total = is_numeric($total) && $total > 0 ? (int) $total : null;
            $out[] = [
                'name' => $name,
                'free_bytes' => $free,
                'total_bytes' => $total,
                'used_pct' => $free !== null && $total !== null ? (int) round(($total - $free) * 100 / $total) : null,
            ];
        }

        return $out;
    }

    public static function databaseBytes(): ?int
    {
        $bytes = self::probe(fn () => DB::selectOne(
            'select coalesce(sum(data_length + index_length), 0) as bytes from information_schema.tables where table_schema = database()'
        )?->bytes);

        return is_numeric($bytes) ? (int) $bytes : null;
    }

    /** The size of storage/app, walked at most once an hour. */
    public static function storageAppBytes(): ?int
    {
        $cached = self::probe(fn () => Cache::get(self::WALK_CACHE_KEY));
        if (is_int($cached)) {
            return $cached;
        }
        $bytes = self::directoryBytes(storage_path('app'));
        if ($bytes !== null) {
            self::probe(fn () => Cache::put(self::WALK_CACHE_KEY, $bytes, self::WALK_CACHE_SECONDS));
        }

        return $bytes;
    }

    public static function directoryBytes(string $path): ?int
    {
        if (! is_dir($path)) {
            return null;
        }
        try {
            $bytes = 0;
            $files = 0;
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $bytes += (int) $file->getSize();
                }
                if (++$files >= self::MAX_FILES) {
                    break;
                }
            }

            return $bytes;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * L276.4: a disk at `alerts.disk_used_pct` or more; with `alerts.disk_quota_mb` set, the app's
     * own storage plus the database against the quota instead. At most once a day.
     */
    public static function checkDisk(ServerSample $sample): ?string
    {
        $settings = Settings::instance();
        $limit = (int) $settings->system('alerts.disk_used_pct');
        $quotaMb = (int) $settings->system('alerts.disk_quota_mb');
        $found = null;
        if ($quotaMb > 0) {
            if ($sample->storage_app_bytes !== null || $sample->database_bytes !== null) {
                $used = (int) $sample->storage_app_bytes + (int) $sample->database_bytes;
                $pct = (int) floor($used * 100 / ($quotaMb * 1048576));
                if ($pct >= $limit) {
                    $found = ['disk' => 'quota', 'pct' => $pct];
                }
            }
        } else {
            foreach ((array) $sample->disks as $disk) {
                $pct = $disk['used_pct'] ?? null;
                if (is_int($pct) && $pct >= $limit && ($found === null || $pct > $found['pct'])) {
                    $found = ['disk' => (string) $disk['name'], 'pct' => $pct];
                }
            }
        }
        if ($found === null) {
            return null;
        }

        return OwnerAlerts::sendAtMostEvery(self::ALERT_EVERY_SECONDS, new SystemAlertNotification('disk_nearly_full', [
            'disk' => $found['disk'], 'pct' => (string) $found['pct'], 'limit' => (string) $limit,
        ], PortalUrl::to('/')), BackupService::itAdmins());
    }

    private static function probe(callable $probe): mixed
    {
        try {
            return $probe();
        } catch (Throwable) {
            return null;
        }
    }
}
