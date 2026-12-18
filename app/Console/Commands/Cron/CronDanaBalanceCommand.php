<?php

namespace App\Console\Commands\Cron;

use App\Models\BankMutation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Port cronjob/Dana.php::check_balance().
 *
 * Memanggil API SFL dana_userinfo secara normal (perilaku CI).
 * Bila API gagal: error per run dilog, exit SUCCESS
 * (CI mengembalikan false tanpa menyentuh DB; di sini tidak fatal).
 */
class CronDanaBalanceCommand extends Command
{
    protected $signature = 'flaz:cron-dana-balance';

    protected $description = 'Cek saldo DANA & catat mutasi selisih saldo (port cronjob/Dana::check_balance)';

    public function handle(): int
    {
        try {
            $response = Http::timeout(30)
                ->withUserAgent('Mozilla/5.0 (Linux; Android 6.0; Nexus 5 Build/MRA58N) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Mobile Safari/537.36')
                ->get('https://sfl.biz.id/dana_userinfo.php');
        } catch (Throwable $e) {
            $this->error('[ERROR] Gagal memanggil API Dana: '.$e->getMessage());

            return self::SUCCESS;
        }

        if ($response->status() !== 200) {
            $this->error('[ERROR] HTTP Error: '.$response->status());

            return self::SUCCESS;
        }

        $json = $response->json();

        if (! is_array($json)) {
            $this->error('[ERROR] Response bukan JSON valid');

            return self::SUCCESS;
        }

        if (($json['status'] ?? null) !== 'success') {
            $this->warn('[WARN] Response status not success');

            return self::SUCCESS;
        }

        $summary = $json['summary'] ?? null;

        if (! is_array($summary)) {
            $this->warn('[WARN] Summary data not found');

            return self::SUCCESS;
        }

        $currentBalanceRaw = $summary['balance'] ?? null;
        $balanceCurrency = $summary['balanceCurrency'] ?? null;

        $this->info('=== SUMMARY ===');
        $this->info('Nama          : '.($summary['nickname'] ?? 'N/A'));
        $this->info('Username      : '.($summary['username'] ?? 'N/A'));
        $this->info('Login ID      : '.($summary['loginId'] ?? 'N/A'));
        $this->info('Saldo (raw)   : '.($currentBalanceRaw ?? 'N/A').' '.($balanceCurrency ?? ''));

        if ($currentBalanceRaw === null) {
            $this->warn('[WARN] Data saldo tidak ada di summary');

            return self::SUCCESS;
        }

        // Normalisasi CI: "235.776" => 235776 (hapus non-digit).
        $normalized = preg_replace('/[^\d]/', '', (string) $currentBalanceRaw);

        if ($normalized === '' || $normalized === null || ! ctype_digit($normalized)) {
            $this->warn('[WARN] Normalisasi saldo gagal: '.var_export($currentBalanceRaw, true));

            return self::SUCCESS;
        }

        $currentBalance = (int) $normalized;
        $this->info('[INFO] Saldo DANA saat ini (normalized): '.number_format($currentBalance).' '.($balanceCurrency ?? ''));

        // Race guard CI: GET_LOCK('dana_balance_lock', 5) + transaksi.
        $lockAcquired = false;

        DB::beginTransaction();

        try {
            try {
                $lockRow = DB::selectOne("SELECT GET_LOCK('dana_balance_lock', 5) AS l");
                $lockAcquired = $lockRow && (int) $lockRow->l === 1;
            } catch (Throwable) {
                // Non-MySQL (mis. sqlite test): advisory lock tidak tersedia.
                $lockAcquired = true;
            }

            if (! $lockAcquired) {
                $this->warn('[WARN] Tidak bisa mendapatkan lock dana_balance_lock, mungkin ada proses lain yang sedang berjalan');
                DB::rollBack();

                return self::SUCCESS;
            }

            $existingBalance = BankMutation::query()
                ->where('name', 'dana')
                ->where('description', 'Saldo DANA terbaru')
                ->where('payment_gateway', 'dana')
                ->first();

            $lastBalance = $existingBalance ? (int) $existingBalance->amount : 0;

            $this->info('[DEBUG] Last balance (DB): '.number_format($lastBalance));

            if ($currentBalance !== $lastBalance && $currentBalance >= 0) {
                $transactionType = $currentBalance > $lastBalance ? 'credit' : 'debit';
                $amount = abs($currentBalance - $lastBalance);

                $existingMutation = BankMutation::query()
                    ->where('name', 'dana')
                    ->where('amount', $amount)
                    ->where('description', 'Saldo DANA '.$transactionType)
                    ->where('payment_gateway', 'dana')
                    ->exists();

                $now = now()->format('Y-m-d H:i:s');

                if ($existingMutation) {
                    $this->info('Data mutasi sudah tersedia');
                } else {
                    BankMutation::query()->create([
                        'type' => 'bank',
                        'name' => 'dana',
                        'transaction_id' => '',
                        'amount' => $amount,
                        'description' => 'Saldo DANA '.$transactionType,
                        'payment_gateway' => 'dana',
                        'created_at' => $now,
                    ]);

                    $this->info('MENAMBAH DATA MUTASI DANA BERHASIL | Jenis: '.$transactionType.' | Jumlah: '.number_format($amount));
                }

                if (! $existingBalance) {
                    // CI memakai type 'balance', tetapi kolom bank_mutation.type
                    // adalah enum('bank','emoney') di skema Laravel — 'bank'
                    // dipakai agar strict mode tidak menolak insert (deviasi
                    // terdokumentasi; baris referensi dibedakan lewat
                    // description 'Saldo DANA terbaru' seperti CI).
                    BankMutation::query()->create([
                        'type' => 'bank',
                        'name' => 'dana',
                        'transaction_id' => '',
                        'amount' => $currentBalance,
                        'description' => 'Saldo DANA terbaru',
                        'payment_gateway' => 'dana',
                        'created_at' => $now,
                    ]);

                    $this->info('[INFO] Saldo DANA terbaru disimpan sebagai referensi (INSERT)');
                } else {
                    $existingBalance->forceFill([
                        'amount' => $currentBalance,
                        'created_at' => $now,
                    ])->save();

                    $this->info('[INFO] Saldo DANA terbaru diperbarui (UPDATE)');
                }
            } else {
                $this->info('[INFO] Saldo DANA sama dengan terakhir ('.number_format($currentBalance).'), tidak ada update');
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error('[ERROR] '.$e->getMessage());
        } finally {
            if ($lockAcquired) {
                try {
                    DB::select("SELECT RELEASE_LOCK('dana_balance_lock')");
                } catch (Throwable) {
                    // Lock tidak tersedia di driver non-MySQL — abaikan.
                }
            }
        }

        return self::SUCCESS;
    }
}
