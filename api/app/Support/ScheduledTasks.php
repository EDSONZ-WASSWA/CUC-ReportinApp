<?php

namespace App\Support;

use App\Models\ScheduledTaskRun;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Throwable;

/**
 * The last run of each scheduled command (L252.1), for the system status page. `track()` gives every
 * event of the schedule a `before`, an `onSuccess` and an `onFailure` hook, which write the command's
 * one row in `scheduled_task_runs`. A hook that cannot write never stops the task.
 */
final class ScheduledTasks
{
    /** @var array<string, float> when each command started, for its duration */
    private static array $started = [];

    /** @var array<int, true> events already given hooks */
    private static array $tracked = [];

    /** Called once at the end of routes/console.php. */
    public static function track(Schedule $schedule): void
    {
        foreach ($schedule->events() as $event) {
            if (isset(self::$tracked[spl_object_id($event)])) {
                continue;
            }
            self::$tracked[spl_object_id($event)] = true;
            $command = self::commandOf($event);
            $event->before(fn () => self::started($command))
                ->onSuccess(fn () => self::finished($command, 0))
                ->onFailure(fn () => self::finished($command, (int) ($event->exitCode ?? 1) ?: 1));
        }
    }

    /**
     * The command as scheduled, without the PHP binary and `artisan` in front, so the scheduler (CLI)
     * and the status page (web) name it alike; a closure task by its description.
     */
    public static function commandOf(Event $event): string
    {
        $command = trim((string) ($event->command ?? ''));
        if ($command === '') {
            return mb_substr((string) ($event->description ?: 'closure'), 0, 191);
        }
        $command = (string) preg_replace('/^(?:\'[^\']*\'|"[^"]*"|\S+)\s+(?:\'artisan\'|"artisan"|artisan)\s+/', '', $command);

        return mb_substr($command, 0, 191);
    }

    /** "every minute", "hourly", "daily 02:00", "monthly", or the cron expression. */
    public static function scheduleOf(Event $event): string
    {
        $expression = (string) $event->expression;

        return match (true) {
            $expression === '* * * * *' => 'every minute',
            $expression === '0 * * * *' => 'hourly',
            $expression === '0 0 1 * *' => 'monthly',
            (bool) preg_match('/^(\d{1,2}) (\d{1,2}) \* \* \*$/', $expression, $m) => sprintf('daily %02d:%02d', (int) $m[2], (int) $m[1]),
            default => $expression,
        };
    }

    public static function started(string $command): void
    {
        self::$started[$command] = microtime(true);
        try {
            ScheduledTaskRun::query()->updateOrCreate(['command' => $command], ['last_started_at' => now()]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function finished(string $command, int $exitCode): void
    {
        try {
            $now = now();
            $run = ScheduledTaskRun::query()->firstOrNew(['command' => $command]);
            $began = self::$started[$command] ?? null;
            unset(self::$started[$command]);
            $duration = $began !== null
                ? (int) round((microtime(true) - $began) * 1000)
                : ($run->last_started_at !== null ? (int) $run->last_started_at->diffInMilliseconds($now) : null);
            $success = $exitCode === 0;
            $run->forceFill([
                'last_finished_at' => $now,
                'last_result' => $success ? ScheduledTaskRun::SUCCESS : ScheduledTaskRun::FAILURE,
                'last_exit_code' => max(-32768, min(32767, $exitCode)),
                'last_duration_ms' => $duration === null ? null : max(0, $duration),
                $success ? 'last_success_at' : 'last_failure_at' => $now,
            ])->save();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
