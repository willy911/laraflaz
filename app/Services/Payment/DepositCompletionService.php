<?php

namespace App\Services\Payment;

use App\Models\Deposit;
use App\Models\LogBalanceUsage;
use App\Models\User;
use App\Models\UserRefferal;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Penyelesaian deposit dari callback gateway (Tripay, GoPay/server.js,
 * Paydisini, FlazPay) — port dari perilaku CI:
 *  - Callback::tripay(), Callback::gopay()
 *  - Paydisini::callback(), Notif::paydisini(), Notif::flazpay()
 *
 * IDEMPOTENSI: setiap penyelesaian berjalan dalam SATU transaksi, baris
 * deposit dikunci (lockForUpdate), lalu status diubah dengan conditional
 * update Pending -> Success/Canceled. Kredit saldo + log hanya dilakukan
 * bila conditional update itu mengenai tepat 1 baris, sehingga callback
 * duplikat (gateway retry) tidak mengkredit dua kali. Callback untuk
 * deposit yang sudah final mengembalikan false/null — bukan error.
 *
 * BONUS REFERRAL (perilaku lama CI, dipertahankan apa adanya):
 * baris user_refferal dicari dengan kunci user_refferal_id = deposit.id
 * (bukan user_id pemilik deposit). Bila baris itu ada dan bonus_refferal
 * (website_config, persen) > 0, pemilik baris tersebut dikreditkan
 * deposit.balance * bonus / 100 dengan log kategori 'refferal'.
 * Kunci pencarian yang janggal ini sengaja tidak "diperbaiki" di unit ini;
 * lihat catatan di laporan mandor.
 */
class DepositCompletionService
{
    /**
     * Cache kecil website_config per aplikasi/request, dikunci WeakMap
     * pada instance app Laravel: pada pemakaian route normal setara
     * cache per-request; di test entri ikut hilang saat instance app
     * test selesai (tidak ada kebocoran antar test lewat id object).
     *
     * @var \WeakMap<object, array<string, string|null>>|null
     */
    private static ?\WeakMap $websiteConfigCache = null;

    /**
     * Selesaikan deposit Pending -> Success berdasarkan reference.
     *
     * @param  string  $gateway  filter payment_gateway; string kosong ''
     *                           berarti filter gateway diabaikan (lookup
     *                           reference saja, seperti CI Paydisini/FlazPay).
     * @param  float|null  $expectedAmount  bila tidak null, nominal deposit
     *                                       wajib cocok (toleransi 1e-5).
     * @return bool true hanya bila transisi Pending -> Success benar-benar
     *              terjadi pada panggilan ini.
     */
    public function completeByReference(string $reference, string $gateway, ?string $rawCallback, ?float $expectedAmount = null): bool
    {
        if ($reference === '') {
            return false;
        }

        try {
            return (bool) DB::transaction(function () use ($reference, $gateway, $rawCallback, $expectedAmount) {
                $deposit = $this->lockedDepositByReference($reference, $gateway);

                if (! $deposit || ! $this->amountMatches($deposit, $expectedAmount)) {
                    return false;
                }

                return $this->transitionToSuccessAndCredit($deposit, $rawCallback);
            });
        } catch (Throwable) {
            // Transaksi sudah rollback (mis. user pemilik deposit tidak ada):
            // status tetap Pending, tidak ada kredit — aman untuk retry gateway.
            return false;
        }
    }

    /**
     * Batalkan deposit Pending -> Canceled berdasarkan reference.
     *
     * @return bool true hanya bila transisi Pending -> Canceled terjadi.
     */
    public function cancelByReference(string $reference, string $gateway, ?string $rawCallback, ?float $expectedAmount = null): bool
    {
        if ($reference === '') {
            return false;
        }

        try {
            return (bool) DB::transaction(function () use ($reference, $gateway, $rawCallback, $expectedAmount) {
                $deposit = $this->lockedDepositByReference($reference, $gateway);

                if (! $deposit || ! $this->amountMatches($deposit, $expectedAmount)) {
                    return false;
                }

                return $this->transitionToCanceledLocked($deposit, $rawCallback);
            });
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Fallback Tripay ala CI: cari deposit lewat merchant_ref di dalam JSON
     * payment_gateway_response ($.data.merchant_ref), bukan kolom reference.
     *
     * Dipakai controller Tripay bila lookup kolom reference tidak menemukan
     * deposit yang bisa diselesaikan/dibatalkan.
     */
    public function completeByMerchantRefJson(string $merchantRef, string $gateway, ?string $rawCallback, ?float $expectedAmount = null): bool
    {
        if ($merchantRef === '') {
            return false;
        }

        try {
            return (bool) DB::transaction(function () use ($merchantRef, $gateway, $rawCallback, $expectedAmount) {
                $deposit = $this->lockedDepositByMerchantRefJson($merchantRef, $gateway);

                if (! $deposit || ! $this->amountMatches($deposit, $expectedAmount)) {
                    return false;
                }

                return $this->transitionToSuccessAndCredit($deposit, $rawCallback);
            });
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Pasangan cancel dari completeByMerchantRefJson() untuk status
     * EXPIRED/FAILED Tripay yang hanya bisa ditemukan via JSON response.
     */
    public function cancelByMerchantRefJson(string $merchantRef, string $gateway, ?string $rawCallback, ?float $expectedAmount = null): bool
    {
        if ($merchantRef === '') {
            return false;
        }

        try {
            return (bool) DB::transaction(function () use ($merchantRef, $gateway, $rawCallback, $expectedAmount) {
                $deposit = $this->lockedDepositByMerchantRefJson($merchantRef, $gateway);

                if (! $deposit || ! $this->amountMatches($deposit, $expectedAmount)) {
                    return false;
                }

                return $this->transitionToCanceledLocked($deposit, $rawCallback);
            });
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Untuk GoPay (server.js): selesaikan deposit Pending PERTAMA (id asc)
     * yang amount-nya persis sama, ala CI Callback::gopay(). Masih dipakai
     * MutationNotifController dan CronDepositRunCommand.
     *
     * @return Deposit|null deposit yang diselesaikan (status sudah Success)
     *                      atau null bila tidak ada yang cocok / sudah final.
     */
    public function completePendingByAmount(int $amount, ?string $rawCallback): ?Deposit
    {
        try {
            return DB::transaction(function () use ($amount, $rawCallback): ?Deposit {
                $deposit = Deposit::query()
                    ->where('amount', $amount)
                    ->where('status', 'Pending')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->first();

                if (! $deposit) {
                    return null;
                }

                if (! $this->transitionToSuccessAndCredit($deposit, $rawCallback)) {
                    return null;
                }

                return $deposit->fresh() ?? $deposit;
            });
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Untuk GoPay (server.js): selesaikan deposit Pending dengan
     * payment_gateway 'gopay' yang reference-nya cocok dengan salah satu
     * identifier unik dari callback (reference/order_id/merchant_ref).
     *
     * Lookup wajib menghasilkan TEPAT SATU baris; nol atau lebih dari satu
     * (ambigu) dianggap tidak ditemukan. Bila nominal callback tersedia
     * ($expectedAmount !== null), nominal deposit wajib cocok.
     *
     * @param  array<int, string>  $references
     * @return Deposit|null deposit yang diselesaikan (status sudah Success)
     *                      atau null bila tidak ada/ambigu/tidak cocok/gagal.
     */
    public function completePendingGopayByReferences(array $references, ?float $expectedAmount, ?string $rawCallback): ?Deposit
    {
        $normalized = [];

        foreach ($references as $reference) {
            if (! is_scalar($reference)) {
                continue;
            }

            $trimmed = trim((string) $reference);

            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        if ($normalized === []) {
            return null;
        }

        try {
            return DB::transaction(function () use ($normalized, $expectedAmount, $rawCallback): ?Deposit {
                $deposits = Deposit::query()
                    ->where('payment_gateway', 'gopay')
                    ->whereIn('reference', $normalized)
                    ->where('status', 'Pending')
                    ->lockForUpdate()
                    ->get();

                if ($deposits->count() !== 1) {
                    return null;
                }

                $deposit = $deposits->first();

                if ($expectedAmount !== null
                    && abs((float) $deposit->amount - $expectedAmount) >= 0.00001) {
                    return null;
                }

                if (! $this->transitionToSuccessAndCredit($deposit, $rawCallback)) {
                    return null;
                }

                return $deposit->fresh() ?? $deposit;
            });
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Untuk callback FlazPay status Pending: simpan callback mentah saja
     * (tanpa kredit, tanpa mengubah status) bila deposit masih Pending.
     *
     * @return bool true bila baris callback berhasil diperbarui.
     */
    public function recordPendingCallback(string $reference, string $gateway, ?string $rawCallback, ?float $expectedAmount = null): bool
    {
        if ($reference === '') {
            return false;
        }

        try {
            return (bool) DB::transaction(function () use ($reference, $gateway, $rawCallback, $expectedAmount): bool {
                $deposit = $this->lockedDepositByReference($reference, $gateway);

                if (! $deposit || $deposit->status !== 'Pending'
                    || ! $this->amountMatches($deposit, $expectedAmount)) {
                    return false;
                }

                $affected = Deposit::query()
                    ->where('id', $deposit->id)
                    ->where('status', 'Pending')
                    ->update([
                        'payment_gateway_callback' => $rawCallback,
                        'updated_at' => $this->now(),
                    ]);

                return $affected === 1;
            });
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Baca website_config (key -> value) langsung dari DB, ala helper
     * website_config() CI. Di-cache per proses/request; unit lain tidak
     * perlu membuat service config baru untuk ini.
     */
    public static function websiteConfigValue(string $name): ?string
    {
        if (self::$websiteConfigCache === null) {
            self::$websiteConfigCache = new \WeakMap;
        }

        $cacheForApp = self::$websiteConfigCache[app()] ?? [];

        if (! array_key_exists($name, $cacheForApp)) {
            $value = DB::table('website_config')->where('name', $name)->value('value');
            $cacheForApp[$name] = $value === null ? null : (string) $value;
            self::$websiteConfigCache[app()] = $cacheForApp;
        }

        return $cacheForApp[$name];
    }

    /**
     * Hanya untuk test: kosongkan cache website_config antar skenario.
     */
    public static function flushWebsiteConfigCache(): void
    {
        self::$websiteConfigCache = null;
    }

    // ------------------------------------------------------------------
    // Internal
    // ------------------------------------------------------------------

    /**
     * Rekonsiliasi nominal callback terhadap deposit. Null = caller lama
     * (manual/admin confirm) yang tidak membawa nominal.
     */
    private function amountMatches(Deposit $deposit, ?float $expectedAmount): bool
    {
        if ($expectedAmount === null) {
            return true;
        }

        return abs((float) $deposit->amount - $expectedAmount) < 0.00001;
    }

    private function lockedDepositByReference(string $reference, string $gateway): ?Deposit
    {
        $query = Deposit::query()->where('reference', $reference);

        if ($gateway !== '') {
            $query->where('payment_gateway', $gateway);
        }

        return $query->lockForUpdate()->first();
    }

    private function lockedDepositByMerchantRefJson(string $merchantRef, string $gateway): ?Deposit
    {
        // CASE + JSON_VALID: baris dengan response non-JSON tidak boleh
        // membuat pencarian fallback ini error (JSON_EXTRACT atas teks
        // tidak valid bisa melempar error di MySQL/MariaDB).
        $query = Deposit::query()
            ->whereRaw(
                'CASE WHEN JSON_VALID(payment_gateway_response) '
                ."THEN JSON_UNQUOTE(JSON_EXTRACT(payment_gateway_response, '$.data.merchant_ref')) END = ?",
                [$merchantRef]
            );

        if ($gateway !== '') {
            $query->where('payment_gateway', $gateway);
        }

        return $query->lockForUpdate()->first();
    }

    /**
     * Transisi Pending -> Success + kredit, dengan asumsi baris $deposit
     * sudah terkunci di dalam transaksi pemanggil.
     *
     * @throws RuntimeException bila user pemilik deposit tidak ditemukan
     *                          (transaksi pemanggil rollback, status tetap
     *                          Pending, tidak ada kredit yang menggantung).
     */
    private function transitionToSuccessAndCredit(Deposit $deposit, ?string $rawCallback): bool
    {
        if ($deposit->status !== 'Pending') {
            return false;
        }

        $now = $this->now();

        $affected = Deposit::query()
            ->where('id', $deposit->id)
            ->where('status', 'Pending')
            ->update([
                'status' => 'Success',
                'payment_gateway_callback' => $rawCallback,
                'updated_at' => $now,
            ]);

        if ($affected !== 1) {
            return false;
        }

        $this->creditReferralAndOwner($deposit, $now);

        return true;
    }

    /**
     * Transisi Pending -> Canceled, dengan asumsi baris $deposit terkunci.
     */
    private function transitionToCanceledLocked(Deposit $deposit, ?string $rawCallback): bool
    {
        if ($deposit->status !== 'Pending') {
            return false;
        }

        $affected = Deposit::query()
            ->where('id', $deposit->id)
            ->where('status', 'Pending')
            ->update([
                'status' => 'Canceled',
                'payment_gateway_callback' => $rawCallback,
                'updated_at' => $this->now(),
            ]);

        return $affected === 1;
    }

    /**
     * Kredit bonus referral (bila ada) lalu kredit pemilik deposit,
     * masing-masing dengan satu baris log_balance_usage. Dipakai bersama
     * oleh semua jalur penyelesaian (reference, JSON Tripay, by amount,
     * GoPay references).
     *
     * Urutan CI dipertahankan: bonus referral dulu (dengan username pemilik
     * deposit di deskripsi), baru saldo pemilik + log 'Deposit #<id>.'.
     */
    private function creditReferralAndOwner(Deposit $deposit, string $now): void
    {
        $owner = User::query()
            ->whereKey($deposit->user_id)
            ->lockForUpdate()
            ->first();

        if (! $owner) {
            throw new RuntimeException('User pemilik deposit tidak ditemukan untuk deposit #'.$deposit->id);
        }

        // --- Bonus referral (kunci lama CI: user_refferal_id = deposit.id) ---
        $bonusPercent = (int) (self::websiteConfigValue('bonus_refferal') ?? '0');

        $referralRow = UserRefferal::query()
            ->where('user_refferal_id', $deposit->id)
            ->first();

        $referralUserCreditedId = null;

        if ($referralRow && $bonusPercent > 0) {
            $referralUser = User::query()
                ->whereKey($referralRow->user_id)
                ->lockForUpdate()
                ->first();

            // Baris referral yang menunjuk user tak dikenal dilewati diam-diam
            // (CI akan error; di sini cukup tidak mengkredit siapa pun).
            if ($referralUser) {
                $bonusAmount = (float) $deposit->balance * $bonusPercent / 100;
                $referralBeginning = (float) $referralUser->balance;
                $referralLast = $referralBeginning + $bonusAmount;

                $referralUser->forceFill(['balance' => $referralLast])->save();

                LogBalanceUsage::query()->create([
                    'user_id' => $referralUser->id,
                    'type' => 'plus',
                    'category' => 'refferal',
                    'amount' => $bonusAmount,
                    'beginning_balance' => $referralBeginning,
                    'last_balance' => $referralLast,
                    'description' => 'Bonus refferal dari #'.$owner->username.'.',
                    'created_at' => $now,
                ]);

                $referralUserCreditedId = (int) $referralUser->id;
            }
        }
        // --- Akhir bonus referral ---

        // Bila penerima bonus referral kebetulan user yang sama dengan
        // pemilik deposit, muat ulang saldo terkunci agar kredit pemilik
        // tidak menimpa kredit referral yang barusan terjadi.
        if ($referralUserCreditedId !== null && $referralUserCreditedId === (int) $owner->id) {
            $owner->refresh();
        }

        $ownerBeginning = (float) $owner->balance;
        $ownerLast = $ownerBeginning + (float) $deposit->balance;

        $owner->forceFill(['balance' => $ownerLast])->save();

        LogBalanceUsage::query()->create([
            'user_id' => $owner->id,
            'type' => 'plus',
            'category' => 'deposit',
            'amount' => (float) $deposit->balance,
            'beginning_balance' => $ownerBeginning,
            'last_balance' => $ownerLast,
            'description' => 'Deposit #'.$deposit->id.'.',
            'created_at' => $now,
        ]);
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }
}
