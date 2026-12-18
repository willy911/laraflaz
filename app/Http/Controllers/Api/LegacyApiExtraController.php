<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Child;
use App\Models\LogBalanceUsage;
use App\Models\OrderList;
use App\Models\RefillList;
use App\Models\Service;
use App\Models\User;
use App\Services\Legacy\LegacyOrderActionException;
use App\Services\Legacy\OrderActionService;
use App\Services\Order\OrderPlacementException;
use App\Services\Order\OrderPlacementService;
use App\Support\LegacyCrypto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Response;

/**
 * Sisa endpoint publik CI `application/controllers/Api.php`:
 * documentation(), documentationv2(), v2(), regenerate().
 *
 * - documentation/documentationv2: CI me-render view HTML `public/api/
 *   documentation(.v2)` dan mensyaratkan login; di sini menjadi halaman
 *   Inertia `guest/ApiDocumentation` (prop `version` = v1|v2). Kredensial
 *   milik user yang sedang login diteruskan seperti CI (secret_key =
 *   LegacyCrypto(id user), api_key miliknya sendiri); penegakan login
 *   diserahkan ke wiring route (mengikuti preseden Guest\PageController),
 *   guest menerima versi tanpa kredensial.
 * - v2(): dispatcher JSON multi-aksi CI (key + action). Aksi tulis
 *   memakai service yang sama dengan porting v1; deposit* mendelegasi ke
 *   LegacyApiWriteController persis seperti CI yang memanggil method
 *   deposit()/deposit_methods()/deposit_status() sendiri.
 * - regenerate(): CI memakai user sesi login tanpa parameter dan selalu
 *   membalas {"result": <api_key BARU>, "type": "alert", "msg": ...}
 *   (kunci `result` ditulis dua kali di CI, nilai terakhir yang menang).
 *   Di sini user juga boleh diautentikasi lewat secret_key + api_key
 *   (pola LegacyApiController) agar endpoint bisa dipakai tanpa sesi;
 *   bila secret_key diisi, kredensial wajib valid dan dicek lebih dulu.
 */
class LegacyApiExtraController extends Controller
{
    private const SECRET_MESSAGE = 'Secret key salah';

    private const API_KEY_MESSAGE = 'Api key salah';

    public function __construct(
        private OrderPlacementService $orderPlacementService,
        private OrderActionService $orderActionService
    ) {
    }

    public function documentation(): Response
    {
        return $this->documentationPage('v1');
    }

    public function documentationv2(): Response
    {
        return $this->documentationPage('v2');
    }

    private function documentationPage(string $version): Response
    {
        $user = Auth::user();

        return inertia('guest/ApiDocumentation', [
            'version' => $version,
            'secretKey' => $user ? LegacyCrypto::encrypt((string) $user->id) : null,
            'apiKey' => $user ? (string) $user->api_key : null,
            'apiUrl' => $version === 'v2' ? url('/api/v2') : url('/api'),
            'apiUrlV1' => url('/api'),
            'apiUrlV2' => url('/api/v2'),
            'regenerateUrl' => url('/api/regenerate'),
        ]);
    }

    /**
     * Buat ulang api_key user. Format baru mengikuti aturan CI
     * Lib::generate_api_key(): md5(...) = 32 karakter heksadesimal kecil.
     * Kunci lama otomatis tidak valid karena nilai di DB diganti.
     */
    public function regenerate(Request $request): JsonResponse
    {
        $user = $this->resolveRegenerateUser($request);

        if (! $user instanceof User) {
            return response()->json(['status' => false, 'data' => $user]);
        }

        $newApiKey = $this->generateApiKey((string) $user->api_key);
        $user->api_key = $newApiKey;
        $user->save();

        // Bentuk persis CI (kunci `result` CI tertimpa api_key baru).
        return response()->json([
            'result' => $newApiKey,
            'type' => 'alert',
            'msg' => 'API Key berhasil dibuat ulang.',
        ]);
    }

    /**
     * @return User|string User terpilih, atau pesan error ala CI.
     */
    private function resolveRegenerateUser(Request $request): User|string
    {
        // Jalur kredensial API: secret_key terenkripsi berisi id user.
        if ($request->filled('secret_key')) {
            $userId = LegacyCrypto::decrypt((string) $request->input('secret_key'));

            if ($userId === null || $userId === '' || ! ctype_digit($userId)) {
                return self::SECRET_MESSAGE;
            }

            $user = User::query()
                ->where('id', $userId)
                ->where('status', 1)
                ->first();

            if (! $user) {
                return self::SECRET_MESSAGE;
            }

            $expectedApiKey = (string) $user->api_key;
            $providedApiKey = (string) $request->input('api_key');
            if ($expectedApiKey === '' || $providedApiKey === ''
                || ! hash_equals($expectedApiKey, $providedApiKey)) {
                return self::API_KEY_MESSAGE;
            }

            return $user;
        }

        // Jalur sesi login (persis perilaku CI regenerate()).
        $user = Auth::user();
        if ($user instanceof User) {
            return $user;
        }

        return self::SECRET_MESSAGE;
    }

    private function generateApiKey(string $currentApiKey): string
    {
        // 16 byte acak -> 32 karakter hex kecil, sama dengan format CI.
        do {
            $candidate = bin2hex(random_bytes(16));
        } while ($candidate === $currentApiKey
            || User::query()->where('api_key', $candidate)->exists());

        return $candidate;
    }

    public function v2(): JsonResponse
    {
        $request = request();

        if (! $request->isMethod('post')) {
            return response()->json(['status' => false, 'data' => 'Permintaan salah']);
        }

        if (! $request->filled('key')) {
            return response()->json(['error' => 'Permintaan tidak sesuai']);
        }

        $user = User::query()
            ->where('api_key', (string) $request->input('key'))
            ->where('status', 1)
            ->first();

        if (! $user) {
            return response()->json(['status' => false, 'data' => 'Key salah']);
        }

        return match ((string) $request->input('action')) {
            'balance' => $this->v2Balance($user),
            'services' => $this->v2Services($user),
            'add' => $this->v2Add($request, $user),
            'status' => $this->v2Status($request, $user),
            'cancel' => $this->v2OrderAction($request, $user, 'cancel'),
            'refill' => $this->v2OrderAction($request, $user, 'refill'),
            'refill_status' => $this->v2RefillStatus($request, $user),
            'childpanel' => $this->v2ChildPanel($request, $user),
            // CI memanggil method v1-nya sendiri untuk tiga aksi ini.
            'deposit' => app(LegacyApiWriteController::class)->deposit($request),
            'deposit_methods' => app(LegacyApiWriteController::class)->deposit_methods($request),
            'deposit_status' => app(LegacyApiWriteController::class)->deposit_status($request),
            default => response()->json(['error' => 'Aksi tidak valid']),
        };
    }

    private function v2Balance(User $user): JsonResponse
    {
        return response()->json([
            'balance' => $this->numericAmount($user->balance),
            'currency' => 'IDR',
        ]);
    }

    private function v2Services(User $user): JsonResponse
    {
        $services = Service::query()
            ->where('api', 1)
            ->where('status', 1)
            ->whereHas('category')
            ->with('category')
            ->orderBy('id', 'asc')
            ->get()
            ->map(function (Service $service) {
                return [
                    'service' => (string) $service->id,
                    'category' => (string) $service->category?->name,
                    'type' => (string) $service->type,
                    'name' => (string) $service->name,
                    'rate' => (string) $service->price,
                    'min' => (string) $service->min,
                    'max' => (string) $service->max,
                    'description' => (string) $service->description,
                    'refill' => (bool) $service->is_refill,
                    'cancel' => (bool) $service->is_cancel,
                    'status' => (string) $service->status,
                    'currency' => 'IDR',
                ];
            })
            ->values()
            ->all();

        // CI v2 services membalas array mentah tanpa pembungkus status/data.
        return response()->json($services);
    }

    private function v2Add(Request $request, User $user): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'service' => ['required', 'numeric'],
            'link' => ['required'],
            'quantity' => ['nullable', 'numeric'],
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Permintaan tidak sesuai']);
        }

        $data = [
            'service_id' => $request->input('service'),
            'target' => strip_tags((string) $request->input('link')),
            'quantity' => $request->input('quantity'),
            'custom_comments' => $this->nullableStripTags(
                $request->filled('comments') ? $request->input('comments') : $request->input('custom_comments')
            ),
            'custom_link' => $this->nullableStripTags($request->input('custom_link')),
            'ip_address' => $request->ip(),
        ];

        foreach (['usernames', 'hashtags', 'hastag', 'poll', 'username', 'mentions_custom_list', 'comment_replies'] as $key) {
            if ($request->has($key)) {
                $data[$key] = $request->input($key);
            }
        }

        try {
            $order = $this->orderPlacementService->place($user, $data, 'api');
        } catch (OrderPlacementException $e) {
            return response()->json([
                'status' => false,
                'data' => rtrim($e->getMessage(), '.'),
            ]);
        }

        return response()->json(['order' => (int) $order->id]);
    }

    private function v2Status(Request $request, User $user): JsonResponse
    {
        if ($request->filled('orders')) {
            $orderIds = array_slice(
                array_filter(array_map('trim', explode(',', (string) $request->input('orders'))), 'strlen'),
                0,
                100
            );

            if ($orderIds === []) {
                return response()->json(['error' => 'Incorrect order IDs']);
            }

            $results = [];
            foreach ($orderIds as $orderId) {
                if (! ctype_digit((string) $orderId)) {
                    $results[$orderId] = ['error' => 'Incorrect order ID'];
                    continue;
                }

                $order = $this->ownedOrder($user, (int) $orderId);
                $results[$orderId] = $order
                    ? $this->orderStatusPayload($order)
                    : ['error' => 'Incorrect order ID'];
            }

            return response()->json($results);
        }

        $orderParam = (string) $request->input('order', '');
        if ($orderParam === '' || ! ctype_digit($orderParam)) {
            return response()->json(['error' => 'Incorrect order ID']);
        }

        $order = $this->ownedOrder($user, (int) $orderParam);
        if (! $order) {
            return response()->json(['error' => 'Incorrect order ID']);
        }

        return response()->json($this->orderStatusPayload($order));
    }

    private function v2OrderAction(Request $request, User $user, string $action): JsonResponse
    {
        $errorKey = $action; // 'cancel' | 'refill', kunci respons CI.

        if ($request->filled('orders')) {
            $orderIds = array_slice(
                array_filter(array_map('trim', explode(',', (string) $request->input('orders'))), 'strlen'),
                0,
                100
            );

            $results = [];
            foreach ($orderIds as $orderId) {
                if (! ctype_digit((string) $orderId)) {
                    $results[] = ['order' => $orderId, $errorKey => ['error' => 'Incorrect order ID']];
                    continue;
                }

                try {
                    $data = $action === 'cancel'
                        ? $this->orderActionService->requestCancel($user, (int) $orderId)
                        : $this->orderActionService->requestRefill($user, (int) $orderId);
                    $insertId = $action === 'cancel' ? $data['cancel_id'] : $data['refill_id'];
                    $results[] = ['order' => (int) $orderId, $errorKey => $insertId];
                } catch (LegacyOrderActionException) {
                    $results[] = ['order' => (int) $orderId, $errorKey => ['error' => 'Incorrect order ID']];
                }
            }

            return response()->json($results);
        }

        $validator = Validator::make($request->all(), [
            'order' => ['required', 'numeric'],
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Permintaan tidak sesuai']);
        }

        try {
            $data = $action === 'cancel'
                ? $this->orderActionService->requestCancel($user, (int) $request->input('order'))
                : $this->orderActionService->requestRefill($user, (int) $request->input('order'));
        } catch (LegacyOrderActionException) {
            return response()->json(['error' => 'Incorrect order ID']);
        }

        $insertId = $action === 'cancel' ? $data['cancel_id'] : $data['refill_id'];

        return response()->json([$errorKey => $insertId]);
    }

    private function v2RefillStatus(Request $request, User $user): JsonResponse
    {
        if ($request->filled('refills')) {
            $refillIds = array_slice(
                array_filter(array_map('trim', explode(',', (string) $request->input('refills'))), 'strlen'),
                0,
                100
            );

            $results = [];
            foreach ($refillIds as $refillId) {
                if (! ctype_digit((string) $refillId)) {
                    $results[] = ['refill' => $refillId, 'status' => ['error' => 'Refill not found']];
                    continue;
                }

                $refill = $this->ownedRefill($user, (int) $refillId);
                $results[] = $refill
                    ? ['refill' => (int) $refillId, 'status' => $this->mappedRefillStatus($refill)]
                    : ['refill' => (int) $refillId, 'status' => ['error' => 'Refill not found']];
            }

            return response()->json($results);
        }

        $validator = Validator::make($request->all(), [
            'refill' => ['required', 'numeric'],
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Permintaan tidak sesuai']);
        }

        $refill = $this->ownedRefill($user, (int) $request->input('refill'));
        if (! $refill) {
            return response()->json(['error' => 'Refill not found']);
        }

        return response()->json(['status' => $this->mappedRefillStatus($refill)]);
    }

    private function v2ChildPanel(Request $request, User $user): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'domain' => ['required'],
            'child_username' => ['required', 'alpha_num', 'min:5', 'max:12'],
            'child_pass' => ['required', 'min:5'],
            'child_pass2' => ['required', 'same:child_pass'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'result' => false,
                'type' => 'form-validation',
                'msg' => $validator->errors()->toArray(),
            ]);
        }

        $domain = strtolower(strip_tags((string) $request->input('domain')));
        $price = 250000;
        $beginningBalance = (float) $user->balance;
        $lastBalance = $beginningBalance - $price;
        $now = now()->format('Y-m-d H:i:s');

        $saved = DB::transaction(function () use ($request, $user, $domain, $price, $beginningBalance, $lastBalance, $now) {
            Child::query()->insert([
                'domain' => $domain,
                'child_username' => strtolower(strip_tags((string) $request->input('child_username'))),
                'child_pass' => password_hash((string) $request->input('child_pass'), PASSWORD_DEFAULT),
                'user_id' => $user->id,
                'created_at' => $now,
            ]);

            $user->balance = $lastBalance;
            $user->save();

            LogBalanceUsage::query()->insert([
                'user_id' => $user->id,
                'type' => 'minus',
                'category' => 'place order',
                'amount' => $price,
                'beginning_balance' => $beginningBalance,
                'last_balance' => $lastBalance,
                'description' => 'Membuat pesanan Child Panel #'.$domain,
                'created_at' => $now,
            ]);

            return true;
        });

        if (! $saved) {
            return response()->json([
                'result' => false,
                'type' => 'alert',
                'msg' => 'Gagal menyimpan data, silakan coba lagi.',
            ]);
        }

        return response()->json([
            'result' => true,
            'type' => 'success',
            'msg' => 'Child panel berhasil dibuat. Tunggu Update Nameserver dari admin max 1x24 Jam',
        ]);
    }

    private function ownedOrder(User $user, int $orderId): ?OrderList
    {
        return OrderList::query()
            ->where('user_id', $user->id)
            ->where('id', $orderId)
            ->first();
    }

    private function ownedRefill(User $user, int $refillId): ?RefillList
    {
        return RefillList::query()
            ->where('user_id', $user->id)
            ->where('id', $refillId)
            ->first();
    }

    /**
     * @return array{charge: int|float, start_count: mixed, status: string, remains: mixed, currency: string}
     */
    private function orderStatusPayload(OrderList $order): array
    {
        $status = strtolower((string) $order->status);

        return [
            'charge' => $this->numericAmount($order->price),
            'start_count' => $order->start_count,
            'status' => $status === 'success' ? 'Completed' : $status,
            'remains' => $order->remains,
            'currency' => 'IDR',
        ];
    }

    private function mappedRefillStatus(RefillList $refill): string
    {
        return match ((string) $refill->status) {
            'Error' => 'Rejected',
            'Success' => 'Completed',
            default => (string) $refill->status,
        };
    }

    private function nullableStripTags(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }

        $cleaned = trim(strip_tags((string) $value));

        return $cleaned === '' ? null : $cleaned;
    }

    /**
     * CI mengembalikan nilai DB mentah; di sini dinormalisasi menjadi
     * int bila bulat agar JSON tidak berisi "123.0".
     */
    private function numericAmount(mixed $value): int|float
    {
        $amount = (float) $value;

        return $amount == floor($amount) ? (int) $amount : $amount;
    }
}
