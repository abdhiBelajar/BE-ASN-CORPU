<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (config('logging.activity_log_prune_enabled', true)) {
    $retentionDays = (int) config('logging.activity_log_retention_days', 30);
    $pruneSchedule = config('logging.activity_log_prune_schedule', 'monthly');

    $scheduleEvent = Schedule::command("log:prune --days={$retentionDays}");

    if ($pruneSchedule === 'daily') {
        $scheduleEvent->dailyAt('02:00');
    } elseif ($pruneSchedule === 'weekly') {
        $scheduleEvent->weeklyOn(1, '02:00');
    } else {
        $scheduleEvent->monthlyOn(1, '02:00');
    }

    $scheduleEvent->withoutOverlapping()
        ->runInBackground()
        ->onOneServer();
}
