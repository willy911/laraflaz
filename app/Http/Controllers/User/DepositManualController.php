<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\BankMutation;
use App\Models\Deposit;
use App\Services\Payment\DepositCompletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

/**
 * Alur deposit manual (transfer bank/e-wallet tanpa gateway) untuk user.
 *
 * Sumber CI:
 *  - application/controllers/Deposit.php::invoice(), status(), confirm(),
 *    detail()
 *  - application/libraries/Lib.php::status_deposit() (markup badge)
 *  - application/views/public/deposit/{invoice,confirm,detail}.php
 *
 * Batasan CI yang dipertahankan:
 *  - status() hanya mengembalikan deposit milik user login; selain itu
 *    {"error":true}.
 *  - confirm() hanya melayani deposit Pending milik user login, pada
 *    deposit_method aktif (status=1) bertipe 'auto'. Metode 'direct'
 *    (kirim saldo oleh admin) dan metode 'manual' tidak termasuk —
 *    CI show_404 untuk keduanya.
 *  - confirm() juga hanya mengenal cek mutasi GOPAY/OVO/BCA; metode auto
 *    lain (mis. QRIS) berakhir dengan pesan "Harap transfer sesuai jumlah
 *    deposit terlebih dahulu" tanpa mengubah status.
 *
 * DEViasi yang disengaja:
 *  - CI memanggil API mutasi eksternal (Gopay/Ovo/Bca). Di sini dilarang
 *    Http eksternal, sehingga bukti mutasi dibaca dari tabel lokal
 *    `bank_mutation` (sumber yang sama dengan notif mutasi dan
 *    CronDepositRunCommand). Tanpa mutasi masuk yang cocok, confirm TIDAK
 *    mengkredit apa pun — sama seperti cabang $confirm == false di CI.
 *  - Bila mutasi cocok, penandaan mutasi + kredit dilakukan dalam satu
 *    transaksi lewat DepositCompletionService::completeByReference agar
 *    status, saldo, log_balance_usage, dan bonus referral persis jalur
 *    callback (idempoten; confirm kedua tidak mengkredit ganda).
 *  - CI mewajibkan request AJAX pada status(); di sini endpoint selalu
 *    membalas JSON agar aman dipanggil polling halaman Inertia.
 */
class DepositManualController extends Controller
{
    /**
     * Nama metode yang dicek mutasinya oleh CI (preg_match GOPAY/OVO/BCA).
     *
     * @var array<int, string>
     */
    private const SUPPORTED_METHOD_MARKERS = ['GOPAY', 'OVO', 'BCA'];

    public function __construct(
        private readonly DepositCompletionService $depositCompletionService,
    ) {}

    /**
     * Halaman invoice manual: instruksi transfer + polling status + form
     * konfirmasi. Data metode dikirim terbatas (tanpa field gateway).
     */
    public function show(Request $request, int|string $id): InertiaResponse
    {
        $deposit = Deposit::query()
            ->with('method:id,name,category,description,type,status')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        return Inertia::render('user/deposit/manual', [
            'deposit' => $this->safeDeposit($deposit),
            'status_url' => '/deposit/'.$deposit->id.'/status',
            'confirm_url' => '/deposit/'.$deposit->id.'/confirm',
        ]);
    }

    /**
     * Port Deposit::status(): JSON {status, status_html}. Deposit tidak
     * ditemukan / bukan milik user login -> {"error":true} (HTTP 200),
     * persis CI.
     */
    public function status(Request $request, int|string $id): JsonResponse
    {
        $deposit = Deposit::query()
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $deposit) {
            return response()->json(['error' => true]);
        }

        return response()->json([
            'status' => $deposit->status,
            'status_html' => $this->statusHtml((string) $deposit->status),
        ]);
    }

    /**
     * Port Deposit::confirm():
     *  1. hanya deposit milik user login & Pending;
     *  2. metode harus aktif dan bertipe 'auto' (CI show_404 otherwise);
     *  3. password akun wajib benar (form confirm CI);
     *  4. nama metode harus GOPAY/OVO/BCA (selain itu pesan CI "Harap
     *     transfer..." tanpa perubahan);
     *  5. bukti mutasi lokal + kredit idempoten via service.
     *
     * Deposit yang sudah final tidak diubah lagi (flash info).
     */
    public function confirm(Request $request, int|string $id): RedirectResponse
    {
        $deposit = Deposit::query()
            ->with('method')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $deposit) {
            return redirect('/deposit/history')
                ->with('responseError', 'Deposit tidak ditemukan.');
        }

        if ($deposit->status !== 'Pending') {
            return redirect('/deposit/'.$deposit->id.'/invoice')
                ->with(
                    'responseSuccess',
                    'Deposit #'.$deposit->id.' sudah berstatus '.$deposit->status.'; tidak ada perubahan.'
                );
        }

        $method = $deposit->method;

        // CI: deposit_method aktif bertipe 'auto' saja, selain itu 404.
        if (! $method
            || (int) $method->status !== 1
            || strtolower(trim((string) $method->type)) !== 'auto') {
            abort(404);
        }

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! Hash::check((string) $validated['password'], (string) $request->user()->password)) {
            return back(fallback: '/deposit/'.$deposit->id.'/invoice')
                ->withErrors(['password' => 'Password salah'])
                ->with('responseError', 'Password salah');
        }

        if (! $this->methodSupportsMutationCheck((string) $method->name)) {
            return $this->confirmationFailed($deposit);
        }

        $reference = trim((string) ($deposit->reference ?? ''));

        if ($reference === '') {
            return back(fallback: '/deposit/'.$deposit->id.'/invoice')
                ->with('responseError', 'Referensi deposit kosong; konfirmasi gagal.');
        }

        try {
            $completed = DB::transaction(function () use ($deposit, $reference, $request): bool {
                $mutation = BankMutation::query()
                    ->where('status', 0)
                    ->where(function ($query) use ($deposit): void {
                        $amount = (float) $deposit->amount;

                        $query->whereRaw('CAST(amount AS DECIMAL(20,2)) = ?', [$amount])
                            ->orWhere('amount', 'like', '%'.number_format($amount, 0, '', '').'%');
                    })
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                if (! $mutation) {
                    return false;
                }

                BankMutation::query()->whereKey($mutation->id)->update([
                    'transaction_id' => (string) $deposit->id,
                    'status' => 1,
                    'updated_at' => now()->format('Y-m-d H:i:s'),
                ]);

                $completed = $this->depositCompletionService->completeByReference(
                    $reference,
                    '',
                    $this->rawMarker($request, $deposit)
                );

                if (! $completed) {
                    // Rollback penandaan mutasi bila kredit tidak terjadi
                    // (mis. balapan dengan callback yang sudah final).
                    throw new \RuntimeException(
                        'DepositCompletionService gagal menyelesaikan deposit #'.$deposit->id
                    );
                }

                return true;
            });
        } catch (Throwable) {
            $completed = false;
        }

        if (! $completed) {
            return $this->confirmationFailed($deposit);
        }

        return redirect('/deposit/history')
            ->with('responseSuccess', 'Konfirmasi deposit berhasil! Deposit #'.$deposit->id.' sudah Success.');
    }

    private function methodSupportsMutationCheck(string $methodName): bool
    {
        $methodName = strtoupper($methodName);

        foreach (self::SUPPORTED_METHOD_MARKERS as $marker) {
            if (str_contains($methodName, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pesan CI saat mutasi tidak ditemukan: status tetap Pending, tidak ada
     * kredit. <br/> CI diganti newline agar aman dirender teks di React.
     */
    private function confirmationFailed(Deposit $deposit): RedirectResponse
    {
        $message = 'ID : '.$deposit->id."\n"
            .'Nominal Transfer : '.$this->formatAmount((float) $deposit->amount)."\n"
            .'Pesan: Harap transfer sesuai jumlah deposit terlebih dahulu.';

        return back(fallback: '/deposit/'.$deposit->id.'/invoice')
            ->with('responseError', $message);
    }

    /**
     * Penanda mentah konfirmasi user, disimpan service ke
     * payment_gateway_callback (kolom yang sudah ada; tanpa kolom baru).
     */
    private function rawMarker(Request $request, Deposit $deposit): string
    {
        return (string) json_encode([
            'source' => 'user_confirm',
            'deposit_id' => $deposit->id,
            'user_id' => $request->user()->id,
            'at' => now()->format('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Badge HTML persis Lib::status_deposit() CI.
     */
    private function statusHtml(string $status): string
    {
        $color = match ($status) {
            'Pending' => 'warning',
            'Success' => 'success',
            'Canceled' => 'danger',
            default => 'secondary',
        };

        return '<span class="badge rounded-pill bg-'.$color.' bg-gradient">'
            .htmlspecialchars(strtoupper($status), ENT_QUOTES, 'UTF-8')
            .'</span>';
    }

    /**
     * Field aman eksplisit untuk halaman manual. Respons gateway mentah
     * tidak pernah dikirim.
     *
     * @return array<string, mixed>
     */
    private function safeDeposit(Deposit $deposit): array
    {
        return [
            'id' => $deposit->id,
            'deposit_method_id' => $deposit->deposit_method_id,
            'amount' => $deposit->amount,
            'balance' => $deposit->balance,
            'status' => $deposit->status,
            'status_html' => $this->statusHtml((string) $deposit->status),
            'reference' => $deposit->reference,
            'phone_number' => $deposit->phone_number,
            'created_at' => $deposit->created_at,
            'updated_at' => $deposit->updated_at,
            'can_confirm' => $deposit->status === 'Pending' && $this->canConfirm($deposit),
            'method' => $deposit->method ? [
                'id' => $deposit->method->id,
                'name' => $deposit->method->name,
                'category' => $deposit->method->category,
                'description' => $deposit->method->description,
                'type' => $deposit->method->type,
            ] : null,
        ];
    }

    private function canConfirm(Deposit $deposit): bool
    {
        $method = $deposit->method;

        return $method !== null
            && (int) $method->status === 1
            && strtolower(trim((string) $method->type)) === 'auto'
            && $this->methodSupportsMutationCheck((string) $method->name);
    }

    private function formatAmount(float $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }
}
