<?php

namespace App\Services\Order;

use App\Models\ApiOrder;
use App\Models\ApiProvider;
use App\Models\ApiRequestParam;
use App\Models\CustomPrice;
use App\Models\LogBalanceUsage;
use App\Models\OrderList;
use App\Models\Service;
use App\Models\User;
use App\Services\Pricing\CustomPriceCalculator;
use App\Services\Provider\ProviderResponseLogger;
use App\Support\ProviderParam;
use App\Support\SafeOutboundUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pembuatan order web/API setara CI:
 *  - Web  : application/controllers/request/Order.php::single()
 *           (Order.php hanya menampilkan form & refill/cancel; POST-nya ke request/Order)
 *  - API  : application/controllers/Api.php::order()
 *
 * Perbedaan channel yang dipertahankan dari CI:
 *  - API mensyaratkan service.api = 1, web tidak (hanya status = 1).
 *  - Override quantity type Package (= max) & Mentions Custom List (= jumlah
 *    baris custom_link) hanya ada di web; API tidak melakukannya.
 *  - Keduanya mengisi next_refill = +1 hari saat pembuatan. Kolom next_cancel
 *    ADA di order_list, tetapi CI tidak mengisinya saat create (baru diisi
 *    aksi cancel), jadi di sini dibiarkan null.
 *
 * PENGAMAN PROVIDER (syarat mutlak unit order-create):
 *  - Konfigurasi provider divalidasi sebelum transaksi; konfigurasi tidak
 *    lengkap -> OrderPlacementException 'Layanan sedang mengalami gangguan'
 *    TANPA insert order.
 *  - Saldo didebit + order Pending dibuat dalam SATU transaksi yang commit
 *    sebelum HTTP ke provider non-manual (provider manual tanpa HTTP).
 *  - Kegagalan HTTP/provider setelah commit dikompensasi (order Error +
 *    is_refund=1, price/profit 0, saldo dikredit ulang + log 'refund order'),
 *    lalu OrderPlacementException 'Layanan sedang mengalami gangguan'.
 *  - idempotency_key opsional mencegah duplikasi sukses (cache hasil + lock).
 */
class OrderPlacementService
{
    private const MAX_QUANTITY = 1000000000;

    /**
     * Status aktif yang dihitung terhadap limit_order per user + target.
     * 'In progress' wajib ikut: CI hanya menghitung Pending/Processing
     * sehingga order yang sudah berubah ke In progress tidak terhitung
     * (bug legacy yang diperbaiki di sini).
     */
    private const ORDER_LIMIT_ACTIVE_STATUSES = ['Pending', 'Processing', 'In progress'];

    private const ORDER_LIMIT_MESSAGE = 'Mohon menunggu sampai pesanan sebelumnya dengan target yang sama selesai diproses.';

    public function __construct(private readonly CustomPriceCalculator $customPriceCalculator) {}

    /**
     * @param  array<string, mixed>  $data  service_id, target, quantity,
     *                                      comments?, custom_link?, usernames?,
     *                                      hashtags?, poll?, username?,
     *                                      custom_comments?, mentions_custom_list?,
     *                                      comment_replies?, ip_address?
     *
     * @throws OrderPlacementException 'Layanan tidak tersedia' |
     *                                 'Jumlah pesanan tidak sesuai.' |
     *                                 'Saldo tidak mencukupi' |
     *                                 'Mohon menunggu sampai pesanan sebelumnya dengan target yang sama selesai diproses.' |
     *                                 'Layanan sedang mengalami gangguan'
     */
    public function place(User $user, array $data, string $channel = 'web'): OrderList
    {
        $isApiChannel = $channel === 'api';

        // CHECK SERVICE //
        $serviceId = isset($data['service_id']) && is_numeric($data['service_id'])
            ? (int) $data['service_id']
            : 0;

        $service = $serviceId > 0 ? Service::query()->find($serviceId) : null;

        if (! $service || (int) $service->status !== 1) {
            throw new OrderPlacementException('Layanan tidak tersedia');
        }

        if ($isApiChannel && (int) $service->api !== 1) {
            throw new OrderPlacementException('Layanan tidak tersedia');
        }
        // END CHECK SERVICE //

        $target = $this->cleanNullableString($data['target'] ?? null);
        if ($target === null || $target === '') {
            throw new OrderPlacementException('Target tidak boleh kosong');
        }

        $customComments = $this->cleanNullableString(
            $data['custom_comments'] ?? $data['comments'] ?? $data['custom_comment'] ?? null
        );
        $customLink = $this->cleanNullableString($data['custom_link'] ?? null);

        // CHECK SERVICE TYPE (quantity turunan) //
        $min = (int) $service->min;
        $max = (int) $service->max;

        // Layanan dengan max <= 0 ditolak (bukan dianggap tanpa batas).
        if ($max <= 0) {
            throw new OrderPlacementException('Jumlah pesanan tidak sesuai.');
        }

        $isDerivedQuantity = $service->type === 'Custom Comments'
            || (! $isApiChannel && in_array($service->type, ['Package', 'Mentions Custom List'], true));

        // Input quantity non-turunan diparse ketat: hanya bilangan bulat
        // positif (int atau string digit); float/desimal/teks/negatif/nol
        // menjadi 0 dan ditolak pemeriksaan batas di bawah.
        $quantity = $isDerivedQuantity ? 0 : $this->parseStrictQuantity($data['quantity'] ?? null);

        if ($service->type === 'Custom Comments') {
            // CI memakai explode('\r\n', ...) (literal single-quote); maksudnya
            // jumlah baris tak kosong dari comments/custom_comments.
            $quantity = $this->countNonEmptyLines(
                $this->paramString($data['comments'] ?? $data['custom_comments'] ?? $data['custom_comment'] ?? null)
            );
        }

        if (! $isApiChannel && $service->type === 'Package') {
            $quantity = $max;
        }

        if (! $isApiChannel && $service->type === 'Mentions Custom List') {
            $quantity = $this->countNonEmptyLines(
                $this->paramString($data['custom_link'] ?? $data['mentions_custom_list'] ?? $data['mentionsCustomList'] ?? null)
            );
        }
        // END CHECK SERVICE TYPE //

        // CHECK ORDER DETAIL //
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new OrderPlacementException('Jumlah pesanan tidak sesuai.');
        }

        if ($quantity < $min || $quantity > $max) {
            throw new OrderPlacementException('Jumlah pesanan tidak sesuai.');
        }
        // END CHECK ORDER DETAIL //

        // SET PRICE & PROFIT //
        [$price, $profit] = $this->calculatePriceProfit($service, $quantity);

        $customPrice = CustomPrice::query()
            ->where('service_id', $service->id)
            ->where('user_id', $user->id)
            ->first();

        if ($customPrice) {
            [$price, $profit] = $this->calculatePriceProfit($service, $quantity, $customPrice);
        }

        if ($service->type === 'Package' || $service->type === 'Custom Comments Package') {
            // CI menimpa hasil custom_price di sini dengan harga service per unit.
            $price = $quantity * (float) $service->price;
            $profit = $quantity * (float) $service->profit;
        }
        // END SET PRICE & PROFIT //

        $idempotencyKey = $this->normalizeIdempotencyKey(
            $data['idempotency_key'] ?? $data['idempotencyKey'] ?? null
        );

        if ($idempotencyKey === null) {
            return $this->executePlacement(
                $user,
                $service,
                $data,
                $target,
                $quantity,
                $price,
                $profit,
                $customComments,
                $customLink,
                $isApiChannel
            );
        }

        $hash = hash('sha256', $idempotencyKey);
        $lockKey = 'order-placement-lock:' . $user->id . ':' . $hash;
        $resultKey = 'order-placement-result:' . $user->id . ':' . $hash;

        $lock = null;
        try {
            $lock = Cache::lock($lockKey, 60);
            $lock->block(10);
        } catch (Throwable) {
            // Fail-safe: bila lock tidak tersedia, lanjut tanpa lock agar
            // permintaan tidak crash (pemeriksaan cache tetap dijalankan).
            $lock = null;
        }

        try {
            $cachedOrder = $this->cachedIdempotentOrder($user, $resultKey);
            if ($cachedOrder !== null) {
                if ($user->exists) {
                    $user->refresh();
                }

                return $cachedOrder;
            }

            $order = $this->executePlacement(
                $user,
                $service,
                $data,
                $target,
                $quantity,
                $price,
                $profit,
                $customComments,
                $customLink,
                $isApiChannel
            );

            Cache::put($resultKey, (int) $order->id, 86400);

            return $order;
        } finally {
            if ($lock !== null) {
                try {
                    $lock->release();
                } catch (Throwable) {
                    // Abaikan kegagalan pelepasan lock.
                }
            }
        }
    }

    /**
     * Tegakkan setting `website_config.limit_order` untuk channel web:
     * jumlah order aktif dengan target sama milik user yang sama tidak boleh
     * mencapai limit. Channel API tidak dibatasi (setara legacy CI).
     * Konten website_config dibaca langsung dari DB (tanpa cache) agar
     * perubahan admin langsung berlaku.
     *
     * @throws OrderPlacementException bila jumlah order aktif mencapai limit
     */
    private function assertTargetOrderLimit(User $user, string $target, bool $isApiChannel): void
    {
        if ($isApiChannel) {
            return;
        }

        $limit = DB::table('website_config')->where('name', 'limit_order')->value('value');

        if (! is_numeric($limit) || (int) $limit <= 0) {
            return;
        }

        $activeCount = OrderList::query()
            ->where('user_id', $user->id)
            ->where('target', $target)
            ->whereIn('status', self::ORDER_LIMIT_ACTIVE_STATUSES)
            ->count();

        if ($activeCount >= (int) $limit) {
            throw new OrderPlacementException(self::ORDER_LIMIT_MESSAGE);
        }
    }

    /**
     * Eksekusi penempatan setelah validasi & harga: precheck limit & saldo,
     * validasi konfigurasi provider, reservasi transaksional (debit + order
     * Pending), commit, lalu panggil provider non-manual setelah commit.
     *
     * @param  array<string, mixed>  $data
     */
    private function executePlacement(
        User $user,
        Service $service,
        array $data,
        string $target,
        int $quantity,
        float $price,
        float $profit,
        ?string $customComments,
        ?string $customLink,
        bool $isApiChannel
    ): OrderList {
        // CHECK USER BALANCE (pra-cek ala CI sebelum memanggil provider,
        // agar tidak ada order provider yatim bila saldo jelas kurang) //
        if ($user->exists) {
            // Saldo dari DB (loop massal memakai instance User yang sama).
            $user->refresh();
        }

        // Precheck limit_order sebelum cek saldo / prepare provider.
        $this->assertTargetOrderLimit($user, $target, $isApiChannel);

        if ((float) $user->balance < $price) {
            throw new OrderPlacementException('Saldo tidak mencukupi');
        }
        // END CHECK USER BALANCE //

        // SIAPKAN KONFIGURASI PROVIDER SEBELUM TRANSAKSI (tanpa HTTP) //
        $provider = $this->prepareProviderOrder($service, $data, $target, $quantity, $customComments);
        // END SIAPKAN KONFIGURASI PROVIDER //

        $now = now();

        $order = DB::transaction(function () use ($user, $service, $target, $quantity, $price, $profit, $customComments, $customLink, $provider, $data, $isApiChannel, $now) {
            // Kunci ulang user di dalam transaksi agar potong saldo atomik.
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            // Cek ulang limit_order setelah user row lock (menyerialkan order
            // user yang sama) agar dua request bersamaan tidak lolos limit.
            $this->assertTargetOrderLimit($lockedUser, $target, $isApiChannel);

            if ((float) $lockedUser->balance < $price) {
                throw new OrderPlacementException('Saldo tidak mencukupi');
            }

            $beginningBalance = (float) $lockedUser->balance;
            $lastBalance = $beginningBalance - $price;

            $lockedUser->forceFill(['balance' => $lastBalance])->save();

            $order = OrderList::query()->create([
                'user_id' => $lockedUser->id,
                'service_id' => $service->id,
                'service' => $this->serviceSnapshotName((string) $service->name),
                'target' => $target,
                'quantity' => $quantity,
                'price' => $price,
                'profit' => $profit,
                'status' => 'Pending',
                'is_api' => $isApiChannel ? 1 : 0,
                'is_refund' => 0,
                'is_refill' => (int) $service->is_refill,
                'is_cancel' => (int) $service->is_cancel,
                'total_refund' => 0,
                'api_id' => $provider['api_id'],
                'api_order_id' => $provider['manual_order_id'],
                'api_log_order' => null,
                'ip_address' => $this->cleanNullableString($data['ip_address'] ?? null) ?: '127.0.0.1',
                'custom_comments' => $customComments,
                'custom_link' => $customLink,
                // CI mengisi next_refill (+1 hari) saat create; next_cancel tidak diisi CI saat create.
                'next_refill' => $now->copy()->addDay()->toDateTimeString(),
                'next_cancel' => null,
                'created_at' => $now->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);

            LogBalanceUsage::query()->create([
                'user_id' => $lockedUser->id,
                'type' => 'minus',
                'category' => 'place order',
                'amount' => $price,
                'beginning_balance' => $beginningBalance,
                'last_balance' => $lastBalance,
                'description' => 'Membuat pesanan #' . $order->id,
                'created_at' => $now->toDateTimeString(),
            ]);

            return $order;
        });

        // Provider manual: id lokal sudah dibuat, tanpa HTTP.
        if ($provider['is_manual']) {
            return $order;
        }

        $logContext = [
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'service_id' => (int) $service->id,
            'service_provider_id' => (int) $provider['api_id'],
        ];

        // Provider non-manual: HTTP HANYA setelah order + debit committed.
        try {
            $response = Http::withOptions($provider['options'])
                ->timeout(15)
                ->withoutRedirecting()
                ->asForm()
                ->post((string) $provider['end_point'], $provider['params']);
        } catch (Throwable $e) {
            try {
                app(ProviderResponseLogger::class)->record(
                    ProviderResponseLogger::TYPE_ORDER_CREATE,
                    false,
                    ['exception' => get_class($e), 'message' => $e->getMessage()],
                    $logContext
                );
            } catch (Throwable) {
                // Logging best-effort tidak boleh mengubah exception utama.
            }

            $this->compensateFailedProviderOrder($order);

            throw new OrderPlacementException('Layanan sedang mengalami gangguan', 0, $e);
        }

        $failure = null;
        $failureLogs = null;
        $providerOrderId = null;
        $apiLogOrder = null;

        if ($response->status() !== 200) {
            $failure = new OrderPlacementException('Layanan sedang mengalami gangguan');
            $failureLogs = [
                'http_status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 60000),
            ];
        } else {
            $body = $response->body();
            $jsonResult = json_decode($body, true);

            if (! is_array($jsonResult)) {
                $failure = new OrderPlacementException('Layanan sedang mengalami gangguan');
                $failureLogs = [
                    'http_status' => 200,
                    'body' => mb_substr($response->body(), 0, 60000),
                ];
            } else {
                $candidate = $this->searchKey($jsonResult, (string) $provider['order_id_key']);

                if (! is_scalar($candidate) || is_bool($candidate)) {
                    $failure = new OrderPlacementException('Layanan sedang mengalami gangguan');
                    $failureLogs = $jsonResult;
                } else {
                    $candidate = trim((string) $candidate);

                    if ($candidate === '' || $candidate === '0') {
                        $failure = new OrderPlacementException('Layanan sedang mengalami gangguan');
                        $failureLogs = $jsonResult;
                    } else {
                        $providerOrderId = $candidate;
                        // Respons dipotong wajar sebelum disimpan ke kolom text.
                        $apiLogOrder = Str::limit($body, 10000, '');
                    }
                }
            }
        }

        if ($failure !== null) {
            try {
                app(ProviderResponseLogger::class)->record(
                    ProviderResponseLogger::TYPE_ORDER_CREATE,
                    false,
                    $failureLogs,
                    $logContext
                );
            } catch (Throwable) {
                // Logging best-effort tidak boleh mengubah alur kegagalan.
            }

            $this->compensateFailedProviderOrder($order);

            throw $failure;
        }

        try {
            app(ProviderResponseLogger::class)->record(
                ProviderResponseLogger::TYPE_ORDER_CREATE,
                true,
                $jsonResult,
                $logContext
            );
        } catch (Throwable) {
            // Logging best-effort tidak boleh menggagalkan order sukses.
        }

        OrderList::query()->whereKey($order->id)->update([
            'api_order_id' => $providerOrderId,
            'api_log_order' => $apiLogOrder,
            'updated_at' => now()->toDateTimeString(),
        ]);

        return OrderList::query()->findOrFail($order->id);
    }

    /**
     * Menentukan api_id, provider manual/non-manual, konfigurasi api_order,
     * params provider, dan id manual (bila manual) TANPA HTTP.
     *
     * @param  array<string, mixed>  $data
     * @return array{api_id: int, is_manual: bool, end_point: ?string, order_id_key: ?string, params: array<string, mixed>, manual_order_id: ?string, options: array<string, mixed>}
     */
    private function prepareProviderOrder(
        Service $service,
        array $data,
        string $target,
        int $quantity,
        ?string $customComments
    ): array {
        $apiId = (int) $service->api_id;
        $apiProvider = $apiId > 0 ? ApiProvider::query()->find($apiId) : null;
        $isManual = $apiProvider !== null && (int) $apiProvider->is_manual === 1;

        if ($isManual) {
            return [
                'api_id' => $apiId,
                'is_manual' => true,
                'end_point' => null,
                'order_id_key' => null,
                'params' => [],
                'manual_order_id' => $this->generateManualOrderId(),
                'options' => [],
            ];
        }

        if (! $apiProvider) {
            throw new OrderPlacementException('Layanan sedang mengalami gangguan');
        }

        $apiOrder = ApiOrder::query()->where('api_id', $apiId)->first();
        $endPoint = $apiOrder ? trim((string) $apiOrder->end_point) : '';
        $orderIdKey = $apiOrder ? trim((string) $apiOrder->order_id_key) : '';

        if (! $apiOrder || $endPoint === '' || $orderIdKey === '') {
            throw new OrderPlacementException('Layanan sedang mengalami gangguan');
        }

        // Tolak endpoint non-publik/berbahaya sebelum reservasi saldo/order.
        try {
            $safe = SafeOutboundUrl::assertSafeResolved($endPoint);
            $endPoint = $safe['url'];
        } catch (\InvalidArgumentException $e) {
            throw new OrderPlacementException('Layanan sedang mengalami gangguan', 0, $e);
        }

        return [
            'api_id' => $apiId,
            'is_manual' => false,
            'end_point' => $endPoint,
            'order_id_key' => $orderIdKey,
            'params' => $this->buildProviderParams($service, $data, $target, $quantity, $customComments),
            'manual_order_id' => null,
            'options' => $safe['options'],
        ];
    }

    /**
     * Id manual tidak tertebak dan unik secara lokal (tanpa HTTP).
     */
    private function generateManualOrderId(): string
    {
        do {
            $candidate = 'MAN-' . Str::upper(Str::random(24));
        } while (OrderList::query()->where('api_order_id', $candidate)->exists());

        return $candidate;
    }

    /**
     * Kompensasi kegagalan provider: tandai order Error + refund penuh dan
     * kredit ulang saldo user. Idempoten: hanya proses bila order masih
     * Pending dan api_order_id masih null.
     */
    private function compensateFailedProviderOrder(OrderList $order): void
    {
        try {
            $now = now();

            DB::transaction(function () use ($order, $now): void {
                $lockedOrder = OrderList::query()->whereKey($order->id)->lockForUpdate()->first();

                if (! $lockedOrder
                    || (string) $lockedOrder->status !== 'Pending'
                    || $lockedOrder->api_order_id !== null
                ) {
                    return;
                }

                $originalPrice = (float) $lockedOrder->price;

                OrderList::query()->whereKey($lockedOrder->id)->update([
                    'status' => 'Error',
                    'is_refund' => 1,
                    'total_refund' => $originalPrice,
                    'price' => 0,
                    'profit' => 0,
                    'updated_at' => $now->toDateTimeString(),
                ]);

                $lockedUser = User::query()->whereKey($lockedOrder->user_id)->lockForUpdate()->first();

                if ($lockedUser) {
                    $beginningBalance = (float) $lockedUser->balance;
                    $lastBalance = $beginningBalance + $originalPrice;

                    $lockedUser->forceFill(['balance' => $lastBalance])->save();

                    LogBalanceUsage::query()->create([
                        'user_id' => $lockedUser->id,
                        'type' => 'plus',
                        'category' => 'refund order',
                        'amount' => $originalPrice,
                        'beginning_balance' => $beginningBalance,
                        'last_balance' => $lastBalance,
                        'description' => 'Pengembalian dana pesanan #' . $lockedOrder->id . '.',
                        'created_at' => $now->toDateTimeString(),
                    ]);
                }
            });
        } catch (Throwable $e) {
            // Jangan tutupi kegagalan utama; catat bila kompensasi bermasalah.
            report($e);
        }
    }

    private function normalizeIdempotencyKey(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $key = trim((string) $value);

        if ($key === '' || strlen($key) > 128) {
            return null;
        }

        return $key;
    }

    private function cachedIdempotentOrder(User $user, string $resultKey): ?OrderList
    {
        $orderId = Cache::get($resultKey);

        if (! is_numeric($orderId)) {
            return null;
        }

        return OrderList::query()
            ->whereKey((int) $orderId)
            ->where('user_id', $user->id)
            ->first();
    }

    /**
     * Pemetaan api_request_param api_type='order' ala CI Api::order + web.
     * param_type 'custom' => param_value literal; selain itu kunci dinamis
     * di bawah ini, digating per type layanan seperti CI.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function buildProviderParams(
        Service $service,
        array $data,
        string $target,
        int $quantity,
        ?string $customComments
    ): array {
        $params = [];

        $rows = ApiRequestParam::query()
            ->where('api_id', (int) $service->api_id)
            ->where('api_type', 'order')
            ->get();

        foreach ($rows as $row) {
            $paramKey = (string) $row->param_key;
            $paramValue = (string) $row->param_value;

            if ($row->param_type === 'custom') {
                $params[$paramKey] = ProviderParam::resolveValue((int) $service->api_id, $row->param_value);
                continue;
            }

            if ($paramValue === 'custom_comment' || $paramValue === 'custom_comments') {
                if ($service->type === 'Custom Comments') {
                    $params[$paramKey] = $this->paramString(
                        $data['comments'] ?? $data['custom_comments'] ?? $data['custom_comment'] ?? $customComments
                    );
                }
            } elseif ($paramValue === 'custom_link') {
                if ($service->type === 'Custom Link') {
                    $params[$paramKey] = $this->paramString($data['custom_link'] ?? null);
                }
            } elseif ($paramValue === 'mentions_with_hashtag') {
                if ($service->type === 'Mentions with Hastag') {
                    $params[$paramKey] = $this->paramString($data['usernames'] ?? $data['inputMentions'] ?? null);
                }
            } elseif ($paramValue === 'hashtags') {
                if ($service->type === 'Mentions with Hastag') {
                    $params[$paramKey] = $this->paramString($data['hashtags'] ?? null);
                }
            } elseif ($paramValue === 'custom_comments_package' || $paramValue === 'inputCustomCommentsPackage') {
                if ($service->type === 'Custom Comments Package') {
                    $params[$paramKey] = $this->paramString(
                        $data['custom_comments'] ?? $data['inputCustomCommentsPackage'] ?? $data['comments'] ?? null
                    );
                }
            } elseif ($paramValue === 'mentions' || $paramValue === 'inputMentions') {
                if ($service->type === 'Mentions') {
                    $params[$paramKey] = $this->paramString($data['usernames'] ?? $data['inputMentions'] ?? $data['mentions'] ?? null);
                }
            } elseif ($paramValue === 'mentions_custom_list' || $paramValue === 'inputMentionsCustomList') {
                if ($service->type === 'Mentions Custom List') {
                    $params[$paramKey] = $this->paramString(
                        $data['mentions_custom_list'] ?? $data['inputMentionsCustomList'] ?? $data['custom_link'] ?? null
                    );
                }
            } elseif ($paramValue === 'mentions_hashtag') {
                if ($service->type === 'Mentions Hashtag') {
                    $params[$paramKey] = $this->paramString($data['hastag'] ?? $data['hashtag'] ?? $data['inputMentionsHashtag'] ?? null);
                }
            } elseif ($paramValue === 'hastag' || $paramValue === 'hashtag') {
                $params[$paramKey] = $this->paramString($data['hastag'] ?? $data['hashtag'] ?? null);
            } elseif ($paramValue === 'usernames') {
                $params[$paramKey] = $this->paramString($data['usernames'] ?? $data['inputMentions'] ?? null);
            } elseif ($paramValue === 'comment_likes' || $paramValue === 'inputCommentLikes') {
                if ($service->type === 'Comment Likes') {
                    $params[$paramKey] = $this->paramString($data['username'] ?? $data['inputCommentLikes'] ?? null);
                }
            } elseif ($paramValue === 'poll' || $paramValue === 'inputPoll') {
                if ($service->type === 'Poll') {
                    $params[$paramKey] = $this->paramString($data['poll'] ?? $data['inputPoll'] ?? null);
                }
            } elseif ($paramValue === 'comment_replies') {
                if ($service->type === 'comment_replies' || $service->type === 'Comment Replies') {
                    $params[$paramKey] = $this->paramString($data['comment_replies'] ?? null);
                }
            } elseif ($paramValue === 'username') {
                $params[$paramKey] = $this->paramString($data['username'] ?? $data['inputCommentLikes'] ?? null);
            } elseif ($paramValue === 'service_id') {
                $params[$paramKey] = $service->api_service_id;
            } elseif ($paramValue === 'target') {
                $params[$paramKey] = $target;
            } elseif ($paramValue === 'quantity') {
                $params[$paramKey] = $quantity;
            }
            // Token dinamis lain yang tidak dikenal CI diabaikan (seperti CI).
        }

        return $params;
    }

    /**
     * Rumus CI: max == 1 => per unit; selain itu price/1000 per unit.
     * CustomPrice memakai nilai efektif dari CustomPriceCalculator (mode
     * dinamis diskon mengikuti service.price, atau fixed override legacy).
     *
     * @return array{0: float, 1: float} [price, profit]
     */
    private function calculatePriceProfit(Service $service, int $quantity, ?CustomPrice $customPrice = null): array
    {
        return $this->customPriceCalculator->forQuantity($service, $quantity, $customPrice);
    }

    /**
     * Port search_key() dari codew_helper.php (rekursif, semirip aslinya),
     * dengan loop yang melanjutkan pencarian ke elemen berikutnya bila
     * cabang pertama tidak menemukan kunci (versi asli langsung return
     * hasil cabang pertama).
     *
     * @param  array<mixed>  $array
     */
    public function searchKey(array $array, string $search = ''): mixed
    {
        foreach ($array as $key => $val) {
            if ($key === $search) {
                return $val;
            }

            if (is_array($val)) {
                $found = $this->searchKey($val, $search);
                if ($found !== false) {
                    return $found;
                }
            }
        }

        return $this->searchKeyArrayReverse($array, $search);
    }

    /**
     * Port search_key_array_reverse() dari codew_helper.php.
     *
     * @param  array<mixed>  $array
     */
    private function searchKeyArrayReverse(array $array, string $search = ''): mixed
    {
        foreach (array_reverse($array) as $key => $val) {
            if ($key === $search) {
                return $val;
            }

            if (is_array($val)) {
                $found = $this->searchKey($val, $search);
                if ($found !== false) {
                    return $found;
                }
            }
        }

        return false;
    }

    /**
     * Kolom order_list.service bercharset utf8 (3-byte), sedangkan
     * service.name utf8mb4 dan dapat berisi emoji 4-byte (mis. 🚀) yang
     * membuat INSERT gagal total. Salinan nama layanan dibersihkan dari
     * karakter di luar BMP agar snapshot tetap bisa disimpan.
     */
    private function serviceSnapshotName(string $name): string
    {
        $cleaned = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $name);

        return is_string($cleaned) ? trim($cleaned) : $name;
    }

    /**
     * Parse quantity secara ketat: hanya bilangan bulat (int atau string
     * digit, tanpa tanda/desimal/eksponen). Nilai lain -> 0 agar ditolak
     * pemeriksaan batas.
     */
    private function parseStrictQuantity(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed !== '' && preg_match('/^[0-9]+$/', $trimmed) === 1) {
                return (int) $trimmed;
            }
        }

        return 0;
    }

    private function countNonEmptyLines(?string $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $lines = preg_split('/\r\n|\r|\n/', $value) ?: [];

        return count(array_filter($lines, static fn ($line) => trim((string) $line) !== ''));
    }

    private function cleanNullableString(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }

        $cleaned = trim(strip_tags((string) $value));

        return $cleaned === '' ? null : $cleaned;
    }

    private function paramString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $parts[] = (string) $item;
                }
            }

            return implode("\n", $parts);
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? (string) $value : null;
    }
}
