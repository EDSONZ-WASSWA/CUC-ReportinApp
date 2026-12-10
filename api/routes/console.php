<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('reports:notify-overdue')->dailyAt('07:00')->timezone('Africa/Kampala');

// iFastNet cron pattern: one system cron every minute runs `schedule:run`;
// this line drains the database queue (push notifications, exports) each tick.
Schedule::command('queue:work --stop-when-empty')->everyMinute()->withoutOverlapping();

Schedule::command('backup:run')->weeklyOn(0, '02:00')->timezone('Africa/Kampala');
Schedule::command('backup:remind')->dailyAt('08:00')->timezone('Africa/Kampala');
