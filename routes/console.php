<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Cronjob Flazpedia (porting dari application/controllers/cronjob CI)
|--------------------------------------------------------------------------
|
| Command memanggil API provider/gateway eksternal secara normal (tanpa
| gate config/env). Frekuensi mengikuti semangat CI (external scheduler
| lama diatur mandor/deploy).
|
*/

Schedule::command('flaz:cron-sync-order-status')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('flaz:cron-run-refills')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('flaz:cron-sync-refill-status')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('flaz:cron-refund-orders')->hourly()->withoutOverlapping();
Schedule::command('flaz:cron-deposit-run')->everyMinute()->withoutOverlapping();
Schedule::command('flaz:cron-sync-mutations')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('flaz:cron-dana-balance')->hourly()->withoutOverlapping();
Schedule::command('flaz:cron-sync-services')->everySixHours()->withoutOverlapping();
Schedule::command('flaz:cron-refresh-stats')->everyTwoMinutes()->withoutOverlapping();
Schedule::command('flaz:cron-backfill-stats')->hourly()->withoutOverlapping();
