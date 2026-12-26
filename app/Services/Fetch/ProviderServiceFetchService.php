<?php

namespace App\Services\Fetch;

use App\Models\ApiProvider;
use App\Models\ApiService;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceLog;
use App\Services\Cron\ProviderParamBuilder;
use App\Support\LegacyText;
use App\Support\SafeOutboundUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Exception ramah untuk kegagalan konfigurasi/provider (bukan bug internal).
 * Didefinisikan di file yang sama agar modul ini tetap tiga file.
 */
class ProviderFetchException extends \RuntimeException {}

/**
 * Pengambil daftar layanan dari provider SMM (porting perilaku legacy
 * Fetch_service_single / Fetch_service_cat_on_cat /
 * Fetch_service_massal_by_category / Fetch_service_massal / Get_services).
 *
 * Alur:
 *  - POST form ke api_service.end_point dengan param custom
 *    (api_request_param api_type='service', via ProviderParamBuilder).
 *  - Ambil payload di data_service_key (bila bukan '-'/kosong), else root.
 *  - Normalisasi map keyed-id maupun list item menjadi daftar item.
 *  - Mapping item -> harga jual = (harga * kurs bila dollar_us) + profit
 *    (persen => base * profit / 100, biasa => profit).
 *  - Import ke tabel service: duplikat (api_id + api_service_id) DILEWATI
 *    (perilaku legacy Fetch_service_single bulk-add & Get_services jalur
 *    layanan baru), kategori lokal eksplisit atau auto-create dari nama
 *    kategori provider (nama bersih + slug unik).
 */
class ProviderServiceFetchService
{
    public function __construct(
        private readonly ProviderParamBuilder $paramBuilder,
        private readonly ProviderDescriptionFetcher $descriptionFetcher,
    ) {}

    public function provider(int $apiId): ApiProvider
    {
        $provider = ApiProvider::query()->find($apiId);

        if (! $provider) {
            throw new ProviderFetchException('Provider API tidak ditemukan.');
        }

        return $provider;
    }

    /**
     * Resolve konfigurasi harga: input form menimpa nilai provider.
     *
     * @param  array<string, mixed>  $input
     * @return array{currency: string, kurs: float, profit_type: string, profit: float}
     */
    public function resolvePricing(ApiProvider $provider, array $input = []): array
    {
        $currency = $input['currency'] ?? null;

        if (! in_array($currency, ['idr', 'dollar_us'], true)) {
            $currency = in_array($provider->currency, ['idr', 'dollar_us'], true)
                ? (string) $provider->currency
                : 'idr';
        }

        $kurs = 1.0;

        if ($currency === 'dollar_us') {
            $inputKurs = $input['kurs'] ?? null;

            if (is_numeric($inputKurs) && (float) $inputKurs > 0) {
                $kurs = (float) $inputKurs;
            } elseif ((float) $provider->kurs > 0) {
                $kurs = (float) $provider->kurs;
            } else {
                throw new \InvalidArgumentException('Kurs wajib diisi untuk mata uang dollar_us.');
            }
        }

        $profitType = $input['profit_type'] ?? null;

        if (! in_array($profitType, ['biasa', 'persen'], true)) {
            $profitType = in_array($provider->profit_type, ['biasa', 'persen'], true)
                ? (string) $provider->profit_type
                : 'biasa';
        }

        $profitRaw = $input['profit'] ?? null;
        $profit = is_numeric($profitRaw) ? (float) $profitRaw : (float) $provider->profit;

        if ($profit < 0) {
            $profit = 0.0;
        }

        return [
            'currency' => (string) $currency,
            'kurs' => $kurs,
            'profit_type' => (string) $profitType,
            'profit' => $profit,
        ];
    }

    /**
     * Ambil layanan provider lalu kembalikan item hasil mapping (harga jual).
     *
     * @param  array<string, mixed>  $pricingInput
     * @param  array<int, mixed>|null  $onlyIds  batasi resolusi deskripsi ke id tertentu (null = semua)
     * @return list<array<string, mixed>>
     */
    public function fetchMapped(
        ApiProvider $provider,
        array $pricingInput = [],
        bool $requireCategory = false,
        ?array $onlyIds = null,
    ): array {
        $pricing = $this->resolvePricing($provider, $pricingInput);
        [$config, $items] = $this->fetchItems($provider, $requireCategory);

        $mapped = $this->mapItems($config, $items, $pricing);
        $descriptions = $this->descriptionFetcher->resolveDescriptionsFromApi($config, $items, $onlyIds);
        $this->descriptionFetcher->applyResolvedDescriptions($mapped, $descriptions);

        return $mapped;
    }

    /**
     * Kategori unik dari layanan provider untuk dropdown.
     *
     * @return list<array{value: string, label: string}>
     */
    public function categoryOptions(ApiProvider $provider): array
    {
        [$config, $items] = $this->fetchItems($provider, true);

        $seen = [];
        $categories = [];

        foreach ($items as $item) {
            $name = $this->categoryFromItem($config, $item);

            if (! isset($seen[$name])) {
                $seen[$name] = true;
                $categories[] = ['value' => $name, 'label' => $name];
            }
        }

        return $categories;
    }

    /**
     * Ringkasan jumlah layanan per kategori provider.
     *
     * @param  list<array<string, mixed>>  $mapped
     * @return list<array{name: string, count: int}>
     */
    public function providerCategories(array $mapped): array
    {
        $counts = [];

        foreach ($mapped as $item) {
            $name = (string) ($item['category'] ?? 'Uncategorized');
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }

        $categories = [];

        foreach ($counts as $name => $count) {
            $categories[] = ['name' => (string) $name, 'count' => (int) $count];
        }

        return $categories;
    }

    /**
     * Nama kategori bersih (repair mojibake/entitas HTML), bebas emoji 4-byte
     * agar aman untuk kolom legacy utf8mb3/utf8_swedish_ci, + default CI.
     */
    public function normalizeCategoryName(mixed $raw): string
    {
        if ($raw === null || is_array($raw) || is_object($raw)) {
            return 'Uncategorized';
        }

        $value = trim((string) $raw);

        if ($value === '' || $value === '-') {
            return 'Uncategorized';
        }

        $repaired = LegacyText::repairName($value);
        $clean = trim((string) LegacyText::stripFourByteChars((string) $repaired));

        if ($clean === '' || $clean === '-') {
            return 'Uncategorized';
        }

        return mb_substr($clean, 0, 100, 'UTF-8');
    }

    /**
     * Cari kategori lokal berdasarkan nama bersih; buat baru dengan slug
     * unik bila belum ada. Semua string query/insert bebas code point 4-byte
     * dan <= 100 karakter agar aman di kolom legacy utf8mb3/utf8_swedish_ci.
     */
    public function findOrCreateCategory(string $name): int
    {
        $raw = trim((string) LegacyText::stripFourByteChars(trim($name)));
        $raw = mb_substr($raw, 0, 100, 'UTF-8');

        $repaired = LegacyText::repairName(trim($name));
        $clean = trim((string) LegacyText::stripFourByteChars((string) $repaired));

        if ($clean === '' || $clean === '-') {
            $clean = 'Uncategorized';
        }

        $clean = mb_substr($clean, 0, 100, 'UTF-8');

        if ($raw !== '' && $raw !== '-') {
            $exact = ServiceCategory::query()->where('name', $raw)->first(['id']);

            if ($exact) {
                return (int) $exact->id;
            }
        }

        $byName = ServiceCategory::query()->where('name', $clean)->first(['id']);

        if ($byName) {
            return (int) $byName->id;
        }

        // Nama legacy bisa tersimpan dalam bentuk mojibake; accessor model
        // membersihkannya saat dibaca, jadi bandingkan nilai yang sudah bersih
        // (bebas 4-byte + trim + maks 100 karakter) agar kategori legacy cocok.
        foreach (ServiceCategory::query()->select(['id', 'name'])->get() as $category) {
            $existing = trim((string) LegacyText::stripFourByteChars((string) $category->name));
            $existing = mb_substr($existing, 0, 100, 'UTF-8');

            if ($existing === $clean) {
                return (int) $category->id;
            }
        }

        $base = Str::slug($clean);

        if ($base === '') {
            $base = 'kategori';
        }

        $base = mb_substr($base, 0, 230);
        $slug = $base;
        $suffix = 2;

        while (DB::table('service_category')->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;

            if ($suffix > 1000) {
                $slug = $base.'-'.Str::lower(Str::random(6));
                break;
            }
        }

        $category = ServiceCategory::query()->create([
            'name' => $clean,
            'slug' => $slug,
        ]);

        return (int) $category->id;
    }

    /**
     * Simpan item hasil mapping ke tabel service.
     * Duplikat (api_id + api_service_id) dilewati dan dihitung skipped.
     *
     * @param  list<array<string, mixed>>  $mapped
     * @param  callable(array<string, mixed>): int  $categoryResolver
     * @return array{inserted: int, skipped: int}
     */
    public function importMapped(ApiProvider $provider, array $mapped, callable $categoryResolver): array
    {
        $result = ['inserted' => 0, 'skipped' => 0];

        DB::transaction(function () use ($provider, $mapped, $categoryResolver, &$result): void {
            $now = now()->format('Y-m-d H:i:s');

            foreach ($mapped as $item) {
                $rawId = trim((string) ($item['service_id'] ?? ''));

                if ($rawId === '' || ! preg_match('/^\d+$/', $rawId)) {
                    $result['skipped']++;

                    continue;
                }

                $providerServiceId = (int) $rawId;

                $exists = Service::query()
                    ->where('api_id', $provider->id)
                    ->where('api_service_id', $providerServiceId)
                    ->exists();

                if ($exists) {
                    $result['skipped']++;

                    continue;
                }

                // Sanitasi defensif: item bisa datang langsung (bukan dari
                // mapItem) atau deskripsi hasil resolve endpoint provider.
                $serviceName = $this->sanitizeServiceName($item['name'] ?? null, (string) $providerServiceId);
                $serviceDescription = $this->sanitizeServiceDescription($item['description'] ?? null);
                $serviceType = $this->sanitizeServiceType($item['type'] ?? null);

                $resolverItem = $item;
                $resolverItem['category'] = $this->normalizeCategoryName($item['category'] ?? null);

                $categoryId = (int) $categoryResolver($resolverItem);

                if ($categoryId <= 0) {
                    $result['skipped']++;

                    continue;
                }

                $service = Service::query()->create([
                    'service_category_id' => $categoryId,
                    'api_id' => (int) $provider->id,
                    'api_service_id' => $providerServiceId,
                    'name' => $serviceName,
                    'description' => $serviceDescription,
                    'price' => (float) ($item['price'] ?? 0),
                    'profit' => (float) ($item['profit_amount'] ?? 0),
                    'custom_profit' => 0,
                    'min' => (int) ($item['min'] ?? 0),
                    'max' => (int) ($item['max'] ?? 0),
                    'status' => 1,
                    'api' => 1,
                    'is_refill' => ((int) ($item['is_refill'] ?? 0)) === 1 ? 1 : 0,
                    'is_cancel' => ((int) ($item['is_cancel'] ?? 0)) === 1 ? 1 : 0,
                    'is_auto_update' => 1,
                    'type' => $serviceType,
                    'time' => 'New Service',
                    'updated_at' => $now,
                ]);

                ServiceLog::query()->create([
                    'service_id' => (string) $service->id,
                    'name' => (string) $service->name,
                    'type' => 'LAYANAN BARU',
                    'note' => 'Layanan baru ditambahkan',
                    'update_type' => 'NEW SERVICE',
                    'updated_at' => $now,
                ]);

                $result['inserted']++;
            }
        });

        return $result;
    }

    /**
     * @return array{0: ApiService, 1: list<array<string, mixed>>}
     */
    private function fetchItems(ApiProvider $provider, bool $requireCategory): array
    {
        $config = $this->apiServiceConfig($provider);

        $idKey = $this->configuredKey($config->service_id_key);

        if ($idKey === null) {
            throw new ProviderFetchException('Provider belum memiliki konfigurasi ID layanan.');
        }

        if ($requireCategory && $this->configuredKey($config->category_key) === null) {
            throw new ProviderFetchException('Provider belum memiliki konfigurasi kategori layanan.');
        }

        try {
            $safe = SafeOutboundUrl::assertSafeResolved((string) $config->end_point);
            $endpoint = $safe['url'];
        } catch (\InvalidArgumentException) {
            throw new ProviderFetchException('Endpoint provider tidak valid atau tidak diizinkan.');
        }

        $params = $this->paramBuilder->forService((int) $provider->id);

        try {
            $response = Http::withOptions($safe['options'])->timeout(30)->withoutRedirecting()->asForm()->post($endpoint, $params);
        } catch (Throwable $e) {
            throw new ProviderFetchException('Gagal menghubungi provider layanan.');
        }

        if ($response->status() !== 200) {
            throw new ProviderFetchException('Respon provider tidak valid (HTTP '.$response->status().').');
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new ProviderFetchException('Format respons provider tidak valid.');
        }

        $dataKey = trim((string) $config->data_service_key);

        if ($dataKey !== '' && $dataKey !== '-') {
            if (! array_key_exists($dataKey, $json) || ! is_array($json[$dataKey])) {
                throw new ProviderFetchException('Data layanan pada respons provider tidak ditemukan.');
            }

            $rawList = $json[$dataKey];
        } else {
            $rawList = $json;
        }

        $items = [];

        foreach ($rawList as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $hasId = array_key_exists($idKey, $item)
                && $item[$idKey] !== null
                && $item[$idKey] !== ''
                && is_scalar($item[$idKey]);

            if (! $hasId) {
                // Respons map keyed-id: id layanan ada di key, bukan di item.
                if (is_string($key) || is_int($key)) {
                    $item[$idKey] = $key;
                } else {
                    continue;
                }
            }

            $items[] = $item;
        }

        return [$config, $items];
    }

    private function apiServiceConfig(ApiProvider $provider): ApiService
    {
        $config = ApiService::query()->where('api_id', $provider->id)->first();

        if (! $config) {
            throw new ProviderFetchException('API service tidak ditemukan untuk provider terpilih.');
        }

        if (trim((string) $config->end_point) === '') {
            throw new ProviderFetchException('Provider belum memiliki end_point layanan.');
        }

        if (! $this->paramBuilder->hasParams((int) $provider->id, 'service')) {
            throw new ProviderFetchException('Provider belum memiliki parameter request layanan.');
        }

        return $config;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array{currency: string, kurs: float, profit_type: string, profit: float}  $pricing
     * @return list<array<string, mixed>>
     */
    private function mapItems(ApiService $config, array $items, array $pricing): array
    {
        $mapped = [];

        foreach ($items as $item) {
            $mapped[] = $this->mapItem($config, $item, $pricing);
        }

        return $mapped;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{currency: string, kurs: float, profit_type: string, profit: float}  $pricing
     * @return array<string, mixed>
     */
    private function mapItem(ApiService $config, array $item, array $pricing): array
    {
        $idKey = (string) $this->configuredKey($config->service_id_key);
        $idRaw = $item[$idKey] ?? '';
        $serviceId = is_scalar($idRaw) ? trim((string) $idRaw) : '';

        $nameKey = $this->configuredKey($config->service_name_key);
        $nameRaw = $nameKey !== null ? ($item[$nameKey] ?? null) : null;
        $name = $this->sanitizeServiceName($nameRaw, $serviceId);

        $category = $this->categoryFromItem($config, $item);

        $descKey = $this->configuredKey($config->description_key);
        $descRaw = $descKey !== null ? ($item[$descKey] ?? null) : null;
        $description = $this->sanitizeServiceDescription(
            $this->descriptionFetcher->normalizeDescription(
                is_scalar($descRaw) ? (string) $descRaw : null
            )
        );

        $typeKey = $this->configuredKey($config->service_type_key);
        $typeRaw = $typeKey !== null ? ($item[$typeKey] ?? null) : null;
        $type = $this->sanitizeServiceType($typeRaw);

        $minKey = $this->configuredKey($config->min_key);
        $maxKey = $this->configuredKey($config->max_key);
        $min = $minKey !== null ? $this->toInt($item[$minKey] ?? null) : 0;
        $max = $maxKey !== null ? $this->toInt($item[$maxKey] ?? null) : 0;

        $refillKey = $this->configuredKey($config->refill_key) ?? 'refill';
        $cancelKey = $this->configuredKey($config->cancel_key) ?? 'cancel';
        $isRefill = $this->parseFlag($item[$refillKey] ?? 0);
        $isCancel = $this->parseFlag($item[$cancelKey] ?? 0);

        $priceKey = $this->configuredKey($config->price_key);
        $rawPrice = $priceKey !== null ? ($item[$priceKey] ?? 0) : 0;
        $rawPrice = is_numeric($rawPrice) ? (float) $rawPrice : 0.0;

        $basePrice = $pricing['currency'] === 'dollar_us'
            ? $rawPrice * (float) $pricing['kurs']
            : $rawPrice;

        $profitAmount = $pricing['profit_type'] === 'persen'
            ? $basePrice * (float) $pricing['profit'] / 100
            : (float) $pricing['profit'];

        $sellPrice = $basePrice + $profitAmount;

        return [
            'service_id' => $serviceId,
            'name' => $name,
            'category' => $category,
            'description' => $description,
            'price' => round($sellPrice, 2),
            'min' => $min,
            'max' => $max,
            'type' => $type,
            'is_refill' => $isRefill,
            'is_cancel' => $isCancel,
            'base_price' => round($basePrice, 2),
            'profit_amount' => round($profitAmount, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function categoryFromItem(ApiService $config, array $item): string
    {
        $key = $this->configuredKey($config->category_key);

        if ($key === null) {
            return 'Uncategorized';
        }

        return $this->normalizeCategoryName($item[$key] ?? null);
    }

    /**
     * Nama layanan bersih untuk kolom legacy utf8mb3: buang code point 4-byte,
     * trim, fallback 'Service <id>' bila kosong, maksimal 255 karakter.
     */
    private function sanitizeServiceName(mixed $raw, string $serviceId): string
    {
        $name = is_scalar($raw) ? trim((string) LegacyText::stripFourByteChars((string) $raw)) : '';

        if ($name === '' || $name === '-') {
            $name = 'Service '.$serviceId;
        }

        return mb_substr($name, 0, 255, 'UTF-8');
    }

    /**
     * Deskripsi layanan bersih: buang code point 4-byte, pertahankan karakter
     * BMP/newline, fallback '-' bila kosong, dan batasi <= 65535 byte (TEXT).
     */
    private function sanitizeServiceDescription(mixed $raw): string
    {
        $description = is_scalar($raw) ? (string) LegacyText::stripFourByteChars((string) $raw) : '';

        if (trim($description) === '') {
            return '-';
        }

        if (strlen($description) > 65535) {
            $description = mb_strcut($description, 0, 65535, 'UTF-8');
        }

        return $description;
    }

    /**
     * Tipe layanan bersih untuk kolom legacy utf8_swedish_ci: buang code point
     * 4-byte, trim, fallback 'Default' bila kosong, maksimal 250 karakter.
     */
    private function sanitizeServiceType(mixed $raw): string
    {
        $type = is_scalar($raw) ? trim((string) LegacyText::stripFourByteChars((string) $raw)) : '';

        if ($type === '' || $type === '-') {
            $type = 'Default';
        }

        return mb_substr($type, 0, 250, 'UTF-8');
    }

    /**
     * Nilai key konfigurasi yang bermakna; '', '-' dan null dianggap tidak diatur.
     */
    private function configuredKey(mixed $value): ?string
    {
        $key = trim((string) $value);

        return ($key === '' || $key === '-') ? null : $key;
    }

    /**
     * Flag refill/cancel ala CI Fetch_service_single (0/1).
     */
    private function parseFlag(mixed $raw): int
    {
        return in_array($raw, [1, '1', true, 'true', 'TRUE'], true) ? 1 : 0;
    }

    private function toInt(mixed $value): int
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return 0;
        }

        return is_numeric($value) ? (int) $value : 0;
    }
}
