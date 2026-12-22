<?php

namespace App\Services\Deposit;

use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Models\DepositMethodeParam;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Pembuatan deposit web/API setara CI:
 *  - Web: application/controllers/request/Deposit.php::new()
 *  - API: application/controllers/Api.php::deposit()
 *
 * Logika bersama (urutan kontrak unit ini):
 *  1. Metode harus ada, aktif (status=1), dan bukan type 'direct'.
 *  2. User tidak boleh punya deposit Pending lain.
 *  3. Amount minimal sesuai min_deposit metode (sebelum unique amount).
 *  4. Unique amount (+random 11..99, maks. 100x) untuk kategori
 *     bank/emoney/va/qris/mart.
 *  5. Rate berjenjang deposit_methode_param (pertama..kedua → rate_key),
 *     fallback deposit_method.rate; balance = rate * amount final.
 *  6. Reference dibuat di muka (dipakai juga sebagai unique_code
 *     FlazPay Snap / merchant_ref tripay).
 *  7. Gateway dipanggil sesuai payment_gateway metode; metode manual
 *     (payment_gateway kosong) tanpa HTTP.
 *  8. Insert deposit Pending dalam transaksi (timestamps diisi manual).
 *  9. redirect_url/qrcode_url diekstrak dari respons gateway (hanya URL
 *     http(s); payload qr_code dkk. yang bukan URL menjadi null).
 *
 * PENGAMAN GATEWAY (syarat mutlak):
 *  - Manual (payment_gateway kosong): tanpa HTTP; deposit Pending lokal
 *    dengan payment_gateway_response JSON ['manual' => true, 'reference' => ...].
 *  - flazpay/tripay/qrisneo memanggil gateway sesuai cabang
 *    masing-masing; qrisdana melempar CODE A400 (Qriss::convert bergantung
 *    generator QR phpqrcode + URL generator QR eksternal — tidak diporting,
 *    sesuai izin brief untuk cabang rumit); gateway tak dikenal / gagal HTTP
 *    / respons non-sukses → CODE A400 dan TIDAK ada insert.
 *  - Kredensial gateway hanya dibaca dari website_config
 *    (flazpay_merchant_id/flazpay_client_id/flazpay_client_secret,
 *    tripay_merchant_code/tripay_private_key/tripay_api_key, qrisneo);
 *    tidak pernah di-hardcode, dicetak, atau dibandingkan di log.
 *  - Tidak ada notifikasi WA pada unit ini (CI mengirim WA — sengaja
 *    tidak direplikasi).
 */
class DepositCreationService
{
    private const GATEWAY_ERROR = 'Terjadi kesalahan. (CODE A400)';

    /**
     * @param  array{method_id?: mixed, amount?: mixed, phone_number?: mixed}  $data
     * @return array{deposit: Deposit, redirect_url: ?string, qrcode_url: ?string}
     *
     * @throws DepositCreationException
     */
    public function create(User $user, array $data): array
    {
        // 1. CHECK DEPOSIT METHOD (aktif & bukan direct) //
        $methodId = isset($data['method_id']) && is_numeric($data['method_id'])
            ? (int) $data['method_id']
            : 0;

        $method = $methodId > 0
            ? DepositMethod::query()->where('status', 1)->find($methodId)
            : null;

        if (! $method || strtolower(trim((string) ($method->type ?? ''))) === 'direct') {
            throw new DepositCreationException('Metode deposit tidak tersedia');
        }
        // END CHECK DEPOSIT METHOD //

        // 2. LIMIT DEPOSIT PENDING //
        $pending = Deposit::query()
            ->where('user_id', $user->id)
            ->where('status', 'Pending')
            ->orderBy('id')
            ->first();

        if ($pending) {
            throw new DepositCreationException(
                'Anda memiliki deposit Pending #' . $pending->id . ', selesaikan atau batalkan terlebih dahulu.'
            );
        }
        // END LIMIT DEPOSIT PENDING //

        // 3. CHECK JUMLAH MINIMAL (sebelum unique amount) //
        $amountInput = isset($data['amount']) && is_numeric($data['amount'])
            ? (float) $data['amount']
            : 0.0;

        // Minimum efektif minimal 1 agar min_deposit 0/negatif tidak membuka
        // celah amount nol/negatif/non-finite (mencegah bypass legacy).
        $minDeposit = max(1.0, (float) $method->min_deposit);

        if (! is_finite($amountInput) || $amountInput <= 0 || $amountInput < $minDeposit) {
            // Helper currency() CI: number_format 0 desimal gaya id
            // (codew_helper.php), di sini dengan awalan 'Rp '.
            throw new DepositCreationException(
                'Jumlah deposit minimal Rp ' . number_format($minDeposit, 0, ',', '.')
            );
        }
        // END CHECK JUMLAH MINIMAL //

        // 4. UNIQUE AMOUNT (kategori tertentu) //
        $amount = $amountInput;
        $category = strtolower(trim((string) ($method->category ?? '')));

        if (in_array($category, ['bank', 'emoney', 'va', 'qris', 'mart'], true)) {
            for ($i = 0; $i < 100; $i++) {
                $candidate = $amountInput + random_int(11, 99);
                $amount = $candidate;

                $taken = Deposit::query()
                    ->where('status', 'Pending')
                    ->where('amount', $candidate)
                    ->exists();

                if (! $taken) {
                    break;
                }
            }
        }
        // END UNIQUE AMOUNT //

        // 5. SET GET BALANCE (rate berjenjang, fallback rate metode) //
        $rate = (float) $method->rate;

        $params = DepositMethodeParam::query()
            ->where('methode_id', $method->id)
            ->orderBy('id')
            ->get();

        foreach ($params as $param) {
            if (is_numeric($param->pertama) && is_numeric($param->kedua) && is_numeric($param->rate_key)
                && $amount >= (float) $param->pertama && $amount <= (float) $param->kedua) {
                $rate = (float) $param->rate_key;
                break;
            }
        }

        $balance = $rate * $amount;
        // END SET GET BALANCE //

        // Nama gateway dinormalisasi (alias legacy DB -> 'flazpay').
        $gateway = DepositMethod::normalizeGateway(
            $method->payment_gateway === null ? null : (string) $method->payment_gateway
        );
        $gateway = ($gateway === null || $gateway === '') ? null : $gateway;

        // 6. REFERENCE (pra-assign unik, <= 120 char) //
        $reference = $this->makeReference($gateway);

        $phoneNumber = isset($data['phone_number']) && is_scalar($data['phone_number'])
            && trim((string) $data['phone_number']) !== ''
            ? trim((string) $data['phone_number'])
            : null;

        // 7. GATEWAY //
        $responseBody = null;
        $decoded = null;

        if ($gateway === null) {
            // Manual: tanpa HTTP, deposit Pending lokal.
            $responseBody = json_encode([
                'manual' => true,
                'reference' => $reference,
            ]);
        } elseif ($gateway === 'flazpay') {
            [$responseBody, $decoded, $reference] = $this->createViaFlazpay(
                $user,
                $method,
                $amount,
                $reference,
                $phoneNumber
            );
        } elseif ($gateway === 'tripay') {
            [$responseBody, $decoded, $reference] = $this->createViaTripay(
                $user,
                $method,
                $amount,
                $reference,
                $phoneNumber
            );
        } elseif ($gateway === 'qrisneo') {
            [$responseBody, $decoded] = $this->createViaQrisneo($amount);
        } elseif ($gateway === 'qrisdana') {
            // Qriss::convert (CI) membangun payload TLV lalu me-render QR
            // dengan phpqrcode dan menyusun URL generator QR eksternal.
            // Dependensi itu tidak tersedia/diporting di sini; sesuai izin
            // brief, cabang ini melempar tidak tersedia.
            throw new DepositCreationException(self::GATEWAY_ERROR);
        } else {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }
        // END GATEWAY //

        // 9. Ekstrak URL dari respons gateway (dipakai juga sebelum insert
        //    agar nilai kembalian konsisten dengan respons tersimpan).
        [$redirectUrl, $qrcodeUrl] = $this->extractUrls($decoded);

        // 8. INSERT DEPOSIT //
        $now = now()->toDateTimeString();

        $deposit = DB::transaction(function () use ($user, $method, $amount, $balance, $phoneNumber, $gateway, $responseBody, $reference, $now) {
            return Deposit::query()->create([
                'user_id' => $user->id,
                'deposit_method_id' => $method->id,
                'amount' => $amount,
                'balance' => $balance,
                'status' => 'Pending',
                'phone_number' => $phoneNumber,
                'payment_gateway' => $gateway,
                'payment_gateway_response' => $responseBody,
                'payment_gateway_callback' => null,
                'reference' => $reference,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
        // END INSERT DEPOSIT //

        return [
            'deposit' => $deposit,
            'redirect_url' => $redirectUrl,
            'qrcode_url' => $qrcodeUrl,
        ];
    }

    /**
     * Reference pra-assign: acak kriptografis 128-bit (32 karakter hex
     * uppercase), dicek unik terhadap tabel deposit dengan retry. Tabel
     * legacy tidak punya unique index, jadi keunikan dijaga di aplikasi.
     *
     * @throws DepositCreationException CODE A400 bila gagal mendapat unik
     */
    private function makeReference(?string $gateway): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $reference = strtoupper(bin2hex(random_bytes(16)));

            if (! Deposit::query()->where('reference', $reference)->exists()) {
                return $reference;
            }
        }

        throw new DepositCreationException(self::GATEWAY_ERROR);
    }

    /**
     * Validasi reference dari respons gateway (unique_code/merchant_ref):
     * trim, maks 120 karakter, wajib non-empty, dan tidak boleh bertabrakan
     * dengan deposit lain. Nilai null/absen memakai reference pra-assign.
     *
     * @throws DepositCreationException CODE A400 bila invalid/duplikat
     */
    private function resolveResponseReference(mixed $value, string $fallback): string
    {
        if ($value === null) {
            return $fallback;
        }

        if (! is_scalar($value) || is_bool($value)) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $candidate = trim((string) $value);

        if ($candidate === '') {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $candidate = substr($candidate, 0, 120);

        if (Deposit::query()->where('reference', $candidate)->exists()) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        return $candidate;
    }

    /**
     * FlazPay Snap setara Deposit::new() CI: form POST ke
     * https://flazpay.id/snap/v1/request/create dengan kredensial
     * website_config flazpay_* dan signature
     * md5(client_id.client_secret.merchant_id.unique.service.amount.'new').
     *
     * @return array{0: string, 1: array, 2: string} [body mentah, decoded, reference respons]
     *
     * @throws DepositCreationException CODE A400 bila gagal/non-sukses
     */
    private function createViaFlazpay(User $user, DepositMethod $method, float $amount, string $reference, ?string $phoneNumber): array
    {
        $merchantId = $this->websiteConfig('flazpay_merchant_id');
        $clientId = $this->websiteConfig('flazpay_client_id');
        $clientSecret = $this->websiteConfig('flazpay_client_secret');
        $service = trim((string) ($method->payment_gateway_code ?? ''));

        if ($merchantId === null || $clientId === null || $clientSecret === null || $service === '') {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $amountValue = $this->gatewayAmount($amount);
        $signature = md5($clientId . $clientSecret . $merchantId . $reference . $service . $amountValue . 'new');

        $phone = trim((string) ($user->whatsapp_number ?? ''));
        if ($phone === '') {
            $phone = (string) ($phoneNumber ?? '');
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Requested-With' => 'XMLHttpRequest',
                ])
                ->asForm()
                ->post('https://flazpay.id/snap/v1/request/create', [
                    'mid' => $merchantId,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'action' => 'new',
                    'unique_code' => $reference,
                    'service' => $service,
                    'amount' => $amountValue,
                    'note' => 'Deposit',
                    'type_fee' => 1,
                    'phone_number' => $phone,
                    'return_url' => url('/deposit/history'),
                    'signature' => $signature,
                ]);
        } catch (Throwable $e) {
            throw new DepositCreationException(self::GATEWAY_ERROR, 0, $e);
        }

        if (! $response->successful()) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $body = $response->body();
        $decoded = json_decode($body, true);

        if (! is_array($decoded) || empty($decoded['status'])) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $responseData = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $responseReference = $responseData['unique_code'] ?? null;
        $referenceUsed = $this->resolveResponseReference($responseReference, $reference);

        return [$body, $decoded, $referenceUsed];
    }

    /**
     * Tripay open_payment setara Tripay.php CI: POST JSON ke
     * transaction/create, signature HMAC-SHA256
     * merchantCode.merchantRef.amount, Authorization Bearer api key.
     * merchant_ref adalah reference pra-assign yang sama dengan deposit.
     *
     * @return array{0: string, 1: array, 2: string} [body mentah, decoded, reference respons]
     *
     * @throws DepositCreationException CODE A400 bila gagal/non-sukses
     */
    private function createViaTripay(User $user, DepositMethod $method, float $amount, string $reference, ?string $phoneNumber): array
    {
        $merchantCode = $this->websiteConfig('tripay_merchant_code');
        $privateKey = $this->websiteConfig('tripay_private_key');
        $apiKey = $this->websiteConfig('tripay_api_key');

        if ($merchantCode === null || $privateKey === null || $apiKey === null) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $amountValue = $this->gatewayAmount($amount);
        $signature = hash_hmac('sha256', $merchantCode . $reference . $amountValue, $privateKey);

        $phone = trim((string) ($user->whatsapp_number ?? ''));
        if ($phone === '') {
            $phone = (string) ($phoneNumber ?? '');
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders(['Authorization' => 'Bearer ' . $apiKey])
                ->asJson()
                ->post('https://tripay.co.id/api/transaction/create', [
                    'method' => $method->payment_gateway_code,
                    'merchant_ref' => $reference,
                    'amount' => $amountValue,
                    'customer_name' => (string) ($user->full_name ?? ''),
                    'customer_email' => (string) ($user->email ?? ''),
                    'customer_phone' => $phone,
                    'order_items' => [
                        [
                            'sku' => 'DEPOSIT-' . time(),
                            'name' => 'DEPOSIT ' . $amountValue,
                            'price' => $amountValue,
                            'quantity' => 1,
                        ],
                    ],
                    'return_url' => url('/deposit/history'),
                    'expired_time' => time() + (24 * 60 * 60),
                    'signature' => $signature,
                ]);
        } catch (Throwable $e) {
            throw new DepositCreationException(self::GATEWAY_ERROR, 0, $e);
        }

        if (! $response->successful()) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $body = $response->body();
        $decoded = json_decode($body, true);

        if (! is_array($decoded) || empty($decoded['success'])) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $responseData = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $responseReference = $responseData['merchant_ref'] ?? null;
        $referenceUsed = $this->resolveResponseReference($responseReference, $reference);

        return [$body, $decoded, $referenceUsed];
    }

    /**
     * QRISNEO setara Lib::convert() CI (biaya_layanan 'n'): transformasi
     * payload QRIS statis menjadi dinamis berisi nominal. Murni string,
     * tanpa HTTP dan tanpa generator QR eksternal; payload qr_code yang
     * bukan URL menghasilkan qrcode_url null (langkah 9).
     *
     * @return array{0: string, 1: array} [body JSON, decoded]
     *
     * @throws DepositCreationException CODE A400 bila QRIS tidak valid
     */
    private function createViaQrisneo(float $amount): array
    {
        $qris = $this->websiteConfig('qrisneo');

        if ($qris === null) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $decoded = $this->convertQrisLib($qris, (string) $this->gatewayAmount($amount));

        return [json_encode($decoded), $decoded];
    }

    /**
     * Port Lib::convert() untuk biaya_layanan 'n' (persis cabang yang
     * dipakai Deposit::new()/Api::deposit() CI untuk qrisneo).
     *
     * @return array{success: true, data: array{qr_code: string}}
     */
    private function convertQrisLib(string $qris, string $nominal): array
    {
        if (strlen($qris) <= 4) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $qris = substr($qris, 0, -4);
        $step1 = str_replace('010211', '010212', $qris);
        $step2 = explode('5802ID', $step1);

        if (count($step2) !== 2) {
            throw new DepositCreationException(self::GATEWAY_ERROR);
        }

        $uang = '54' . sprintf('%02d', strlen($nominal)) . $nominal . '5802ID';
        $fix = trim($step2[0]) . $uang . trim($step2[1]);
        $fix .= $this->convertCrc16($fix);

        return [
            'success' => true,
            'data' => [
                'qr_code' => $fix,
            ],
        ];
    }

    private function convertCrc16(string $str): string
    {
        $crc = 0xFFFF;
        $strlen = strlen($str);

        for ($c = 0; $c < $strlen; $c++) {
            $crc ^= ord(substr($str, $c, 1)) << 8;
            for ($i = 0; $i < 8; $i++) {
                if ($crc & 0x8000) {
                    $crc = ($crc << 1) ^ 0x1021;
                } else {
                    $crc = $crc << 1;
                }
            }
        }

        $hex = $crc & 0xFFFF;

        return strtoupper(str_pad(dechex($hex), 4, '0', STR_PAD_LEFT));
    }

    /**
     * Ekstrak redirect/qr dari respons gateway. Kunci redirect:
     * redirect_url, checkout_url. Kunci qr: qrcode_url, qr_url, qr_code,
     * qrContent, qrcode — hanya nilai http(s) yang diterima; payload QRIS
     * mentah (bukan URL) menjadi null. Tidak memanggil generator QR luar.
     *
     * @param  mixed  $decoded
     * @return array{0: ?string, 1: ?string}
     */
    private function extractUrls($decoded): array
    {
        if (! is_array($decoded)) {
            return [null, null];
        }

        $redirect = $this->firstHttpUrl($decoded, ['redirect_url', 'checkout_url']);
        $qr = $this->firstHttpUrl($decoded, ['qrcode_url', 'qr_url', 'qr_code', 'qrContent', 'qrcode']);

        return [$redirect, $qr];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $keys
     */
    private function firstHttpUrl(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && $this->isHttpUrl($payload[$key])) {
                return trim((string) $payload[$key]);
            }
        }

        foreach ($payload as $value) {
            if (is_array($value)) {
                $found = $this->firstHttpUrl($value, $keys);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function isHttpUrl(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $value = trim($value);
        $lower = strtolower($value);

        return str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://');
    }

    /**
     * Nominal untuk payload/signature gateway: bilangan bulat dikirim
     * sebagai int (seperti konkatenasi amount CI), pecahan tetap float.
     */
    private function gatewayAmount(float $amount): int|float
    {
        return $amount == floor($amount) ? (int) $amount : $amount;
    }

    /**
     * Baca satu nilai website_config berdasarkan nama. Nilai tidak pernah
     * dicetak/dilog; kegagalan baca diperlakukan sebagai tidak tersedia.
     */
    private function websiteConfig(string $key): ?string
    {
        try {
            $value = DB::table('website_config')->where('name', $key)->value('value');
        } catch (Throwable) {
            return null;
        }

        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
