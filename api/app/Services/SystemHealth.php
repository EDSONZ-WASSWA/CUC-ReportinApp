<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\ScheduledTaskRun;
use App\Services\System\Releases;
use App\Support\ScheduledTasks;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Excel;
use Throwable;

/**
 * The platform's health (L252.1), one block at a time, for the system status page and for phase
 * 10's portal. Each block stands alone: a probe that fails reads null (or false) instead of failing
 * the page. Nothing here is a secret, a host name, a user name, a password, a path or a database
 * name: the mailer is its driver's name only.
 */
final class SystemHealth
{
    /** No tick for this long means the cron line is not running. */
    public const TICK_MINUTES = 5;

    /** @return array<string, mixed> the whole report, as GET /admin/system/status answers it */
    public static function report(): array
    {
        $tasks = self::tasks();

        return [
            'checked_at' => now()->toIso8601String(),
            'versions' => self::versions(),
            'database' => self::database(),
            'storage' => self::storage(),
            'queue' => self::queue(),
            'scheduler' => self::scheduler(),
            'tasks' => $tasks,
            'backup' => self::backup(),
            'integrations' => self::integrations(),
            'release' => self::release(),
            'environment' => self::environment(),
            'warnings' => self::warnings(),
        ];
    }

    /**
     * L264.1: what the owner should set, as codes the app words. `owner_alert_emails_missing`: no
     * valid OWNER_ALERT_EMAILS, so the alerts go to the system owners' accounts (or the IT admins).
     *
     * @return list<string>
     */
    public static function warnings(): array
    {
        $warnings = [];
        if (OwnerAlerts::configured() === []) {
            $warnings[] = 'owner_alert_emails_missing';
        }

        return $warnings;
    }

    /** @return array{app: ?string, php: string, laravel: string, database: ?string} */
    public static function versions(): array
    {
        return [
            'app' => Releases::current()['version'] ?? (string) config('cuc.app_version'),
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'database' => self::probe(fn () => (string) DB::selectOne('select version() as v')->v),
        ];
    }

    /** @return array{size_bytes: ?int, pending_migrations: ?int} */
    public static function database(): array
    {
        return [
            'size_bytes' => self::probe(fn () => (int) DB::selectOne(
                'select coalesce(sum(data_length + index_length), 0) as bytes from information_schema.tables where table_schema = database()'
            )->bytes),
            'pending_migrations' => self::probe(function () {
                $migrator = app('migrator');
                $files = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));
                $ran = $migrator->getRepository()->repositoryExists() ? $migrator->getRepository()->getRan() : [];

                return count(array_diff(array_keys($files), $ran));
            }),
        ];
    }

    /** @return array{free_bytes: ?int, total_bytes: ?int, used_pct: ?int} */
    public static function storage(): array
    {
        $free = self::probe(fn () => ($f = @disk_free_space(storage_path())) === false ? null : (int) $f);
        $total = self::probe(fn () => ($t = @disk_total_space(storage_path())) === false ? null : (int) $t);

        return [
            'free_bytes' => $free,
            'total_bytes' => $total,
            'used_pct' => $free !== null && $total ? (int) round(($total - $free) / $total * 100) : null,
        ];
    }

    /** @return array{pending: int, oldest_pending_at: ?string, failed: int, last_failed_at: ?string} */
    public static function queue(): array
    {
        $connection = (string) config('queue.default');
        $pending = 0;
        $oldest = null;
        if (config("queue.connections.{$connection}.driver") === 'database') {
            $table = (string) config("queue.connections.{$connection}.table", 'jobs');
            $pending = self::probe(fn () => DB::table($table)->count()) ?? 0;
            $first = self::probe(fn () => DB::table($table)->min('created_at'));
            $oldest = is_numeric($first) ? CarbonImmutable::createFromTimestamp((int) $first)->toIso8601String() : null;
        }
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');
        $last = self::probe(fn () => DB::table($failedTable)->max('failed_at'));

        return [
            'pending' => $pending,
            'oldest_pending_at' => $oldest,
            'failed' => self::probe(fn () => DB::table($failedTable)->count()) ?? 0,
            'last_failed_at' => $last === null ? null : self::probe(fn () => CarbonImmutable::parse((string) $last)->toIso8601String()),
        ];
    }

    /**
     * Every command in the schedule, never-run ones included, with its last run.
     *
     * @return list<array{command: string, schedule: string, last_started_at: ?string, last_finished_at: ?string, last_result: ?string, last_duration_ms: ?int}>
     */
    public static function tasks(): array
    {
        $events = self::probe(function () {
            // A web request has not read routes/console.php; the console kernel does, once.
            app(ConsoleKernel::class)->bootstrap();

            return app(Schedule::class)->events();
        }) ?? [];
        $runs = self::probe(fn () => ScheduledTaskRun::query()->get()->keyBy('command')) ?? collect();
        $out = [];
        foreach ($events as $event) {
            $command = ScheduledTasks::commandOf($event);
            if (isset($out[$command])) {
                continue;
            }
            /** @var ScheduledTaskRun|null $run */
            $run = $runs[$command] ?? null;
            $out[$command] = [
                'command' => $command,
                'schedule' => ScheduledTasks::scheduleOf($event),
                'last_started_at' => $run?->last_started_at?->toIso8601String(),
                'last_finished_at' => $run?->last_finished_at?->toIso8601String(),
                'last_result' => $run?->last_result,
                'last_duration_ms' => $run?->last_duration_ms,
            ];
        }

        return array_values($out);
    }

    /**
     * The newest start or end of any task. `queue:work` is scheduled every minute, so a working
     * cron line ticks every minute.
     *
     * @return array{last_tick_at: ?string, ok: bool}
     */
    public static function scheduler(): array
    {
        $latest = self::probe(fn () => ScheduledTaskRun::query()
            ->selectRaw('max(greatest(coalesce(last_started_at, last_finished_at), coalesce(last_finished_at, last_started_at))) as at')
            ->value('at'));
        $at = $latest === null ? null : CarbonImmutable::parse((string) $latest);

        return [
            'last_tick_at' => $at?->toIso8601String(),
            'ok' => $at !== null && $at->greaterThanOrEqualTo(now()->subMinutes(self::TICK_MINUTES)),
        ];
    }

    /** @return array{last_status: ?string, last_success_at: ?string, overdue: bool} */
    public static function backup(): array
    {
        $summary = self::probe(fn () => BackupService::summary()) ?? [];
        $last = self::probe(fn () => Backup::query()->whereIn('status', [Backup::SUCCEEDED, Backup::FAILED])
            ->orderByRaw('coalesce(finished_at, created_at) desc')->orderByDesc('id')->value('status'));

        return [
            'last_status' => $last,
            'last_success_at' => $summary['last_success_at'] ?? null,
            'overdue' => (bool) ($summary['overdue'] ?? true),
        ];
    }

    /** @return array<string, array<string, mixed>> whether each integration is set up; never a key, a host or a name */
    public static function integrations(): array
    {
        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);
        $mailConfigured = ! in_array($transport, ['log', 'array', ''], true)
            && ($transport !== 'smtp' || filled(config("mail.mailers.{$mailer}.host")));

        return [
            'mail' => ['configured' => $mailConfigured, 'mailer' => $transport !== '' ? $transport : null],
            'push' => [
                'native' => filled(config('push.expo.endpoint')),
                'web' => extension_loaded('gmp') && filled(config('push.vapid.public_key')) && filled(config('push.vapid.private_key')),
            ],
            'pdf' => ['ok' => class_exists(Dompdf::class)],
            'excel' => ['ok' => class_exists(Excel::class) && extension_loaded('zip')],
            'storage' => ['writable' => is_dir(storage_path('app')) && is_writable(storage_path('app'))],
            'sms' => ['status' => 'future'],
        ];
    }

    /** @return array{version: ?string, commit: ?string, built_at: ?string, deployed_at: ?string}|null */
    public static function release(): ?array
    {
        $release = Releases::current();

        return $release === null ? null : $release + ['deployed_at' => Releases::deployedAt($release)];
    }

    /** @return array{name: string, debug: bool} */
    public static function environment(): array
    {
        return ['name' => (string) app()->environment(), 'debug' => (bool) config('app.debug')];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $probe
     * @return T|null
     */
    private static function probe(callable $probe): mixed
    {
        try {
            return $probe();
        } catch (Throwable) {
            return null;
        }
    }
}
