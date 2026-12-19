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
 * Penerima callback gateway pembayaran — port dari CI:
 *  - tripay()           <- application/controllers/Callback.php::tripay()
 *  - gopay()            <- application/controllers/Callback.php::gopay()
 *  - paydisiniCallback()<- application/controllers/Paydisini.php::callback()
 *  - notifPaydisini()   <- application/controllers/Notif.php::paydisini()
 *  - notifFlazpay()     <- application/controllers/Notif.php::flazpay()
 *
 * Route FROZEN dipasang mandor (POST /callback/tripay, /callback/gopay,
 * /paydisini/callback, /notif/paydisini, /notif/flazpay); controller ini
 * hanya menerima Illuminate\Http\Request sesuai kontrak tersebut.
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
            $merchantRef = $data['merchant_ref'] ?? ($data['data']['merchant_ref'] ?? null);
            $status = $data['status'] ?? ($data['data']['status'] ?? null);

            if (is_scalar($merchantRef) && (string) $merchantRef !== '') {
                $merchantRef = (string) $merchantRef;

                if ($status === 'PAID') {
                    // Utama: kolom reference. Fallback (bila tidak ketemu /
                    // tidak terselesaikan): JSON payment_gateway_response
                    // $.data.merchant_ref ala CI — lewat
                    // DepositCompletionService::completeByMerchantRefJson().
                    if (! $this->completion()->completeByReference($merchantRef, 'tripay', $rawBody)) {
                        $this->completion()->completeByMerchantRefJson($merchantRef, 'tripay', $rawBody);
                    }
                } elseif ($status === 'EXPIRED' || $status === 'FAILED') {
                    if (! $this->completion()->cancelByReference($merchantRef, 'tripay', $rawBody)) {
                        $this->completion()->cancelByMerchantRefJson($merchantRef, 'tripay', $rawBody);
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

        if ($expectedAmount !== null && $expectedAmount <= 0) {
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
     * Paydisini::callback() CI.
     *
     * DEViasi yang disengaja (keputusan mandor): secret callback tidak
     * disalin dari segmen literal hardcoded CI, melainkan dibaca dari
     * config('flazpedia.paydisini_callback_secret') dengan fallback
     * website_config('paydisini_api_key'). Pemeriksaan key/IP hardcoded
     * CI tidak direplikasi; yang divalidasi adalah signature md5.
     *
     * Respons: signature salah -> {"success":false}; Success/Canceled
     * hanya true bila transisi dari Pending benar-benar terjadi.
     * (CI pada cancel sukses mencetak null karena $result tidak terisi —
     * di sini dikembalikan {"success":true} secara eksplisit.)
     */
    public function paydisiniCallback(Request $request): JsonResponse
    {
        return $this->handlePaydisini($request, false);
    }

    /**
     * Notif::paydisini() CI: pada branch Success/Canceled yang lolos
     * signature, CI selalu berakhir {"success":true} (hasil akhir
     * ditimpa true di kedua branch itu) — dipertahankan di sini.
     * Tanpa notifikasi eksternal (tidak direplikasi).
     */
    public function notifPaydisini(Request $request): JsonResponse
    {
        return $this->handlePaydisini($request, true);
    }

    /**
     * Notif::flazpay() CI.
     *
     * Rumus signature CI (tanpa nilai): md5( flazpay_merchant_id .
     * flazpay_client_id . flazpay_client_secret . unique_code .
     * 'CallbackStatus' ), ketiga komponen pertama dari website_config.
     * Status Pending hanya menyimpan callback tanpa kredit; Success
     * mengkredit tepat sekali; Canceled membatalkan dari Pending.
     */
    public function notifFlazpay(Request $request): JsonResponse
    {
        $rawBody = $this->rawBody($request);
        $payload = $this->payloadFromRequest($request, $rawBody);

        $uniqueCode = $payload['unique_code'] ?? null;
        $status = $payload['status'] ?? null;
        $signature = $payload['signature'] ?? null;

        if (! is_scalar($uniqueCode) || (string) $uniqueCode === ''
            || ! is_scalar($status) || (string) $status === ''
            || ! is_scalar($signature) || (string) $signature === '') {
            return response()->json(['success' => false, 'message' => 'Bad payload'], 200);
        }

        $uniqueCode = (string) $uniqueCode;
        $status = (string) $status;
        $signature = (string) $signature;

        $merchantId = $this->websiteConfig('flazpay_merchant_id');
        $clientId = $this->websiteConfig('flazpay_client_id');
        $clientSecret = $this->websiteConfig('flazpay_client_secret');

        // Nilai website_config kosong/hilang diperlakukan sebagai
        // signature gagal (bukan exception 500).
        if ($merchantId === null || $merchantId === ''
            || $clientId === null || $clientId === ''
            || $clientSecret === null || $clientSecret === '') {
            return response()->json(['success' => false, 'message' => 'Invalid signature'], 200);
        }

        $expectedSign = md5($merchantId.$clientId.$clientSecret.$uniqueCode.'CallbackStatus');

        if (! hash_equals($expectedSign, $signature)) {
            return response()->json(['success' => false, 'message' => 'Invalid signature'], 200);
        }

        // CI FlazPay mencari deposit dari reference saja; status final
        // dibalas idempotent tanpa memproses ulang.
        $deposit = Deposit::query()->where('reference', $uniqueCode)->first();

        if (! $deposit) {
            return response()->json(['success' => false, 'message' => 'Deposit not found'], 200);
        }

        if (in_array($deposit->status, ['Success', 'Canceled'], true)) {
            return response()->json(['success' => true, 'message' => 'Already finalized'], 200);
        }

        $rawToStore = $rawBody !== '' ? $rawBody : json_encode($payload);

        if ($status === 'Pending') {
            $this->completion()->recordPendingCallback($uniqueCode, 'flazpay', $rawToStore)
                || $this->completion()->recordPendingCallback($uniqueCode, '', $rawToStore);

            return response()->json(['success' => true, 'message' => 'Deposit set to Pending'], 200);
        }

        if ($status === 'Success') {
            $completed = $this->completion()->completeByReference($uniqueCode, 'flazpay', $rawToStore)
                || $this->completion()->completeByReference($uniqueCode, '', $rawToStore);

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

        if ($status === 'Canceled') {
            $canceled = $this->completion()->cancelByReference($uniqueCode, 'flazpay', $rawToStore)
                || $this->completion()->cancelByReference($uniqueCode, '', $rawToStore);

            if ($canceled) {
                return response()->json(['success' => true, 'message' => 'Deposit canceled'], 200);
            }

            return response()->json(['success' => true, 'message' => 'Already finalized'], 200);
        }

        return response()->json(['success' => false, 'message' => 'Unknown status'], 200);
    }

    // ------------------------------------------------------------------
    // Internal
    // ------------------------------------------------------------------

    private function handlePaydisini(Request $request, bool $isNotif): JsonResponse
    {
        $rawBody = $this->rawBody($request);
        $payload = $this->payloadFromRequest($request, $rawBody);

        $uniqueCode = $payload['unique_code'] ?? null;
        $status = $payload['status'] ?? null;
        $signature = $payload['signature'] ?? null;

        $uniqueCode = is_scalar($uniqueCode) ? (string) $uniqueCode : '';
        $status = is_scalar($status) ? (string) $status : '';
        $signature = is_scalar($signature) ? (string) $signature : '';

        $secret = config('flazpedia.paydisini_callback_secret');

        if ($secret === null || $secret === '') {
            $secret = $this->websiteConfig('paydisini_api_key');
        }

        // Secret kosong/hilang diperlakukan sebagai signature gagal.
        if ($secret === null || (string) $secret === ''
            || ! hash_equals(md5((string) $secret.$uniqueCode.'CallbackStatus'), $signature)) {
            return response()->json(['success' => false], 200);
        }

        $rawToStore = $rawBody !== '' ? $rawBody : json_encode($payload);

        if ($status === 'Success') {
            $completed = $this->completePaydisiniByReference($uniqueCode, $rawToStore);

            // Notif CI selalu true di branch ini; callback CI hanya true
            // bila deposit Pending benar-benar diselesaikan.
            return response()->json(['success' => $isNotif ? true : $completed], 200);
        }

        if ($status === 'Canceled') {
            $canceled = $this->cancelPaydisiniByReference($uniqueCode, $rawToStore);

            return response()->json(['success' => $isNotif ? true : $canceled], 200);
        }

        return response()->json(['success' => false], 200);
    }

    /**
     * CI Paydisini mencari dari reference saja, tanpa filter gateway.
     * Dicoba dulu dengan gateway 'paydisini' (sesuai brief), lalu fallback
     * reference-only ('') ala CI bila barisnya tidak cocok gateway itu.
     */
    private function completePaydisiniByReference(string $uniqueCode, ?string $rawCallback): bool
    {
        return $this->completion()->completeByReference($uniqueCode, 'paydisini', $rawCallback)
            || $this->completion()->completeByReference($uniqueCode, '', $rawCallback);
    }

    private function cancelPaydisiniByReference(string $uniqueCode, ?string $rawCallback): bool
    {
        return $this->completion()->cancelByReference($uniqueCode, 'paydisini', $rawCallback)
            || $this->completion()->cancelByReference($uniqueCode, '', $rawCallback);
    }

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
     * Payload JSON dari body mentah, digabung parameter request
     * (form/query) — meniru CI yang membaca JSON lalu menimpanya dengan
     * $_POST untuk FlazPay, dan $_REQUEST sebagai fallback GoPay.
     *
     * @return array<string, mixed>
     */
    private function payloadFromRequest(Request $request, string $rawBody): array
    {
        $payload = [];

        if ($rawBody !== '') {
            $decoded = json_decode($rawBody, true);

            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $all = $request->all();

        if (is_array($all)) {
            $payload = array_merge($payload, $all);
        }

        return $payload;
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
