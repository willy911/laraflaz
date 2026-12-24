<?php

namespace App\Http\Controllers\Callback;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Services\Payment\DepositCompletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Penerima callback gateway pembayaran — Tripay, GoPay, FlazPay:
 *  - tripay()           <- application/controllers/Callback.php::tripay()
 *  - gopay()            <- application/controllers/Callback.php::gopay()
 *  - notifFlazpay()     <- application/controllers/Notif.php::flazpay()
 *
 * Route FROZEN dipasang mandor (POST /callback/tripay, /callback/gopay,
 * /notif/flazpay); controller ini hanya menerima Illuminate\Http\Request
 * sesuai kontrak tersebut.
 *
 * TIDAK ada panggilan notifikasi/gateway eksternal di sini (CI mengirim
 * notifikasi sesudah sukses — sengaja tidak direplikasi, lihat laporan).
 *
 * Semua kunci gateway dibaca runtime dari tabel website_config via DB.
 * Tidak ada nilai secret yang ditulis di kode ini.
 */
class GatewayCallbackController extends Controller
{
    /**
     * Cache website_config per instance controller (= per request pada
     * pemakaian route normal).
     *
     * @var array<string, string|null>
     */
    private array $websiteConfigCache = [];

    private ?DepositCompletionService $completionService = null;

    public function __construct(?DepositCompletionService $completionService = null)
    {
        $this->completionService = $completionService;
    }

    /**
     * Tripay: signature HMAC-SHA256 atas body mentah dengan tripay_private_key.
     * Gagal signature/event dibalas teks HTTP 200 persis CI `die(...)`;
     * selain itu selalu diakhiri teks 'true'.
     */
    public function tripay(Request $request): Response
    {
        $rawBody = $this->rawBody($request);

        $privateKey = $this->websiteConfig('tripay_private_key');
        $providedSignature = (string) $request->header('X-Callback-Signature', '');

        if ($privateKey === null || $privateKey === ''
            || ! hash_equals(hash_hmac('sha256', $rawBody, $privateKey), $providedSignature)) {
            return response('Invalid signature', 200);
        }

        if ((string) $request->header('X-Callback-Event', '') !== 'payment_status') {
            return response('Invalid callback event, no action was taken', 200);
        }

        $data = json_decode($rawBody, true);

        if (is_array($data)) {
            // CI membaca top-level; bentuk nested 'data' hanya dipakai
            // sebagai fallback bila top-level tidak ada.
            $nested = is_array($data['data'] ?? null) ? $data['data'] : [];
            $merchantRef = $data['merchant_ref'] ?? ($nested['merchant_ref'] ?? null);
            $status = $data['status'] ?? ($nested['status'] ?? null);
            $amountRaw = $data['amount'] ?? ($nested['amount'] ?? null);

            if (is_scalar($merchantRef) && (string) $merchantRef !== '') {
                $merchantRef = (string) $merchantRef;

                if ($status === 'PAID' || $status === 'EXPIRED' || $status === 'FAILED') {
                    // Nominal wajib valid > 0; bila hilang/invalid/mismatch
                    // deposit tidak disentuh (tetap balas 'true' ala Tripay).
                    $expectedAmount = null;

                    if (is_scalar($amountRaw) && ! is_bool($amountRaw)) {
                        $trimmedAmount = trim((string) $amountRaw);

                        if ($trimmedAmount !== '' && is_numeric($trimmedAmount)) {
                            $candidate = (float) $trimmedAmount;

                            if ($candidate > 0) {
                                $expectedAmount = $candidate;
                            }
                        }
                    }

                    if ($expectedAmount !== null) {
                        if ($status === 'PAID') {
                            // Utama: kolom reference. Fallback (bila tidak ketemu /
                            // tidak terselesaikan): JSON payment_gateway_response
                            // $.data.merchant_ref ala CI — lewat
                            // DepositCompletionService::completeByMerchantRefJson().
                            if (! $this->completion()->completeByReference($merchantRef, 'tripay', $rawBody, $expectedAmount)) {
                                $this->completion()->completeByMerchantRefJson($merchantRef, 'tripay', $rawBody, $expectedAmount);
                            }
                        } else {
                            if (! $this->completion()->cancelByReference($merchantRef, 'tripay', $rawBody, $expectedAmount)) {
                                $this->completion()->cancelByMerchantRefJson($merchantRef, 'tripay', $rawBody, $expectedAmount);
                            }
                        }
                    }
                }
            }
        }

        return response('true', 200);
    }

    /**
     * GoPay via server.js — callback wajib membawa signature HMAC-SHA256
     * atas body mentah. Secret hanya dibaca dari website_config key
     * 'gopay_callback_secret' (kosong/tidak ada = fail-closed 401 tanpa
     * menyentuh DB). Payload hanya diambil dari body mentah yang
     * ditandatangani (bukan query/parameter request), lalu deposit dicari
     * berdasarkan identifier unik (reference/order_id/merchant_ref) dengan
     * filter payment_gateway 'gopay' — tidak pernah lookup hanya dari amount.
     * Nominal WAJIB ada (amount atau amount_formatted, > 0) dan cocok dengan
     * deposit.amount; tanpa nominal ditolak 400 sebelum menyentuh DB.
     * Tanpa notifikasi eksternal (CI mengirimnya sesudah sukses).
     */
    public function gopay(Request $request): JsonResponse
    {
        $rawBody = $this->rawBody($request);

        $secret = $this->websiteConfig('gopay_callback_secret');

        if ($secret === null || (string) $secret === '') {
            return $this->gopayInvalidSignature();
        }

        $providedSignature = $this->gopaySignatureHeader($request);

        if ($providedSignature === null) {
            return $this->gopayInvalidSignature();
        }

        $providedSignature = trim($providedSignature);

        if (stripos($providedSignature, 'sha256=') === 0) {
            $providedSignature = trim(substr($providedSignature, 7));
        }

        $expectedSignature = hash_hmac('sha256', $rawBody, (string) $secret);

        if (! hash_equals($expectedSignature, strtolower($providedSignature))) {
            return $this->gopayInvalidSignature();
        }

        $payload = $this->gopayPayload($rawBody);

        if ($payload === []) {
            return response()->json(['status' => 'error', 'message' => 'invalid payload'], 400);
        }

        $identifiers = [];

        foreach (['reference', 'order_id', 'merchant_ref'] as $field) {
            $value = $payload[$field] ?? null;

            if (is_scalar($value) && ! is_bool($value)) {
                $trimmed = trim((string) $value);

                if ($trimmed !== '') {
                    $identifiers[] = $trimmed;
                }
            }
        }

        $identifiers = array_values(array_unique($identifiers));

        if ($identifiers === []) {
            return response()->json(['status' => 'error', 'message' => 'reference missing'], 400);
        }

        $expectedAmount = null;
        $amountRaw = $payload['amount'] ?? null;
        $amountFormatted = $payload['amount_formatted'] ?? ($payload['amount_formated'] ?? null);

        if ($amountRaw !== null) {
            if (! is_scalar($amountRaw) || is_bool($amountRaw)
                || ! is_numeric(trim((string) $amountRaw))) {
                return response()->json(['status' => 'error', 'message' => 'invalid amount'], 400);
            }

            $expectedAmount = (float) trim((string) $amountRaw);
        } elseif ($amountFormatted !== null) {
            if (! is_scalar($amountFormatted) || is_bool($amountFormatted)) {
                return response()->json(['status' => 'error', 'message' => 'invalid amount'], 400);
            }

            // Normalisasi formatted string: digit saja (ala CI).
            $digits = preg_replace('/[^0-9]/', '', (string) $amountFormatted);

            if (! is_string($digits) || $digits === '') {
                return response()->json(['status' => 'error', 'message' => 'invalid amount'], 400);
            }

            $expectedAmount = (float) $digits;
        }

        // GoPay wajib membawa nominal: null / <= 0 ditolak 400 sebelum
        // menyentuh deposit (kontrak service menolak expectedAmount null).
        if ($expectedAmount === null || $expectedAmount <= 0) {
            return response()->json(['status' => 'error', 'message' => 'invalid amount'], 400);
        }

        $deposit = $this->completion()->completePendingGopayByReferences(
            $identifiers,
            $expectedAmount,
            $rawBody !== '' ? $rawBody : json_encode($payload)
        );

        if (! $deposit) {
            return response()->json(['status' => 'error', 'message' => 'Deposit not found'], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Deposit with amount Rp '.$this->formatAmount((float) $deposit->amount).' is successful',
            'order_id' => $payload['order_id'] ?? ($payload['merchant_ref'] ?? null),
            'reference' => $payload['reference'] ?? null,
        ], 200);
    }

    /**
     * Notif::flazpay() CI — kontrak callback FlazPay legacy (nyata).
     *
     * Payload (mid, client_id, client_secret opsional, pay_id opsional,
     * unique_code, status, amount/amount_formatted opsional, signature)
     * hanya dari raw body (JSON / form-urlencoded); query diabaikan.
     * Signature memakai formula legacy:
     *  - md5(mid . client_id . client_secret . unique_code . 'CallbackStatus')
     *    (constant-time, case-insensitive). Secret selalu dari website_config;
     *    client_secret payload tidak pernah dipakai menghitung signature.
     *
     * Keterbatasan yang disadari: signature legacy TIDAK mengikat status
     * maupun amount, sehingga untuk unique_code yang sama signature berlaku
     * untuk status/amount apa pun. Mitigasi yang tersisa: kredensial dari
     * website_config (kosong/hilang = fail-closed), mid/client_id wajib cocok
     * config, client_secret payload non-kosong wajib cocok config, signature
     * constant-time, status hanya Pending/Success/Canceled (kontrak legacy
     * FlazPay) beserta alias lama paid/failed/expired/canceled/cancelled
     * (case-insensitive; selain itu Unknown status), amount bila dikirim
     * wajib valid dan harus sama dengan deposit.amount (Amount mismatch),
     * deposit hanya payment_gateway 'flazpay' dengan reference unique_code,
     * idempotensi Success/Canceled, dan client_secret diredaksi dari
     * payment_gateway_callback/response.
     *
     * Status case-insensitive: paid/success -> Success (kredit sekali);
     * failed/expired/canceled/cancelled -> Canceled; pending -> deposit
     * non-final di-set tetap Pending + updated_at (tanpa kredit/log saldo).
     * Amount opsional: bila tidak dikirim, complete/cancel memakai fallback
     * (float) deposit.amount. client_secret tidak pernah disimpan/dilog.
     */
    public function notifFlazpay(Request $request): JsonResponse
    {
        $rawBody = $this->rawBody($request);
        $payload = $this->payloadFromRawBody($rawBody);

        $required = [];

        foreach (['mid', 'client_id', 'unique_code', 'status'] as $field) {
            $value = $payload[$field] ?? null;

            if (! is_scalar($value) || is_bool($value)) {
                return response()->json(['success' => false, 'message' => 'Bad payload'], 200);
            }

            $value = trim((string) $value);

            if ($value === '') {
                return response()->json(['success' => false, 'message' => 'Bad payload'], 200);
            }

            $required[$field] = $value;
        }

        $signature = $this->callbackSignature($request, $payload);

        if ($signature === '') {
            return response()->json(['success' => false, 'message' => 'Invalid signature'], 200);
        }

        $payloadClientSecret = $payload['client_secret'] ?? null;

        if ($payloadClientSecret !== null
            && (! is_scalar($payloadClientSecret) || is_bool($payloadClientSecret))) {
            return response()->json(['success' => false, 'message' => 'Bad payload'], 200);
        }

        $merchantId = $this->websiteConfig('flazpay_merchant_id');
        $clientId = $this->websiteConfig('flazpay_client_id');
        $clientSecret = $this->websiteConfig('flazpay_client_secret');

        // Kredensial website_config kosong/hilang diperlakukan sebagai
        // signature gagal (bukan exception 500) — fail-closed.
        if ($merchantId === null || trim($merchantId) === ''
            || $clientId === null || trim($clientId) === ''
            || $clientSecret === null || trim($clientSecret) === '') {
            return response()->json(['success' => false, 'message' => 'Invalid signature'], 200);
        }

        if (! hash_equals(trim($merchantId), $required['mid'])
            || ! hash_equals(trim($clientId), $required['client_id'])) {
            return response()->json(['success' => false, 'message' => 'Invalid signature'], 200);
        }

        // client_secret payload tidak dipakai menghitung signature; bila
        // dikirim non-kosong tetap harus cocok dengan config.
        if ($payloadClientSecret !== null) {
            $providedClientSecret = trim((string) $payloadClientSecret);

            if ($providedClientSecret !== ''
                && ! hash_equals(trim($clientSecret), $providedClientSecret)) {
                return response()->json(['success' => false, 'message' => 'Invalid signature'], 200);
            }
        }

        $uniqueCode = $required['unique_code'];

        // Kontrak legacy FlazPay: signature TIDAK mengikat status/amount.
        // Formula: md5(mid . client_id . client_secret . unique_code .
        // 'CallbackStatus'); secret selalu dari website_config.
        $expectedSignature = md5(
            $merchantId.$clientId.$clientSecret.$uniqueCode.'CallbackStatus'
        );

        if (! hash_equals(strtolower($expectedSignature), strtolower(trim($signature)))) {
            return response()->json(['success' => false, 'message' => 'Invalid signature'], 200);
        }

        $action = match (strtolower(trim($required['status']))) {
            'paid', 'success' => 'success',
            'failed', 'expired', 'canceled', 'cancelled' => 'cancel',
            'pending' => 'pending',
            default => null,
        };

        if ($action === null) {
            return response()->json(['success' => false, 'message' => 'Unknown status'], 200);
        }

        // Amount opsional pada payload nyata FlazPay; bila dikirim wajib
        // valid dan direkonsiliasi ke deposit.amount di bawah.
        $hasAmount = (array_key_exists('amount', $payload) && $payload['amount'] !== null)
            || (array_key_exists('amount_formatted', $payload) && $payload['amount_formatted'] !== null)
            || (array_key_exists('amount_formated', $payload) && $payload['amount_formated'] !== null);

        $expectedAmount = null;

        if ($hasAmount) {
            [$amountValid, $expectedAmount] = $this->callbackAmount($payload);

            if (! $amountValid || $expectedAmount === null) {
                return response()->json(['success' => false, 'message' => 'Bad payload'], 200);
            }
        }

        // FlazPay hanya boleh menyentuh deposit dengan payment_gateway
        // 'flazpay', tanpa fallback gateway kosong.
        $deposit = Deposit::query()
            ->where('reference', $uniqueCode)
            ->where('payment_gateway', 'flazpay')
            ->first();

        if (! $deposit) {
            return response()->json(['success' => false, 'message' => 'Deposit not found'], 200);
        }

        $gateway = 'flazpay';

        if ($expectedAmount !== null
            && abs((float) $deposit->amount - $expectedAmount) >= 0.00001) {
            return response()->json(['success' => false, 'message' => 'Amount mismatch'], 200);
        }

        // Kontrak service menolak expectedAmount null: cancel tanpa amount
        // di payload memakai amount deposit sebagai fallback.
        $effectiveAmount = $expectedAmount ?? (float) $deposit->amount;

        if (in_array($deposit->status, ['Success', 'Canceled'], true)) {
            return response()->json(['success' => true, 'message' => 'Already finalized'], 200);
        }

        if ($action === 'pending') {
            // Status non-final di-set tetap Pending + updated_at tanpa
            // kredit/log saldo; conditional update menjaga idempotensi bila
            // deposit keburu final oleh callback lain.
            $updated = Deposit::query()
                ->whereKey($deposit->getKey())
                ->whereNotIn('status', ['Success', 'Canceled'])
                ->update([
                    'status' => 'Pending',
                    'updated_at' => now(),
                ]);

            if ($updated === 0) {
                return response()->json(['success' => true, 'message' => 'Already finalized'], 200);
            }

            return response()->json(['success' => true, 'message' => 'Deposit set to Pending'], 200);
        }

        // Jangan pernah menyimpan client_secret (maupun raw body yang
        // memuatnya) ke deposit.payment_gateway_callback.
        $safePayload = $payload;
        unset($safePayload['client_secret'], $safePayload['clientSecret']);
        $rawToStore = json_encode($safePayload);

        if (! is_string($rawToStore)) {
            $rawToStore = '';
        }

        if ($action === 'success') {
            $completed = $this->completion()->completeByReference(
                $uniqueCode,
                $gateway,
                $rawToStore,
                $effectiveAmount
            );

            if ($completed) {
                return response()->json(['success' => true, 'message' => 'Deposit success processed once'], 200);
            }

            $freshStatus = $deposit->fresh()?->status;

            if ($freshStatus === 'Success') {
                return response()->json(['success' => true, 'message' => 'Duplicate success ignored'], 200);
            }

            if ($freshStatus === 'Canceled') {
                return response()->json(['success' => true, 'message' => 'Already finalized'], 200);
            }

            return response()->json(['success' => false, 'message' => 'User or method not found'], 200);
        }

        $canceled = $this->completion()->cancelByReference(
            $uniqueCode,
            $gateway,
            $rawToStore,
            $effectiveAmount
        );

        if ($canceled) {
            return response()->json(['success' => true, 'message' => 'Deposit canceled'], 200);
        }

        $freshStatus = $deposit->fresh()?->status;

        if (in_array($freshStatus, ['Success', 'Canceled'], true)) {
            return response()->json(['success' => true, 'message' => 'Already finalized'], 200);
        }

        return response()->json(['success' => false, 'message' => 'Cancel failed'], 200);
    }

    // ------------------------------------------------------------------
    // Internal
    // ------------------------------------------------------------------

    private function completion(): DepositCompletionService
    {
        if ($this->completionService === null) {
            $this->completionService = app(DepositCompletionService::class);
        }

        return $this->completionService;
    }

    /**
     * website_config via DB dengan cache per instance controller.
     * Nilai null dikembalikan apa adanya (pemanggil memperlakukannya
     * sebagai kegagalan signature, bukan exception).
     */
    private function websiteConfig(string $name): ?string
    {
        if (! array_key_exists($name, $this->websiteConfigCache)) {
            $value = DB::table('website_config')->where('name', $name)->value('value');
            $this->websiteConfigCache[$name] = $value === null ? null : (string) $value;
        }

        return $this->websiteConfigCache[$name];
    }

    private function gopayInvalidSignature(): JsonResponse
    {
        return response()->json(['status' => 'error', 'message' => 'Invalid signature'], 401);
    }

    /**
     * Header signature GoPay yang pertama non-kosong (setelah trim).
     */
    private function gopaySignatureHeader(Request $request): ?string
    {
        foreach (['X-Callback-Signature', 'X-Gopay-Signature', 'X-Signature'] as $header) {
            $value = $request->header($header);

            if (is_string($value)) {
                $value = trim($value);

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * Payload GoPay hanya dari body mentah yang sudah ditandatangani:
     * JSON object/array, atau form-urlencoded via parse_str. Query string
     * dan parameter request lain sengaja tidak dibaca.
     *
     * @return array<string, mixed>
     */
    private function gopayPayload(string $rawBody): array
    {
        if ($rawBody === '') {
            return [];
        }

        $decoded = json_decode($rawBody, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        // JSON valid tapi bukan object/array (skalar/null) bukan payload sah.
        if (json_last_error() === JSON_ERROR_NONE) {
            return [];
        }

        $form = [];
        parse_str($rawBody, $form);

        return is_array($form) ? $form : [];
    }

    private function rawBody(Request $request): string
    {
        $content = $request->getContent();

        return is_string($content) ? $content : '';
    }

    /**
     * Payload callback FlazPay HANYA dari raw body yang ditandatangani:
     * JSON object/array atau form-urlencoded via parse_str. Query string
     * dan parameter request lain sengaja tidak dibaca.
     *
     * @return array<string, mixed>
     */
    private function payloadFromRawBody(string $rawBody): array
    {
        if ($rawBody === '') {
            return [];
        }

        $decoded = json_decode($rawBody, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        // JSON valid tapi bukan object/array (skalar/null) bukan payload sah.
        if (json_last_error() === JSON_ERROR_NONE) {
            return [];
        }

        $form = [];
        parse_str($rawBody, $form);

        return is_array($form) ? $form : [];
    }

    /**
     * Nominal callback: field `amount` (trim sebagai string), fallback
     * `amount_formatted`/`amount_formated` digit-saja ala helper GoPay.
     * Bila dipanggil (amount dikirim), wajib numerik dan > 0.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: bool, 1: ?float, 2: string} [valid, nominal, amountRaw]
     */
    private function callbackAmount(array $payload): array
    {
        $amount = $payload['amount'] ?? null;

        if ($amount !== null) {
            if (! is_scalar($amount) || is_bool($amount)) {
                return [false, null, ''];
            }

            $trimmed = trim((string) $amount);

            if ($trimmed === '' || ! is_numeric($trimmed)) {
                return [false, null, ''];
            }

            $value = (float) $trimmed;

            if ($value <= 0) {
                return [false, null, ''];
            }

            return [true, $value, $trimmed];
        }

        $formatted = $payload['amount_formatted'] ?? ($payload['amount_formated'] ?? null);

        if ($formatted !== null) {
            if (! is_scalar($formatted) || is_bool($formatted)) {
                return [false, null, ''];
            }

            $digits = preg_replace('/[^0-9]/', '', (string) $formatted);

            if (! is_string($digits) || $digits === '') {
                return [false, null, ''];
            }

            $value = (float) $digits;

            if ($value <= 0) {
                return [false, null, ''];
            }

            return [true, $value, $digits];
        }

        return [false, null, ''];
    }

    /**
     * Signature callback dari field payload `signature` atau header
     * X-Callback-Signature / X-Signature.
     *
     * @param  array<string, mixed>  $payload
     */
    private function callbackSignature(Request $request, array $payload): string
    {
        $signature = $payload['signature'] ?? null;

        if (is_scalar($signature) && ! is_bool($signature) && trim((string) $signature) !== '') {
            return trim((string) $signature);
        }

        foreach (['X-Callback-Signature', 'X-Signature'] as $header) {
            $value = $request->header($header);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * Format nominal ala cetakan CI untuk kolom double: 10000.0 -> "10000".
     */
    private function formatAmount(float $amount): string
    {
        $formatted = rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-' ? '0' : $formatted;
    }
}
