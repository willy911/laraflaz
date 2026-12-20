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
     * DEVIASI yang disengaja (keputusan mandor): secret callback dibaca
     * dari config('flazpedia.paydisini_callback_secret') dengan fallback
     * website_config('paydisini_api_key'). Signature wajib HMAC-SHA256
     * (raw body atau canonical unique_code|status|amount), tidak lagi MD5.
     * Payload hanya dari raw body yang ditandatangani.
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
     * Notif::flazpay() CI — kontrak callback legacy FlazPay yang nyata.
     *
     * Payload (mid, client_id, client_secret opsional, pay_id opsional,
     * unique_code, status, signature) hanya dari raw body. Signature wajib
     * MD5: md5(merchant_id . client_id . client_secret . unique_code .
     * 'CallbackStatus') dengan kredensial dari website_config, BUKAN nilai
     * dari payload. Kredensial kosong/hilang, mid/client_id tidak cocok,
     * client_secret payload salah, atau signature beda = fail-closed.
     *
     * Status case-insensitive: paid -> Success (kredit sekali); failed /
     * expired -> Canceled. Tidak ada status Pending lagi. Amount opsional
     * (kontrak nyata tidak mengirim amount); bila ada direkonsiliasi
     * terhadap deposit.amount. client_secret tidak pernah disimpan/dilog.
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

        $expectedSignature = md5(
            $merchantId.$clientId.$clientSecret.$uniqueCode.'CallbackStatus'
        );

        if (! hash_equals(strtolower($expectedSignature), strtolower(trim($signature)))) {
            return response()->json(['success' => false, 'message' => 'Invalid signature'], 200);
        }

        $action = match (strtolower(trim($required['status']))) {
            'paid' => 'success',
            'failed', 'expired' => 'cancel',
            default => null,
        };

        if ($action === null) {
            return response()->json(['success' => false, 'message' => 'Unknown status'], 200);
        }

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

        // FlazPay hanya boleh menyentuh deposit gateway paydisini (jalur
        // FlazPay Snap nyata) maupun flazpay (kompatibilitas), tanpa
        // fallback gateway kosong.
        $deposit = Deposit::query()
            ->where('reference', $uniqueCode)
            ->whereIn('payment_gateway', ['paydisini', 'flazpay'])
            ->first();

        if (! $deposit) {
            return response()->json(['success' => false, 'message' => 'Deposit not found'], 200);
        }

        $gateway = trim((string) $deposit->payment_gateway);

        if ($expectedAmount !== null
            && abs((float) $deposit->amount - $expectedAmount) >= 0.00001) {
            return response()->json(['success' => false, 'message' => 'Amount mismatch'], 200);
        }

        if (in_array($deposit->status, ['Success', 'Canceled'], true)) {
            return response()->json(['success' => true, 'message' => 'Already finalized'], 200);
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
                $expectedAmount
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
            $expectedAmount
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

    private function handlePaydisini(Request $request, bool $isNotif): JsonResponse
    {
        $rawBody = $this->rawBody($request);
        $payload = $this->payloadFromRawBody($rawBody);

        $uniqueCode = $payload['unique_code'] ?? null;
        $status = $payload['status'] ?? null;

        if (! is_scalar($uniqueCode) || is_bool($uniqueCode)
            || ! is_scalar($status) || is_bool($status)) {
            return response()->json(['success' => false], 200);
        }

        $uniqueCode = trim((string) $uniqueCode);
        $status = trim((string) $status);

        if ($uniqueCode === '' || $status === '') {
            return response()->json(['success' => false], 200);
        }

        [$amountValid, $expectedAmount, $amountRaw] = $this->callbackAmount($payload);

        if (! $amountValid || $expectedAmount === null) {
            return response()->json(['success' => false], 200);
        }

        $signature = $this->callbackSignature($request, $payload);

        if ($signature === '') {
            return response()->json(['success' => false], 200);
        }

        $secret = config('flazpedia.paydisini_callback_secret');

        if ($secret === null || $secret === '') {
            $secret = $this->websiteConfig('paydisini_api_key');
        }

        // Secret kosong/hilang diperlakukan sebagai signature gagal.
        if ($secret === null || (string) $secret === ''
            || ! $this->signatureMatches(
                $rawBody,
                $uniqueCode,
                $status,
                $amountRaw,
                (string) $secret,
                $signature
            )) {
            return response()->json(['success' => false], 200);
        }

        $rawToStore = $rawBody !== '' ? $rawBody : json_encode($payload);

        if ($status === 'Success') {
            $completed = $this->completePaydisiniByReference($uniqueCode, $rawToStore, $expectedAmount);

            // Notif CI selalu true di branch ini; callback CI hanya true
            // bila deposit Pending benar-benar diselesaikan.
            return response()->json(['success' => $isNotif ? true : $completed], 200);
        }

        if ($status === 'Canceled') {
            $canceled = $this->cancelPaydisiniByReference($uniqueCode, $rawToStore, $expectedAmount);

            return response()->json(['success' => $isNotif ? true : $canceled], 200);
        }

        return response()->json(['success' => false], 200);
    }

    /**
     * Paydisini hanya menyentuh deposit dengan payment_gateway 'paydisini'
     * (tanpa fallback gateway kosong).
     */
    private function completePaydisiniByReference(string $uniqueCode, ?string $rawCallback, float $expectedAmount): bool
    {
        return $this->completion()->completeByReference($uniqueCode, 'paydisini', $rawCallback, $expectedAmount);
    }

    private function cancelPaydisiniByReference(string $uniqueCode, ?string $rawCallback, float $expectedAmount): bool
    {
        return $this->completion()->cancelByReference($uniqueCode, 'paydisini', $rawCallback, $expectedAmount);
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
     * Payload callback Paydisini/FlazPay HANYA dari raw body yang
     * ditandatangani: JSON object/array atau form-urlencoded via parse_str.
     * Query string dan parameter request lain sengaja tidak dibaca.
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
     * Wajib ada, numerik, dan > 0.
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
     * Cocokkan signature HMAC-SHA256 terhadap salah satu bentuk yang
     * semuanya mengikat field callback:
     *  1. HMAC raw body apa adanya
     *  2. HMAC canonical unique_code|status|amount
     *  3. HMAC canonical unique_code.status.amount (konkatenasi)
     */
    private function signatureMatches(
        string $rawBody,
        string $uniqueCode,
        string $status,
        string $amountRaw,
        string $secret,
        string $providedSignature
    ): bool {
        $provided = trim($providedSignature);

        if (str_starts_with($provided, 'sha256=')) {
            $provided = trim(substr($provided, 7));
        }

        $provided = strtolower($provided);

        if ($provided === '') {
            return false;
        }

        $candidates = [
            hash_hmac('sha256', $rawBody, $secret),
            hash_hmac('sha256', $uniqueCode.'|'.$status.'|'.$amountRaw, $secret),
            hash_hmac('sha256', $uniqueCode.$status.$amountRaw, $secret),
        ];

        foreach ($candidates as $expected) {
            if (hash_equals($expected, $provided)) {
                return true;
            }
        }

        return false;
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
