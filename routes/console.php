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
