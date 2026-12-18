<?php

namespace App\Console\Commands\Cron;

use App\Models\OrderList;
use App\Services\Cron\ServiceStatsRebuilder;
use Illuminate\Console\Command;
use Throwable;

/**
 * Port cronjob/Stats.php::refresh() — transformasi DB lokal murni.
 *
 * Service yang disentuh: service_id DISTINCT dari order_list dengan
 * updated_at dalam [last_run_at - 120 detik overlap, now], urut
 * service_id ASC, maks. 200 per run (CI mengambil 201 lalu mengiris
 * bila ada lebihan dan menahan last_run_at). Bila tidak ada lebihan,
 * last_run_at = now disimpan ke service_stats_meta.
 */
class CronRefreshStatsCommand extends Command
{
    protected $signature = 'flaz:cron-refresh-stats';

    protected $description = 'Refresh cache statistik layanan dari order terbaru (port cronjob/Stats::refresh)';

    public function handle(ServiceStatsRebuilder $rebuilder): int
    {
        $batchServices = 200;
        $overlapSeconds = 120;
        $now = now()->format('Y-m-d H:i:s');

        $lastRunAt = $rebuilder->getMeta('last_run_at');

        if ($lastRunAt === null || $lastRunAt === '') {
            $lastRunAt = '1970-01-01 00:00:00';
        }

        $fromTs = strtotime($lastRunAt) - $overlapSeconds;

        if ($fromTs === false || $fromTs < 0) {
            $fromTs = 0;
        }

        $from = date('Y-m-d H:i:s', $fromTs);

        $rows = OrderList::query()
            ->select('service_id')
            ->distinct()
            ->where('updated_at', '>=', $from)
            ->where('updated_at', '<=', $now)
            ->orderBy('service_id', 'ASC')
            ->limit($batchServices + 1)
            ->get('service_id');

        $hasMore = $rows->count() > $batchServices;

        if ($hasMore) {
            $rows = $rows->slice(0, $batchServices);
        }

        $updated = 0;

        $this->info('REFRESH START | from: '.$from.' | to: '.$now);

        foreach ($rows as $row) {
            if ($row->service_id === null) {
                continue;
            }

            try {
                $serviceId = (int) $row->service_id;
                $rebuilder->rebuild($serviceId);
                $updated++;
            } catch (Throwable $e) {
                $this->error('REFRESH ITEM gagal service_id '.$row->service_id.': '.$e->getMessage());

                continue;
            }

            $this->info('REFRESH ITEM | service_id: '.$serviceId.' | updated: '.$updated.'/'.$rows->count());
        }

        if (! $hasMore) {
            $rebuilder->setMeta('last_run_at', $now);
        }

        $this->info('REFRESH OK | updated: '.$updated.' | from: '.$from.' | to: '.$now.' | has_more: '.($hasMore ? '1' : '0'));

        return self::SUCCESS;
    }
}
