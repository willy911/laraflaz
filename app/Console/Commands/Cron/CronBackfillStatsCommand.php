<?php

namespace App\Console\Commands\Cron;

use App\Models\Service;
use App\Services\Cron\ServiceStatsRebuilder;
use Illuminate\Console\Command;
use Throwable;

/**
 * Port cronjob/Stats.php::backfill() — transformasi DB lokal murni,
 * hanya dari CLI (artisan command memang hanya CLI).
 *
 * Proses maks. 200 service berstatus 1 dengan id > cursor
 * backfill_last_service_id (service_stats_meta), urut id ASC. Bila
 * batch kosong: cursor direset 0, backfill_done_at & last_run_at
 * di-stamp sekarang (BACKFILL DONE). Bila ada isi: cursor disimpan
 * ke service terakhir batch (BACKFILL PROGRESS) — run berikutnya
 * melanjutkan dari sana sampai done.
 */
class CronBackfillStatsCommand extends Command
{
    protected $signature = 'flaz:cron-backfill-stats';

    protected $description = 'Backfill cache statistik semua layanan aktif per batch (port cronjob/Stats::backfill)';

    public function handle(ServiceStatsRebuilder $rebuilder): int
    {
        $batchServices = 200;
        $lastServiceId = (int) ($rebuilder->getMeta('backfill_last_service_id', '0') ?? '0');

        $services = Service::query()
            ->select('id')
            ->where('status', 1)
            ->where('id', '>', $lastServiceId)
            ->orderBy('id', 'ASC')
            ->limit($batchServices)
            ->get();

        if ($services->isEmpty()) {
            $now = now()->format('Y-m-d H:i:s');
            $rebuilder->setMeta('backfill_last_service_id', '0');
            $rebuilder->setMeta('backfill_done_at', $now);
            $rebuilder->setMeta('last_run_at', $now);

            $this->info('BACKFILL DONE');

            return self::SUCCESS;
        }

        $updated = 0;
        $newCursor = $lastServiceId;

        $this->info('BACKFILL START | cursor: '.$lastServiceId.' | batch: '.$batchServices);

        foreach ($services as $service) {
            try {
                $serviceId = (int) $service->id;
                $rebuilder->rebuild($serviceId);
                $updated++;
                $newCursor = $serviceId;
            } catch (Throwable $e) {
                $this->error('BACKFILL ITEM gagal service_id '.$service->id.': '.$e->getMessage());

                continue;
            }

            $this->info('BACKFILL ITEM | service_id: '.$serviceId.' | updated: '.$updated.'/'.$services->count());
        }

        $rebuilder->setMeta('backfill_last_service_id', (string) $newCursor);

        $this->info('BACKFILL PROGRESS | updated: '.$updated.' | last_service_id: '.$newCursor);

        return self::SUCCESS;
    }
}
