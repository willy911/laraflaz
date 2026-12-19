<?php

use App\Support\ServiceCategoryOrder;
use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('service-category:auto-sort', function () {
    try {
        $ids = DB::table('service_category')
            ->orderBy('name', 'asc')
            ->orderBy('id', 'asc')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            $this->warn('Tidak ada kategori layanan untuk diurutkan.');

            return Command::SUCCESS;
        }

        $saved = ServiceCategoryOrder::saveOrder($ids);

        if ($saved === []) {
            $this->error('Gagal menyimpan urutan kategori layanan.');

            return Command::FAILURE;
        }

        $this->info(sprintf('Urutan %d kategori layanan disimpan berdasarkan nama ASC.', count($saved)));

        return Command::SUCCESS;
    } catch (Throwable $e) {
        $this->error('Gagal mengurutkan kategori layanan: '.$e->getMessage());

        return Command::FAILURE;
    }
})->purpose('Urutkan semua kategori layanan berdasarkan nama ASC (name asc, tiebreaker id asc) dan simpan sebagai urutan kustom.');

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
