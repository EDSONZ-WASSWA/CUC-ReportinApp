<?php

namespace App\Services\System;

use App\Models\MaintenanceWindow;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\BackupService;
use App\Services\NotificationService;
use App\Support\Access;
use App\Support\ConferenceClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Maintenance mode with a message (L274.3), switched in the owner portal. While a window is on, the
 * app's API answers `503 maintenance` to everyone but the IT admins and the system owners, and
 * `GET /config` carries the window. The state is read through a 30-second cache in a store that
 * needs no database read, so an API request costs no query for it.
 */
final class Maintenance
{
    public const CACHE_KEY = 'cuc:maintenance';

    public const CACHE_SECONDS = 30;

    /** Messages: at most this many characters each. */
    public const MESSAGE_MAX = 300;

    /**
     * The window that is on, as `GET /config` shows it, or null.
     *
     * @return array{id: int, message: array{en: string, lg: ?string}, started_at: ?string, expected_end_at: ?string}|null
     */
    public static function current(): ?array
    {
        $state = self::cache()->remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => self::load());

        return is_array($state) ? $state : null;
    }

    public static function on(): bool
    {
        return self::current() !== null;
    }

    /** Does maintenance let this account through? The IT admins and the system owners work as usual. */
    public static function exempt(?User $user): bool
    {
        // Read in the account's own team, whatever team the request is on (global roles under 0).
        return $user !== null && array_intersect(SecondStep::roleNames($user), [Access::IT_ADMIN, Access::SYSTEM_OWNER]) !== [];
    }

    /** The window as `GET /config` carries it (without the id). */
    public static function forConfig(): ?array
    {
        $current = self::current();
        if ($current === null) {
            return null;
        }
        unset($current['id']);

        return $current;
    }

    /** Turns maintenance on. Returns the new window; a window already on is returned as it is. */
    public static function start(User $owner, string $messageEn, ?string $messageLg, ?CarbonImmutable $expectedEnd): MaintenanceWindow
    {
        $window = DB::transaction(function () use ($owner, $messageEn, $messageLg, $expectedEnd) {
            $open = MaintenanceWindow::query()->whereNull('ended_at')->lockForUpdate()->first();
            if ($open !== null) {
                return $open;
            }
            $window = MaintenanceWindow::query()->create([
                'message' => ['en' => $messageEn, 'lg' => $messageLg],
                'starts_at' => CarbonImmutable::now(),
                'expected_end_at' => $expectedEnd,
                'started_by' => $owner->id,
            ]);
            AuditLogger::record('portal.maintenance_on', null, $owner->id, 'maintenance_window', $window->id, ['window_id' => $window->id]);

            return $window;
        });
        self::forget();
        if ($window->wasRecentlyCreated) {
            self::tellItAdmins('maintenance_started', ['message' => $messageEn], $expectedEnd);
        }

        return $window;
    }

    /** Turns maintenance off. Returns the window that ended, or null when none was on. */
    public static function end(User $owner): ?MaintenanceWindow
    {
        $window = DB::transaction(function () use ($owner) {
            $open = MaintenanceWindow::query()->whereNull('ended_at')->lockForUpdate()->first();
            if ($open === null) {
                return null;
            }
            $open->forceFill(['ended_at' => CarbonImmutable::now(), 'ended_by' => $owner->id])->save();
            AuditLogger::record('portal.maintenance_off', null, $owner->id, 'maintenance_window', $open->id, ['window_id' => $open->id]);

            return $open;
        });
        self::forget();
        if ($window !== null) {
            self::tellItAdmins('maintenance_ended');
        }

        return $window;
    }

    public static function forget(): void
    {
        self::cache()->forget(self::CACHE_KEY);
    }

    public static function cache(): Repository
    {
        return Cache::store((string) config('cuc.observability.cache_store', 'file'));
    }

    /** @return array<string, mixed>|false false when off (a cached "off" is not null, so it is kept) */
    private static function load(): array|false
    {
        try {
            $window = MaintenanceWindow::query()->whereNull('ended_at')->orderByDesc('id')->first();
        } catch (Throwable) {
            return false; // no table yet (a fresh install while migrating)
        }
        if ($window === null) {
            return false;
        }
        $message = (array) $window->message;
        $lg = trim((string) ($message['lg'] ?? ''));

        return [
            'id' => (int) $window->id,
            'message' => ['en' => (string) ($message['en'] ?? ''), 'lg' => $lg === '' ? null : $lg],
            'started_at' => $window->starts_at?->toIso8601String(),
            'expected_end_at' => $window->expected_end_at?->toIso8601String(),
        ];
    }

    /** In-app only: every IT admin, under their own conference (the expected end in its time). */
    private static function tellItAdmins(string $type, array $replace = [], ?CarbonImmutable $until = null): void
    {
        try {
            foreach (BackupService::itAdmins()->groupBy('conference_id') as $conferenceId => $admins) {
                $conferenceId = $conferenceId === '' ? null : (int) $conferenceId;
                $words = $replace;
                if ($type === 'maintenance_started') {
                    $words['until'] = $until === null ? __('cuc.maintenance.no_end')
                        : $until->setTimezone(ConferenceClock::timezone($conferenceId))->format('Y-m-d H:i');
                }
                NotificationService::notify($admins, $conferenceId, $type, $words);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
