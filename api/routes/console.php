<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('reports:notify-overdue')->dailyAt('07:00')->timezone('Africa/Kampala');
