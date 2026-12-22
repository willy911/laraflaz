<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Models\RefillList;
use App\Models\User;
use App\Services\Deposit\DepositCreationException;
use App\Services\Deposit\DepositCreationService;
use App\Services\Legacy\LegacyOrderActionException;
use App\Services\Legacy\OrderActionService;
use App\Services\Order\OrderPlacementException;
use App\Services\Order\OrderPlacementService;
use App\Support\LegacyCrypto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * API publik legacy CI — endpoint TULIS:
 * order, cancel, refill, status_refill, deposit, deposit_methods,
 * deposit_status (application/controllers/Api.php).
 *
 * Semua balasan JSON {status, data} dengan HTTP 200, termasuk
 * permintaan non-POST ('Permintaan salah'), persis kebiasaan CI.
 *
 * Auth:
 *  - order/cancel/refill/status_refill: secret_key (LegacyCrypto = id
 *    user berstatus 1) + api_key harus cocok.
 *  - deposit*: verify_deposit_api_user CI, yaitu pasangan
 *    secret_key + api_key ATAU `key` berisi api_key langsung.
 */
class LegacyApiWriteController extends Controller
{
    private ?string $authError = null;

    public function __construct(
        private OrderPlacementService $orderPlacementService,
        private OrderActionService $orderActionService,
        private DepositCreationService $depositCreationService
    ) {
    }

    public function order(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->respond(false, 'Permintaan salah');
        }

        $validator = Validator::make($request->all(), [
            'secret_key' => ['required'],
            'api_key' => ['required'],
            'service' => ['required', 'numeric'],
            'target' => ['required'],
            'quantity' => ['nullable', 'numeric'],
        ]);

        if ($validator->fails()) {
            return $this->respond(false, 'Permintaan tidak sesuai');
        }

        $user = $this->authenticate($request);
        if (! $user) {
            return $this->respond(false, $this->authError ?? 'Secret key salah');
        }

        $data = [
            'service_id' => $request->input('service'),
            'target' => strip_tags((string) $request->input('target')),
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

        $idempotencyKey = $request->input('idempotency_key');
        if (! is_scalar($idempotencyKey) || trim((string) $idempotencyKey) === '') {
            $idempotencyKey = $request->header('Idempotency-Key');
        }
        if (is_scalar($idempotencyKey) && trim((string) $idempotencyKey) !== '') {
            $data['idempotency_key'] = (string) $idempotencyKey;
        }

        $beginningBalance = (float) $user->balance;

        try {
            $order = $this->orderPlacementService->place($user, $data, 'api');
        } catch (OrderPlacementException $e) {
            // CI kadang mengakhiri pesan dengan titik; dibuang agar rapi.
            return $this->respond(false, rtrim($e->getMessage(), '.'));
        }

        $user->refresh();

        return $this->respond(true, [
            'id' => (int) $order->id,
            'price' => $order->price,
            'beginning_balance' => $beginningBalance,
            // Alias ejaan brief; kunci CI yang dipakai klien lama adalah beginning_balance.
            'beginging_balance' => $beginningBalance,
            'last_balance' => (float) $user->balance,
        ]);
    }

    public function cancel(Request $request): JsonResponse
    {
        return $this->orderAction($request, 'cancel');
    }

    public function refill(Request $request): JsonResponse
    {
        return $this->orderAction($request, 'refill');
    }

    public function status_refill(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->respond(false, 'Permintaan salah');
        }

        $validator = Validator::make($request->all(), [
            'secret_key' => ['required'],
            'api_key' => ['required'],
            'id' => ['required', 'numeric'],
        ]);

        if ($validator->fails()) {
            return $this->respond(false, 'Permintaan tidak sesuai');
        }

        $user = $this->authenticate($request, 'SECRET KEY salah', 'API KEY salah');
        if (! $user) {
            return $this->respond(false, $this->authError ?? 'SECRET KEY salah');
        }

        $refill = RefillList::query()
            ->where('user_id', $user->id)
            ->where('id', $request->input('id'))
            ->first();

        if (! $refill) {
            return $this->respond(false, 'Refill tidak ditemukan');
        }

        return $this->respond(true, [
            'status' => $refill->status,
        ]);
    }

    public function deposit(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->respond(false, 'Permintaan salah');
        }

        $user = $this->authenticateDeposit($request);
        if (! $user) {
            return $this->respond(false, 'Secret key atau API Key salah');
        }

        $validator = Validator::make($request->all(), [
            'method' => ['required', 'numeric'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'phone_number' => ['nullable', 'numeric'],
        ], [
            'amount.gt' => 'Jumlah deposit harus lebih dari 0',
        ]);

        if ($validator->fails()) {
            $errors = $validator->errors();
            $message = 'Permintaan tidak sesuai';
            $first = $errors->first();
            if (is_string($first) && $first !== '') {
                $message = $first;
            }

            return $this->respond(false, $message);
        }

        $phoneNumber = $request->filled('phone_number') ? $request->input('phone_number') : null;

        try {
            $result = $this->depositCreationService->create($user, [
                'method_id' => $request->input('method'),
                'amount' => $request->input('amount'),
                'phone_number' => $phoneNumber,
            ]);
        } catch (DepositCreationException $e) {
            return $this->respond(false, $e->getMessage());
        }

        $deposit = $result['deposit'];
        $method = DepositMethod::query()->find($deposit->deposit_method_id);

        $data = [
            'id' => (int) $deposit->id,
            'deposit_method_id' => (string) $deposit->deposit_method_id,
            'method' => $method?->name,
            'amount' => $this->numericAmount($deposit->amount),
            'balance' => (int) ceil((float) $deposit->balance),
            'status' => (string) $deposit->status,
            'reference' => ! empty($deposit->reference) ? (string) $deposit->reference : null,
        ];

        $isQris = strtolower(trim((string) ($method?->category ?? ''))) === 'qris';
        $redirectUrl = $result['redirect_url'] ?? null;
        $qrcodeUrl = $result['qrcode_url'] ?? null;

        if ($isQris) {
            $data['qrcode_url'] = ($qrcodeUrl !== null && $qrcodeUrl !== '') ? $qrcodeUrl : null;
        } else {
            $data['redirect_url'] = ($redirectUrl !== null && $redirectUrl !== '') ? $redirectUrl : null;
        }

        $data['invoice_url'] = url('/deposit/invoice/' . $deposit->id);
        $data['destination'] = $method?->description;
        $data['created_at'] = $deposit->created_at;

        return $this->respond(true, $data);
    }

    public function deposit_methods(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->respond(false, 'Permintaan salah');
        }

        $user = $this->authenticateDeposit($request);
        if (! $user) {
            return $this->respond(false, 'Secret key atau API Key salah');
        }

        $methods = DepositMethod::query()
            ->where('status', 1)
            ->orderBy('id', 'asc')
            ->get()
            ->filter(function (DepositMethod $method) {
                return strtolower(trim((string) ($method->type ?? ''))) !== 'direct';
            })
            ->map(function (DepositMethod $method) {
                return [
                    'id' => (int) $method->id,
                    'name' => $method->name,
                    'category' => $method->category,
                    'description' => $method->description,
                    'min_deposit' => (float) $method->min_deposit,
                ];
            })
            ->values()
            ->all();

        return $this->respond(true, $methods);
    }

    public function deposit_status(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->respond(false, 'Permintaan salah');
        }

        $user = $this->authenticateDeposit($request);
        if (! $user) {
            return $this->respond(false, 'Secret key atau API Key salah');
        }

        // CI menerima id | deposit_id | deposit (dalam urutan prioritas itu).
        $param = 'id';
        if ($request->filled('id')) {
            $param = 'id';
        } elseif ($request->filled('deposit_id')) {
            $param = 'deposit_id';
        } elseif ($request->filled('deposit')) {
            $param = 'deposit';
        }

        $validator = Validator::make($request->all(), [
            $param => ['required', 'numeric'],
        ]);

        if ($validator->fails()) {
            $errors = $validator->errors();
            $message = 'Permintaan tidak sesuai';
            $first = $errors->first();
            if (is_string($first) && $first !== '') {
                $message = $first;
            }

            return $this->respond(false, $message);
        }

        $deposit = Deposit::query()
            ->where('user_id', $user->id)
            ->where('id', $request->input($param))
            ->first();

        if (! $deposit) {
            return $this->respond(false, 'Deposit tidak ditemukan');
        }

        $method = DepositMethod::query()->find($deposit->deposit_method_id);

        return $this->respond(true, [
            'id' => (string) $deposit->id,
            'method' => $method?->name,
            'amount' => (string) $deposit->amount,
            'balance' => (string) $deposit->balance,
            'status' => $deposit->status,
            'reference' => ! empty($deposit->reference) ? (string) $deposit->reference : null,
            'created_at' => $deposit->created_at,
            'updated_at' => $deposit->updated_at,
        ]);
    }

    private function orderAction(Request $request, string $action): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->respond(false, 'Permintaan salah');
        }

        $validator = Validator::make($request->all(), [
            'secret_key' => ['required'],
            'api_key' => ['required'],
            'id' => ['required', 'numeric'],
        ]);

        if ($validator->fails()) {
            return $this->respond(false, 'Permintaan tidak sesuai');
        }

        $user = $this->authenticate($request);
        if (! $user) {
            return $this->respond(false, $this->authError ?? 'Secret key salah');
        }

        $service = $this->orderActionService;

        try {
            $data = $action === 'cancel'
                ? $service->requestCancel($user, (int) $request->input('id'))
                : $service->requestRefill($user, (int) $request->input('id'));
        } catch (LegacyOrderActionException $e) {
            return $this->respond(false, $e->getMessage());
        }

        return $this->respond(true, $data);
    }

    /**
     * Auth API lama: secret_key terenkripsi LegacyCrypto berisi id user
     * (status = 1) + api_key harus cocok.
     */
    private function authenticate(Request $request, string $secretMessage = 'Secret key salah', string $apiKeyMessage = 'Api key salah'): ?User
    {
        $this->authError = null;

        $userId = LegacyCrypto::decrypt((string) $request->input('secret_key'));
        if ($userId === null || $userId === '' || ! ctype_digit($userId)) {
            $this->authError = $secretMessage;

            return null;
        }

        $user = User::query()
            ->where('id', $userId)
            ->where('status', 1)
            ->first();

        if (! $user) {
            $this->authError = $secretMessage;

            return null;
        }

        $expectedApiKey = (string) $user->api_key;
        $providedApiKey = (string) $request->input('api_key');
        if ($expectedApiKey === '' || ! hash_equals($expectedApiKey, $providedApiKey)) {
            $this->authError = $apiKeyMessage;

            return null;
        }

        return $user;
    }

    /**
     * verify_deposit_api_user CI: secret_key + api_key, atau `key`
     * berisi api_key langsung.
     */
    private function authenticateDeposit(Request $request): ?User
    {
        if ($request->filled('secret_key') && $request->filled('api_key')) {
            return $this->authenticate($request);
        }

        if ($request->filled('key')) {
            $apiKey = (string) $request->input('key');

            $user = User::query()
                ->where('api_key', $apiKey)
                ->where('status', 1)
                ->first();

            if (! $user) {
                return null;
            }

            if (! hash_equals((string) $user->api_key, $apiKey)) {
                return null;
            }

            return $user;
        }

        return null;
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
     * Amount CI dikirim sebagai $amount + 0 (int bila bulat).
     */
    private function numericAmount(mixed $value): int|float
    {
        $amount = (float) $value;

        return $amount == floor($amount) ? (int) $amount : $amount;
    }

    private function respond(bool $status, mixed $data): JsonResponse
    {
        return response()->json([
            'status' => $status,
            'data' => $data,
        ]);
    }
}
