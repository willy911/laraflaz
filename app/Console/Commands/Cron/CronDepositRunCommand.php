<?php

namespace App\Console\Commands\Cron;

use App\Models\BankMutation;
use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Services\Payment\DepositCompletionService;
use DateTime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Port cronjob/Deposit.php::run().
 *
 * CI: ambil maks. 50 deposit Pending (ORDER BY RAND()), batalkan yang
 * due < 0 (diff_date(now, created_at) < 0, yaitu created_at di masa
 * depan), lalu untuk deposit_method type 'auto' cocokkan bank_mutation
 * ber-amount sama status 0; bila ketemu: tandai mutasi status 1 +
 * transaction_id = deposit.id, deposit Success, kredit saldo pemilik +
 * bonus referral (kunci lama user_refferal_id = deposit.id) + log.
 *
 * Kredit saldo TIDAK dilakukan manual di sini — delegasi ke
 * DepositCompletionService (completePendingByAmount) yang sudah
 * mengimplementasikan transisi + kredit + log + bonus secara atomik
 * dan idempoten. Penandaan bank_mutation (status 1, transaction_id)
 * tetap dilakukan di command ini dalam transaksi yang sama dengan
 * pemanggilan service: service membuka transaksinya sendiri, jadi
 * urutannya: tandai mutasi + completePendingByAmount dalam satu
 * DB::transaction; bila service gagal mengkredit (mengembalikan null),
 * transaksi rollback sehingga mutasi tidak tertandai (aman retry).
 *
 * Command ini berjalan normal (perilaku CI): memproses mutasi bank
 * dan mengkredit saldo tanpa gate tambahan.
 */
class CronDepositRunCommand extends Command
{
    protected $signature = 'flaz:cron-deposit-run';

    protected $description = 'Konfirmasi deposit auto pending dari mutasi bank (port cronjob/Deposit::run)';

    public function handle(DepositCompletionService $completion): int
    {
        $deposits = Deposit::query()
            ->where('status', 'Pending')
            ->inRandomOrder()
            ->limit(50)
            ->get();

        if ($deposits->isEmpty()) {
            $this->info('REQUEST DEPOSIT NOT FOUND');

            return self::SUCCESS;
        }

        $this->info('========================== CHECK DEPOSIT =============================');

        foreach ($deposits as $value) {
            try {
                $this->processOne($value, $completion);
            } catch (Throwable $e) {
                // Semangat CI: satu item gagal tidak menghentikan batch.
                $this->error('Deposit #'.$value->id.' gagal diproses: '.$e->getMessage());

                continue;
            }
        }

        return self::SUCCESS;
    }

    private function processOne(Deposit $value, DepositCompletionService $completion): void
    {
        // diff_date(now, created_at) ala CI Lib::diff_date:
        // date_diff(now, created_at)->format("%R%a") < 0 bila created_at
        // lebih lama dari ~1 hari sebelum now (selisih bertanda negatif
        // pada komponen hari) — inilah logika kedaluwarsa CI apa adanya:
        // deposit Pending berusia > 1 hari dibatalkan.
        $checkDue = $this->diffDate(now()->format('Y-m-d H:i:s'), (string) $value->created_at);

        if ($checkDue < 0) {
            Deposit::query()->whereKey($value->id)->update([
                'status' => 'Canceled',
                'updated_at' => now()->format('Y-m-d H:i:s'),
            ]);

            $this->warn('DEPOSIT CANCELED ID : '.$value->id);

            // CI tidak continue setelah cancel — alurnya tetap lanjut ke
            // pengecekan method di bawah. Diport apa adanya: deposit yang
            // baru dicancel tidak akan berstatus Pending lagi sehingga
            // completePendingByAmount tidak akan menyentuhnya (amount
            // sama milik deposit Pending lain tetap bisa diproses).
        }

        $depositMethod = $value->deposit_method_id
            ? DepositMethod::query()->find($value->deposit_method_id)
            : null;

        if (! $depositMethod) {
            $this->warn('DEPOSIT METHOD NOT FOUND ID DEPOSIT : '.$value->id);

            return;
        }

        if ($depositMethod->type !== 'auto') {
            $this->info('DEPOSIT METHOD NOT AUTO ID DEPOSIT : '.$value->id);

            return;
        }

        $this->info('DEPOSIT PENDING ID : '.$value->id.' | '.$value->amount);

        $dataMutation = BankMutation::query()
            ->where('amount', $value->amount)
            ->where('status', 0)
            ->first();

        if (! $dataMutation) {
            return;
        }

        // completePendingByAmount mengambil deposit Pending pertama
        // (id asc) beramount sama — di CI deposit yang diproses adalah
        // baris $value itu sendiri (urutan RAND). Agar tidak mengkredit
        // deposit lain yang kebetulan beramount sama dan id-nya lebih
        // kecil, transaksi ini hanya berjalan bila deposit pertama
        // beramount tersebut adalah $value; bila bukan, item dilewati
        // (deposit itu akan diproses saat gilirannya / run berikut).
        $now = now()->format('Y-m-d H:i:s');

        $completed = DB::transaction(function () use ($value, $dataMutation, $completion, $now) {
            $firstPending = Deposit::query()
                ->where('amount', $value->amount)
                ->where('status', 'Pending')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->first();

            if (! $firstPending || (int) $firstPending->id !== (int) $value->id) {
                return false;
            }

            BankMutation::query()->whereKey($dataMutation->id)->update([
                'transaction_id' => (string) $value->id,
                'status' => 1,
                'updated_at' => $now,
            ]);

            // Kredit + status Success + bonus referral + log dilakukan
            // service (nested transaction bergabung ke transaksi ini).
            $done = $completion->completePendingByAmount((int) $value->amount, null);

            if (! $done) {
                // Rollback penandaan mutasi: lempar agar transaksi batal.
                throw new \RuntimeException('DepositCompletionService gagal menyelesaikan deposit (kredit dibatalkan, mutasi tidak ditandai)');
            }

            return true;
        });

        if ($completed) {
            $this->info('DEPOSIT SUCCESS ID : '.$value->id);
        }
    }

    /**
     * Port Lib::diff_date(): date_diff(a, b)->format("%R%a").
     */
    private function diffDate(string $dateA, string $dateB): int
    {
        $a = new DateTime($dateA);
        $b = new DateTime($dateB);
        $diff = $a->diff($b);

        return (int) $diff->format('%R%a');
    }
}
