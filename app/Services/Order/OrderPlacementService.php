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
 *  - Panggilan HTTP ke provider dilakukan untuk provider non-manual
 *    (perilaku CI); provider manual (is_manual = 1) tidak memanggil HTTP.
 *  - Kegagalan konfigurasi/HTTP/provider tanpa id -> OrderPlacementException
 *    'Layanan sedang mengalami gangguan', TANPA insert order.
 */
class OrderPlacementService
{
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
        $quantity = isset($data['quantity']) && is_numeric($data['quantity'])
            ? (int) $data['quantity']
            : 0;

        if ($service->type === 'Custom Comments') {
            // CI memakai explode('\r\n', ...) (literal single-quote); maksudnya
            // jumlah baris tak kosong dari comments/custom_comments.
            $quantity = $this->countNonEmptyLines(
                $this->paramString($data['comments'] ?? $data['custom_comments'] ?? $data['custom_comment'] ?? null)
            );
        }

        if (! $isApiChannel && $service->type === 'Package') {
            $quantity = (int) $service->max;
        }

        if (! $isApiChannel && $service->type === 'Mentions Custom List') {
            $quantity = $this->countNonEmptyLines(
                $this->paramString($data['custom_link'] ?? $data['mentions_custom_list'] ?? $data['mentionsCustomList'] ?? null)
            );
        }
        // END CHECK SERVICE TYPE //

        // CHECK ORDER DETAIL //
        $min = (int) $service->min;
        $max = (int) $service->max;

        if ($quantity < $min) {
            throw new OrderPlacementException('Jumlah pesanan tidak sesuai.');
        }

        if ($max > 0 && $quantity > $max) {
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

        // CHECK USER BALANCE (pra-cek ala CI sebelum memanggil provider,
        // agar tidak ada order provider yatim bila saldo jelas kurang) //
        if ($user->exists) {
            // Saldo dari DB (loop massal memakai instance User yang sama).
            $user->refresh();
        }

        if ((float) $user->balance < $price) {
            throw new OrderPlacementException('Saldo tidak mencukupi');
        }
        // END CHECK USER BALANCE //

        // CHECK API / PROVIDER (terjaga) //
        [$providerOrderId, $apiLogOrder, $apiId] = $this->resolveProviderOrder(
            $service,
            $data,
            $target,
            $quantity,
            $customComments
        );
        // END CHECK API / PROVIDER //

        $now = now();

        $order = DB::transaction(function () use ($user, $service, $target, $quantity, $price, $profit, $customComments, $customLink, $providerOrderId, $apiLogOrder, $apiId, $data, $isApiChannel, $now) {
            // Kunci ulang user di dalam transaksi agar potong saldo atomik.
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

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
                'api_id' => $apiId,
                'api_order_id' => $providerOrderId,
                'api_log_order' => $apiLogOrder,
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

        return $order;
    }

    /**
     * Menentukan api_order_id + api_log_order + api_id.
     *
     * Urutan cabang (sengaja eksplisit agar mudah diaudit):
     *  1. Provider manual (is_manual = 1): ala CI web, id buatan
     *     random_int(1111,9999) tanpa HTTP. CI web mengirim pesan WA — WA
     *     tidak direplikasi di sini.
     *  2. Bukan manual: SATU-SATUNYA tempat Http:: dipanggil.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: ?string, 2: int}
     */
    private function resolveProviderOrder(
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
            // Order manual menurut ApiProvider: tanpa HTTP ke provider.
            $providerOrderId = (string) random_int(1111, 9999);

            return [$providerOrderId, null, $apiId];
        }

        // Bukan manual — satu-satunya jalur HTTP di unit ini.
        if (! $apiProvider) {
            throw new OrderPlacementException('Layanan sedang mengalami gangguan');
        }

        $apiOrder = ApiOrder::query()->where('api_id', $apiId)->first();

        if (! $apiOrder || trim((string) $apiOrder->end_point) === '') {
            throw new OrderPlacementException('Layanan sedang mengalami gangguan');
        }

        $params = $this->buildProviderParams($service, $data, $target, $quantity, $customComments);

        try {
            $response = Http::timeout(15)->asForm()->post($apiOrder->end_point, $params);
        } catch (Throwable $e) {
            throw new OrderPlacementException('Layanan sedang mengalami gangguan', 0, $e);
        }

        if ($response->status() !== 200) {
            throw new OrderPlacementException('Layanan sedang mengalami gangguan');
        }

        $body = $response->body();
        $jsonResult = json_decode($body, true);

        if (! is_array($jsonResult)) {
            throw new OrderPlacementException('Layanan sedang mengalami gangguan');
        }

        $providerOrderId = $this->searchKey($jsonResult, (string) $apiOrder->order_id_key);

        if (empty($providerOrderId)) {
            throw new OrderPlacementException('Layanan sedang mengalami gangguan');
        }

        // Respons dipotong wajar sebelum disimpan ke kolom text.
        $apiLogOrder = Str::limit($body, 10000, '');

        return [(string) $providerOrderId, $apiLogOrder, (int) $apiProvider->id];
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
                $params[$paramKey] = $row->param_value;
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
