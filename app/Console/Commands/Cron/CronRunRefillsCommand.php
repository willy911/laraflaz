<?php

namespace App\Console\Commands\Cron;

use App\Models\ApiProvider;
use App\Models\ApiRefill;
use App\Models\OrderList;
use App\Models\RefillList;
use App\Services\Cron\ProviderParamBuilder;
use App\Services\Order\OrderPlacementService;
use App\Support\SafeOutboundUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Port cronjob/Order.php::refill().
 *
 * Ambil maks. 20 refill_list status Pending (id DESC ala CI), reset
 * status/api_refill_id/api_log_refill, lalu:
 *  - provider manual (api.is_manual=1): tanpa HTTP, api_refill_id
 *    diisi true ala CI (tersimpan '1') dan log 0;
 *  - provider non-manual: POST form ke api_refill.end_point dengan
 *    param api_type='refill' (custom literal, 'order_id' =>
 *    order.api_order_id), ambil id refill provider lewat search_key
 *    (refill_id_key), isi api_refill_id + api_log_refill (dipotong
 *    aman karena kolom varchar(111)).
 *
 * Deviasi terdokumentasi dari CI: ekor CI::refill() berisi
 * `print_r($response); die;` dan baris search_refill()/assignment
 * provider id dikomentari, sehingga CI tidak pernah menyimpan hasil
 * refill. Di sini `die` tidak diport (akan menghentikan seluruh
 * scheduler) dan id provider diambil dengan search_key yang sama
 * seperti jalur order/cancel — perilaku yang jelas dimaksud CI.
 *
 * Command ini memanggil provider secara normal (perilaku CI); item yang
 * gagal/konfigurasi hilang dilog lalu dilewati, exit SUCCESS.
 */
class CronRunRefillsCommand extends Command
{
    protected $signature = 'flaz:cron-run-refills';

    protected $description = 'Kirim permintaan refill pending ke provider (port cronjob/Order::refill)';

    public function handle(OrderPlacementService $orderPlacement, ProviderParamBuilder $paramBuilder): int
    {
        $targets = RefillList::query()
            ->where('status', 'Pending')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        foreach ($targets as $value) {
            try {
                $this->processOne($value, $orderPlacement, $paramBuilder);
            } catch (Throwable $e) {
                $this->error('Refill #'.$value->id.' gagal dikirim: '.$e->getMessage());

                continue;
            }
        }

        return self::SUCCESS;
    }

    private function processOne(RefillList $value, OrderPlacementService $orderPlacement, ProviderParamBuilder $paramBuilder): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $dataInput = [
            'user_id' => $value->user_id,
            // CI menulis 'order_id' => $value['id'] (id refill); di sini
            // dipakai order_id asli agar baris refill tidak menimpa
            // relasinya sendiri (deviasi bug CI terdokumentasi).
            'order_id' => $value->order_id,
            'api_id' => $value->api_id,
            'service' => $value->service,
            'target' => $value->target,
            'status' => 'Pending',
            'api_refill_id' => 0,
            'api_log_refill' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $order = OrderList::query()->find($value->order_id);
        $api = ApiProvider::query()->find($value->api_id);

        if (! $api) {
            $this->error('Refill #'.$value->id.' API #'.$value->api_id.' tidak ditemukan');

            return;
        }

        $providerRefillId = false;

        if ((int) $api->is_manual === 1) {
            // Ala CI: provider manual dianggap berhasil dengan id true.
            $providerRefillId = true;
        } else {
            $apiRefill = ApiRefill::query()->where('api_id', $value->api_id)->first();

            if (! $apiRefill) {
                $this->error('Refill #'.$value->id.' konfigurasi api_refill untuk API #'.$value->api_id.' tidak ditemukan');

                return;
            }

            if (! $paramBuilder->hasParams((int) $value->api_id, 'refill')) {
                $this->warn('Refill #'.$value->id.' tidak punya api_request_param refill; dilewati');

                return;
            }

            $params = $paramBuilder->forRefill((int) $value->api_id, $order?->api_order_id);

            try {
                $endPoint = SafeOutboundUrl::assertSafe((string) $apiRefill->end_point);
                $response = Http::timeout(30)
                    ->withoutRedirecting()
                    ->withHeaders(['Accept' => 'application/json'])
                    ->asForm()
                    ->post($endPoint, $params);
            } catch (Throwable $e) {
                $this->error('Refill #'.$value->id.' gagal memanggil provider refill: '.$e->getMessage());

                return;
            }

            if ($response->status() !== 200) {
                $this->warn('Refill #'.$value->id.' HTTP '.$response->status().' saat minta refill');

                return;
            }

            $body = $response->body();
            $jsonResult = $response->json();

            if (! is_array($jsonResult)) {
                $this->warn('Refill #'.$value->id.' respons provider refill bukan JSON valid');

                return;
            }

            $providerRefillId = $orderPlacement->searchKey($jsonResult, (string) $apiRefill->refill_id_key);

            if (empty($providerRefillId) || is_array($providerRefillId) || is_object($providerRefillId)) {
                $this->warn('Refill #'.$value->id.' id refill provider tidak ditemukan pada respons');

                return;
            }

            $dataInput['api_refill_id'] = $providerRefillId;
            $dataInput['api_log_refill'] = mb_substr($body, 0, 100);
        }

        if ($providerRefillId != null) {
            DB::transaction(function () use ($value, $dataInput) {
                RefillList::query()->whereKey($value->id)->update($dataInput);
            });

            $this->info('Berhasil Refill. ID Refill: '.(is_bool($providerRefillId) ? '1' : $providerRefillId));
        }
    }
}
