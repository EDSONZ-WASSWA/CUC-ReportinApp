<?php

use App\Models\LoginChallenge;
use App\Models\RevokedToken;
use App\Models\SignInLock;
use App\Services\Treasury\Retention;
use App\Support\ConferenceClock;
use App\Support\ScheduledTasks;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Support\Facades\Schedule;

// Daily times are read in the conference timezone (D82, setting calendar.timezone).
$tz = ConferenceClock::scheduleTimezone();

// Phase 1: postings end on their date; a form version that applies today takes over the form row.
Schedule::command('postings:expire')->dailyAt('00:15')->timezone($tz);
Schedule::command('forms:apply-versions')->dailyAt('00:20')->timezone($tz);
// Phase 9 (L245.1): approved interventions whose grant has ended are marked expired, audited.
Schedule::command('interventions:expire')->dailyAt('00:30')->timezone($tz);

// Phase 2: a church or district move whose date has come takes over the current placement columns
// (L17, L18). Hourly, so each conference's moves apply within the hour after its own midnight (L84).
Schedule::command('structure:apply-moves')->hourly();
// Phase 9 (L246.4): a suspension lifts on the day after its last day, in each conference's time.
Schedule::command('users:lift-suspensions')->hourly();

Schedule::command('reports:notify-reminders')->dailyAt('06:30')->timezone($tz);
Schedule::command('reports:notify-overdue')->dailyAt('07:00')->timezone($tz);

// Idempotent: keeps the period calendar extending into next year forever.
Schedule::command('periods:generate')->monthly()->timezone($tz);

// iFastNet cron pattern: one system cron every minute runs `schedule:run`;
// this line drains the database queue (push notifications, exports) each tick.
Schedule::command('queue:work --stop-when-empty')->everyMinute()->withoutOverlapping();

// L242.3: daily (was weekly); backup:remind tells the IT admins when none succeeded in 26 hours.
Schedule::command('backup:run')->dailyAt('02:00')->timezone($tz);
Schedule::command('backup:remind')->dailyAt('08:00')->timezone($tz);

// Expired password-reset tokens: the broker deletes a token when it is used, never when it lapses.
Schedule::command('auth:clear-resets')->hourly();
// L265.2: seats and delegations their officer has not confirmed within 7 days lapse.
Schedule::command('confirmations:lapse')->hourly();

// Failed jobs are kept a week for diagnosis, then pruned.
Schedule::command('queue:prune-failed --hours=168')->dailyAt('03:00')->timezone($tz);

// L207.1: the hashes of tokens revoked with their account are kept 180 days, then pruned.
// Phase 9 (L238, L240.2): sign-in challenges a day after they end, lockouts a week after.
Schedule::command('model:prune', ['--model' => [RevokedToken::class, LoginChallenge::class, SignInLock::class]])->dailyAt('03:10')->timezone($tz);

// ---- Phase 11 (L303.6, D47): the retention rule, monthly; it only counts until a system owner confirms it. ----
// L340.8: the day and time are Retention's, which the owner portal's confirm page reads too.
Schedule::command('privacy:retention')->monthlyOn(Retention::RUN_DAY, Retention::RUN_TIME)->timezone($tz);
// ---- End of phase 11. ----

// ---- Phase 10 (L268, L271, L276): the owner portal's health data and checks.
// The request lines into hourly statistics and samples, then the error spike check (every 5 minutes).
Schedule::command('requests:aggregate')->everyFiveMinutes()->withoutOverlapping();
// Load, memory and disks; hourly also the database and storage sizes and the disk alert.
Schedule::command('server:sample')->everyFiveMinutes()->withoutOverlapping();
// The six suspicious-activity rules over the audit log (L283.3 added reset_pair).
Schedule::command('security:scan')->hourly()->withoutOverlapping();
// Request files 14 days, samples 30 days, hourly statistics and server samples 400 days.
Schedule::command('health:prune')->dailyAt('03:20')->timezone($tz);

// L252.1 (keep last): every task above records its last run in scheduled_task_runs, for the system
// status page, through the scheduler's before, onSuccess and onFailure hooks.
ScheduledTasks::track(app(ConsoleSchedule::class));
