<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Ping admins/PMs each morning about projects whose `hold` deadline lapsed,
// so they resume the project or extend the hold. Requires the system cron to
// run `php artisan schedule:run` (every minute) for this to fire.
Schedule::command('holds:notify-expired')->dailyAt('08:00');

// Remind admins/PMs about open tasks that have sat awaiting a decision for a
// full coordination cycle (tsrs.notification_cycle days). Recurs every cycle
// until the task is approved / edited / redesigned. Same cron dependency.
Schedule::command('coordination:notify-cycles')->dailyAt('08:00');
