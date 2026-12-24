<?php

namespace App\Console\Commands\Cron;

use App\Models\ApiProvider;
use App\Models\ApiRefill;
use App\Models\OrderList;
use App\Models\RefillList;
use App\Services\Cron\ProviderParamBuilder;
use App\Services\Order\OrderPlacementService;
use App\Services\Provider\ProviderResponseLogger;
use App\Support\SafeOutboundUrl;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Port cronjob/Order.php::refill().
 *
 * Ambil maks. 20 refill_list status Pending yang api_refill_id-nya masih
 * kosong/zero (null, '', '0'), urut id DESC. Baris Pending yang sudah punya
 * api_refill_id (mis. hasil aksi user/force refill) tidak dipilih agar tidak
 * dikirim ulang. Sebelum HTTP tiap baris diklaim atomik dengan UPDATE
 * bersyarat Pending -> Processing; bila affected != 1 baris dilewati
 * sehingga dua scheduler/command overlap tidak pernah mengirim refill yang
 * sama dua kali.
 *
 * Setelah klaim:
 *  - provider manual (api.is_manual=1): tanpa HTTP, api_refill_id
 *    diisi true ala CI (tersimpan '1') dan log 0;
 *  - provider non-manual: POST form ke api_refill.end_point dengan
 *    param api_type='refill' (custom literal, 'order_id' =>
 *    order.api_order_id), ambil id refill provider lewat search_key
 *    (refill_id_key), isi api_refill_id + api_log_refill (dipotong
 *    aman karena kolom varchar(111)).
 *
 * Hasil sukses mengembalikan status Processing -> Pending secara
 * bersyarat (agar sync status legacy tetap berjalan) tanpa me-reset
 * api_refill_id maupun created_at. Kegagalan preflight sebelum HTTP
 * melepas klaim Processing -> Pending; kegagalan setelah percobaan HTTP
 * dimulai menandai baris Error secara bersyarat (fail-closed terhadap
 * double refill) dan tidak pernah dikirim ulang otomatis.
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
        $targets = $this->whereEmptyProviderRefillId(
            RefillList::query()->where('status', 'Pending')
        )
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

        if (! $this->claim($value->id, $now)) {
            $this->info('Refill #'.$value->id.' sudah diklaim atau berubah; dilewati');

            return;
        }

        $httpStarted = false;

        try {
            $order = OrderList::query()->find($value->order_id);
            $api = ApiProvider::query()->find($value->api_id);

            if (! $api) {
                $this->error('Refill #'.$value->id.' API #'.$value->api_id.' tidak ditemukan');
                $this->releaseClaim($value->id, $now);

                return;
            }

            if ((int) $api->is_manual === 1) {
                // Ala CI: provider manual dianggap berhasil dengan id true.
                $providerRefillId = true;
                $providerLog = 0;
            } else {
                $apiRefill = ApiRefill::query()->where('api_id', $value->api_id)->first();

                if (! $apiRefill) {
                    $this->error('Refill #'.$value->id.' konfigurasi api_refill untuk API #'.$value->api_id.' tidak ditemukan');
                    $this->releaseClaim($value->id, $now);

                    return;
                }

                if (! $paramBuilder->hasParams((int) $value->api_id, 'refill')) {
                    $this->warn('Refill #'.$value->id.' tidak punya api_request_param refill; dilewati');
                    $this->releaseClaim($value->id, $now);

                    return;
                }

                $params = $paramBuilder->forRefill((int) $value->api_id, $order?->api_order_id);

                // Validasi endpoint adalah preflight: belum ada request terkirim.
                try {
                    $safe = SafeOutboundUrl::assertSafeResolved((string) $apiRefill->end_point);
                    $endPoint = $safe['url'];
                } catch (Throwable $e) {
                    $this->error('Refill #'.$value->id.' endpoint provider refill tidak valid: '.$e->getMessage());
                    $this->releaseClaim($value->id, $now);

                    return;
                }

                // Mulai titik ini percobaan HTTP sudah dimulai; kegagalan
                // berikutnya fail-closed (status Error, tidak auto-resend).
                $httpStarted = true;

                $logContext = [
                    'user_id' => $value->user_id,
                    'order_id' => $value->order_id,
                    'order_refill_id' => $value->id,
                    'service_id' => $order?->service_id,
                    'service_provider_id' => $value->api_id,
                ];

                try {
                    $response = Http::withOptions($safe['options'])
                        ->timeout(30)
                        ->withoutRedirecting()
                        ->withHeaders(['Accept' => 'application/json'])
                        ->asForm()
                        ->post($endPoint, $params);
                } catch (Throwable $e) {
                    app(ProviderResponseLogger::class)->record(
                        ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE,
                        false,
                        ['exception' => get_class($e), 'message' => $e->getMessage()],
                        $logContext
                    );

                    $this->error('Refill #'.$value->id.' gagal memanggil provider refill: '.$e->getMessage());
                    $this->failAfterHttp($value->id, $now);

                    return;
                }

                $body = $response->body();
                $json = json_decode($body, true);
                $responseLogs = is_array($json) ? $json : [
                    'http_status' => $response->status(),
                    'body' => mb_substr($body, 0, 60000),
                ];

                if ($response->status() !== 200) {
                    app(ProviderResponseLogger::class)->record(
                        ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE,
                        false,
                        [
                            'http_status' => $response->status(),
                            'body' => mb_substr($body, 0, 60000),
                        ],
                        $logContext
                    );

                    $this->warn('Refill #'.$value->id.' HTTP '.$response->status().' saat minta refill');
                    $this->failAfterHttp($value->id, $now);

                    return;
                }

                $jsonResult = $response->json();

                if (! is_array($jsonResult)) {
                    app(ProviderResponseLogger::class)->record(
                        ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE,
                        false,
                        $responseLogs,
                        $logContext
                    );

                    $this->warn('Refill #'.$value->id.' respons provider refill bukan JSON valid');
                    $this->failAfterHttp($value->id, $now);

                    return;
                }

                $providerRefillId = $orderPlacement->searchKey($jsonResult, (string) $apiRefill->refill_id_key);

                if (empty($providerRefillId) || is_array($providerRefillId) || is_object($providerRefillId)) {
                    app(ProviderResponseLogger::class)->record(
                        ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE,
                        false,
                        $responseLogs,
                        $logContext
                    );

                    $this->warn('Refill #'.$value->id.' id refill provider tidak ditemukan pada respons');
                    $this->failAfterHttp($value->id, $now);

                    return;
                }

                app(ProviderResponseLogger::class)->record(
                    ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE,
                    true,
                    $responseLogs,
                    $logContext
                );

                $providerLog = mb_substr($body, 0, 100);
            }

            // Manual: true ala CI tersimpan sebagai '1'; non-manual: id provider.
            $storedProviderId = is_bool($providerRefillId)
                ? ($providerRefillId ? '1' : '0')
                : $providerRefillId;

            $affected = RefillList::query()
                ->whereKey($value->id)
                ->where('status', 'Processing')
                ->update([
                    'status' => 'Pending',
                    'api_refill_id' => $storedProviderId,
                    'api_log_refill' => $providerLog,
                    'updated_at' => $now,
                ]);

            if ($affected !== 1) {
                $this->warn('Refill #'.$value->id.' status sudah berubah oleh proses lain; hasil provider tidak ditimpa');

                return;
            }

            $this->info('Berhasil Refill. ID Refill: '.(is_bool($providerRefillId) ? '1' : $providerRefillId));
        } catch (Throwable $e) {
            $this->error('Refill #'.$value->id.' gagal diproses: '.$e->getMessage());

            try {
                if ($httpStarted) {
                    $this->failAfterHttp($value->id, $now);
                } else {
                    $this->releaseClaim($value->id, $now);
                }
            } catch (Throwable) {
                // Biarkan status tetap Processing bila pemulihan juga gagal
                // (fail-closed: tidak akan dikirim ulang otomatis).
            }
        }
    }

    /**
     * Klaim atomik sebelum HTTP: hanya berhasil bila baris masih Pending
     * dan api_refill_id masih kosong/zero pada saat UPDATE dijalankan.
     */
    private function claim(int $id, string $now): bool
    {
        $affected = $this->whereEmptyProviderRefillId(
            RefillList::query()
                ->whereKey($id)
                ->where('status', 'Pending')
        )->update([
            'status' => 'Processing',
            'updated_at' => $now,
        ]);

        return $affected === 1;
    }

    /**
     * Lepas klaim preflight: Processing -> Pending tanpa menyentuh
     * api_refill_id/created_at.
     */
    private function releaseClaim(int $id, string $now): void
    {
        RefillList::query()
            ->whereKey($id)
            ->where('status', 'Processing')
            ->update([
                'status' => 'Pending',
                'updated_at' => $now,
            ]);
    }

    /**
     * Kegagalan setelah percobaan HTTP: tandai Error secara bersyarat
     * (hanya bila masih Processing) tanpa reset api_refill_id/created_at.
     */
    private function failAfterHttp(int $id, string $now): void
    {
        $affected = RefillList::query()
            ->whereKey($id)
            ->where('status', 'Processing')
            ->update([
                'status' => 'Error',
                'updated_at' => $now,
            ]);

        if ($affected !== 1) {
            $this->warn('Refill #'.$id.' status sudah berubah sebelum ditandai Error; tidak ditimpa');
        }
    }

    private function whereEmptyProviderRefillId(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereNull('api_refill_id')
                ->orWhere('api_refill_id', '')
                ->orWhere('api_refill_id', '0');
        });
    }
}
