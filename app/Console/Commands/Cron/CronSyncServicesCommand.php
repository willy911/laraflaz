<?php

namespace App\Console\Commands\Cron;

use App\Models\ApiProvider;
use App\Models\ApiService;
use App\Models\AutoDesc;
use App\Models\Service;
use App\Models\ServiceLog;
use App\Services\Cron\ProviderParamBuilder;
use App\Services\Fetch\ProviderDescriptionFetcher;
use App\Support\SafeOutboundUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Port cronjob/Layanan.php::updates().
 *
 * Untuk tiap api is_auto_update=1 & status=1: POST ke api_service
 * endpoint dengan param custom (api_type='service'), kelompokkan
 * respons per service_id_key, lalu per service is_auto_update=1 yang
 * cocok: hitung harga baru (kurs bila dollar_us) + profit
 * (custom_profit service vs profit api), refill/cancel/min/max/type,
 * deskripsi (tertimpa auto_desc bila nama layanan mengandung keyword),
 * catat service_log pada perubahan harga/min/max, aktifkan kembali
 * layanan, dan update service. Setelah itu service yang tidak lagi
 * ada di respons provider dinonaktifkan (status 0) + service_log
 * MAINTENANCE — apa adanya seperti CI.
 *
 * Deviasi yang disengaja untuk bug CI (tercatat):
 *  - $status pada blok aktivasi CI tidak pernah didefinisikan di
 *    method ini; di PHP <8 null == 0 selalu true, di PHP 8 menjadi
 *    warning dengan hasil sama. Intent blok itu adalah "layanan yang
 *    sedang nonaktif diaktifkan kembali", jadi di sini kondisinya
 *    eksplisit: service.status == 0.
 *  - $desc awal CI membaca $value[description_key] (array hasil
 *    group_by, bukan item pertama) — menghasilkan warning & null.
 *    Di sini dibaca dari item pertama $value[0][description_key].
 *
 * Command ini memanggil provider SMM secara normal (perilaku CI);
 * kegagalan per api/per service dilog lalu lanjut, exit SUCCESS.
 */
class CronSyncServicesCommand extends Command
{
    protected $signature = 'flaz:cron-sync-services';

    protected $description = 'Sinkron daftar & harga layanan dari provider (port cronjob/Layanan::updates)';

    public function handle(ProviderParamBuilder $paramBuilder, ProviderDescriptionFetcher $descriptionFetcher): int
    {
        $listApi = ApiProvider::query()
            ->where('is_auto_update', 1)
            ->where('status', 1)
            ->get();

        $autoDescs = AutoDesc::query()->get();

        foreach ($listApi as $api) {
            try {
                $this->processApi($api, $paramBuilder, $descriptionFetcher, $autoDescs);
            } catch (Throwable $e) {
                $this->error('Api #'.$api->id.' gagal disinkron: '.$e->getMessage());

                continue;
            }
        }

        return self::SUCCESS;
    }

    private function processApi(ApiProvider $api, ProviderParamBuilder $paramBuilder, ProviderDescriptionFetcher $descriptionFetcher, $autoDescs): void
    {
        $apiService = ApiService::query()->where('api_id', $api->id)->first();

        if (! $apiService) {
            return;
        }

        $params = $paramBuilder->forService((int) $api->id);

        try {
            $safe = SafeOutboundUrl::assertSafeResolved((string) $apiService->end_point);
            $endPoint = $safe['url'];
            $response = Http::withOptions($safe['options'])->timeout(30)->withoutRedirecting()->asForm()->post($endPoint, $params);
        } catch (Throwable $e) {
            $this->error('Api #'.$api->id.' gagal memanggil provider layanan: '.$e->getMessage());

            return;
        }

        if ($response->status() !== 200) {
            $this->warn('Api #'.$api->id.' HTTP '.$response->status().' saat sync layanan');

            return;
        }

        $jsonResult = $response->json();

        if (! is_array($jsonResult)) {
            $this->warn('Api #'.$api->id.' respons provider layanan bukan JSON valid');

            return;
        }

        if ((string) $apiService->data_service_key !== '-' && (string) $apiService->data_service_key !== '') {
            $dataServiceRaw = $jsonResult[$apiService->data_service_key] ?? null;
        } else {
            $dataServiceRaw = $jsonResult;
        }

        if (! is_array($dataServiceRaw)) {
            $this->warn('Api #'.$api->id.' kunci data layanan provider tidak ditemukan');

            return;
        }

        $descriptionMap = $descriptionFetcher->resolveDescriptionsFromApi($apiService, $dataServiceRaw);

        $dataService = $this->groupByKey($dataServiceRaw, (string) $apiService->service_id_key);
        $existingServiceIds = array_keys($dataService);

        $now = now()->format('Y-m-d H:i:s');

        foreach ($dataService as $key => $value) {
            try {
                $this->processService($api, $apiService, $key, $value, $autoDescs, $now, $descriptionMap);
            } catch (Throwable $e) {
                $this->error('Service api #'.$api->id.' kunci '.$key.' gagal disinkron: '.$e->getMessage());

                continue;
            }
        }

        // Layanan yang hilang dari respons provider dinonaktifkan.
        $servicesToCheck = Service::query()
            ->where('api_id', $api->id)
            ->where('is_auto_update', 1)
            ->get();

        foreach ($servicesToCheck as $service) {
            if ((int) $service->status === 1 && ! in_array($service->api_service_id, $existingServiceIds)) {
                $updated = Service::query()->whereKey($service->id)->update(['status' => 0]);

                if ($updated) {
                    ServiceLog::query()->create([
                        'service_id' => $service->id,
                        'name' => $service->name,
                        'note' => 'Layanan tidak bisa digunakan',
                        'type' => 'MAINTENANCE',
                        'update_type' => 'DISABLED',
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $value  item-item provider untuk satu kunci layanan
     */
    private function processService(ApiProvider $api, ApiService $apiService, mixed $key, array $value, $autoDescs, string $now, array $descriptionMap): void
    {
        $service = Service::query()
            ->where('api_id', $api->id)
            ->where('api_service_id', $key)
            ->where('is_auto_update', 1)
            ->first();

        if (! $service) {
            return;
        }

        $item = $value[0] ?? null;

        if (! is_array($item)) {
            return;
        }

        $priceRaw = $item[$apiService->price_key] ?? 0;
        $price = ($api->currency === 'dollar_us')
            ? round((float) $priceRaw * (float) $api->kurs)
            : round((float) $priceRaw);
        $totalPrice = round($price + (float) $service->profit);

        if ((int) $service->custom_profit !== 0) {
            $totalProfit = round($price * (int) $service->custom_profit / 100);
        } else {
            $totalProfit = round($price * (float) $api->profit / 100);
        }

        $refill = $this->providerFlag($item, (string) $apiService->refill_key);
        $cancel = $this->providerFlag($item, (string) $apiService->cancel_key);
        $min = $item[$apiService->min_key] ?? $service->min;
        $max = $item[$apiService->max_key] ?? $service->max;

        $typeRaw = $item[$apiService->service_type_key] ?? null;
        $type = ($typeRaw !== null && $typeRaw !== '' && $typeRaw !== '-')
            ? $typeRaw
            : 'Default';

        // Deviasi terdokumentasi dari bug CI ($value[...] bukan $value[0][...]).
        $desc = $item[$apiService->description_key] ?? '';

        $descriptionKey = is_scalar($key) ? trim((string) $key) : '';
        $resolved = $descriptionKey !== '' ? ($descriptionMap[$descriptionKey] ?? null) : null;

        if (is_string($resolved) && trim($resolved) !== '' && trim($resolved) !== '-') {
            $desc = $resolved;
        }

        foreach ($autoDescs as $change) {
            $keyword = (string) $change->name;
            $serviceName = (string) ($item[$apiService->service_name_key] ?? '');

            if ($keyword !== '' && stripos($serviceName, $keyword) !== false) {
                $desc = (string) $change->description;
                break;
            }
        }

        if ((float) $service->price !== (float) $totalPrice) {
            if ((float) $service->price > (float) $totalPrice) {
                ServiceLog::query()->create([
                    'service_id' => $service->id,
                    'name' => $service->name,
                    'type' => 'PENURUNAN HARGA',
                    'note' => 'Dari Rp '.number_format($service->price, 0, ',', '.').' ke Rp '.number_format($totalPrice, 0, ',', '.'),
                    'update_type' => 'PRICE DECREASE',
                    'updated_at' => $now,
                ]);
            } else {
                ServiceLog::query()->create([
                    'service_id' => $service->id,
                    'name' => $service->name,
                    'type' => 'KENAIKAN HARGA',
                    'note' => 'Dari Rp '.number_format($service->price, 0, ',', '.').' ke Rp '.number_format($totalPrice, 0, ',', '.'),
                    'update_type' => 'PRICE INCREASE',
                    'updated_at' => $now,
                ]);
            }
        }

        if ((int) $service->min !== (int) $min) {
            ServiceLog::query()->create([
                'service_id' => $service->id,
                'name' => $service->name,
                'type' => 'JUMLAH MINIMAL',
                'note' => 'Dari '.number_format($service->min, 0, ',', '.').' ke '.number_format((float) $min, 0, ',', '.'),
                'update_type' => 'MIN CHANGE',
                'updated_at' => $now,
            ]);
        }

        if ((int) $service->max !== (int) $max) {
            ServiceLog::query()->create([
                'service_id' => $service->id,
                'name' => $service->name,
                'type' => 'JUMLAH MAXIMAL',
                'note' => 'Dari '.number_format($service->max, 0, ',', '.').' ke '.number_format((float) $max, 0, ',', '.'),
                'update_type' => 'MAX CHANGE',
                'updated_at' => $now,
            ]);
        }

        // Aktivasi kembali layanan nonaktif yang kini ada di provider
        // (CI: blok $status == 0 yang variabelnya tak terdefinisi — lihat docblock).
        if ((int) $service->status === 0) {
            $updated = Service::query()
                ->where('api_service_id', $key)
                ->where('api_id', $api->id)
                ->where('is_auto_update', 1)
                ->update(['status' => 1]);

            if ($updated) {
                ServiceLog::query()->create([
                    'service_id' => $service->id,
                    'name' => $service->name,
                    'note' => 'Layanan bisa digunakan kembali',
                    'type' => 'LAYANAN AKTIF',
                    'update_type' => 'ACTIVATED',
                    'updated_at' => $now,
                ]);
            }
        }

        $oldRefill = (int) $service->is_refill;
        $newRefill = (int) $refill;
        $oldCancel = (int) $service->is_cancel;
        $newCancel = (int) $cancel;

        if ($oldRefill !== $newRefill) {
            $refillEnabled = $newRefill === 1;

            ServiceLog::query()->create([
                'service_id' => $service->id,
                'name' => $service->name,
                'type' => $refillEnabled ? 'REFILL AKTIF' : 'REFILL NONAKTIF',
                'note' => 'Dari '.$this->supportLabel($oldRefill, 'Refill').' menjadi '.$this->supportLabel($newRefill, 'Refill'),
                'update_type' => $refillEnabled ? 'REFILL ENABLED' : 'REFILL DISABLED',
                'updated_at' => $now,
            ]);
        }

        if ($oldCancel !== $newCancel) {
            $cancelEnabled = $newCancel === 1;

            ServiceLog::query()->create([
                'service_id' => $service->id,
                'name' => $service->name,
                'type' => $cancelEnabled ? 'CANCEL AKTIF' : 'CANCEL NONAKTIF',
                'note' => 'Dari '.$this->supportLabel($oldCancel, 'Cancel').' menjadi '.$this->supportLabel($newCancel, 'Cancel'),
                'update_type' => $cancelEnabled ? 'CANCEL ENABLED' : 'CANCEL DISABLED',
                'updated_at' => $now,
            ]);
        }

        Service::query()
            ->where('api_id', $api->id)
            ->where('api_service_id', $key)
            ->where('is_auto_update', 1)
            ->update([
                'price' => $totalPrice,
                'profit' => $totalProfit,
                'min' => $min,
                'max' => $max,
                'description' => trim((string) $desc),
                'type' => $type,
                'is_refill' => $refill,
                'is_cancel' => $cancel,
            ]);

        $this->info('ID: '.$service->id.' | Layanan: '.$service->name);
    }

    /**
     * Label dukungan refill/cancel untuk note service_log.
     */
    private function supportLabel(int $flag, string $feature): string
    {
        return $flag === 1 ? 'support '.$feature : 'Tidak support '.$feature;
    }

    /**
     * array_group_by() CI (didefinisikan di ekor Layanan.php sendiri).
     *
     * @param  array<int|string, mixed>  $array
     * @return array<int|string, array<int, mixed>>
     */
    private function groupByKey(array $array, string $key): array
    {
        $result = [];

        foreach ($array as $subarray) {
            if (is_array($subarray) && array_key_exists($key, $subarray)) {
                $result[$subarray[$key]][] = $subarray;
            }
        }

        return $result;
    }

    /**
     * refill/cancel CI: nilai selain '-', null, '' dipertahankan apa
     * adanya, selain itu 0. Boolean provider disimpan mentah (di-cast
     * kolom tinyint oleh DB).
     */
    private function providerFlag(array $item, string $key): mixed
    {
        if (! array_key_exists($key, $item)) {
            return 0;
        }

        $flag = $item[$key];

        return ($flag === '-' || $flag === null || $flag === '') ? 0 : $flag;
    }
}
