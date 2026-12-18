<?php

namespace App\Http\Controllers\Callback;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Services\Deposit\DepositCreationException;
use App\Services\Deposit\DepositCreationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Pembuatan transaksi deposit Paydisini — jalur terpisah dari callback.
 *
 * CATATAN KONTRAK CI (dibaca dari sumber, bukan asumsi):
 *  - application/controllers/Paydisini.php::paydisini() di CI ternyata
 *    adalah penerima CALLBACK (POST key/unique_code/status/signature),
 *    bukan pembuatan transaksi. Penerimaan callback itu sudah dialihkan
 *    ke GatewayCallbackController (paydisiniCallback/notifPaydisini) dan
 *    TIDAK diduplikasi di sini.
 *  - Pembuatan transaksi Paydisini di CI hidup di
 *    application/controllers/request/Deposit.php::new() cabang
 *    payment_gateway == 'paydisini' (POST form ke FlazPay Snap:
 *    mid/client_id/client_secret/action=new/unique_code/service/amount/
 *    note/type_fee/phone_number/return_url/signature, signature
 *    md5(client_id.client_secret.merchant_id.unique.service.amount.'new'),
 *    kredensial dari website_config flazpay_*). Respons sukses CI:
 *    JSON {result:true, type:'alert', msg:'Deposit berhasil dibuat!',
 *    redirect_url:<data.redirect_url gateway | base_url deposit/invoice/id>}.
 *    Respons gagal: JSON {result:false, type:'alert'|'form-validation', msg:...}
 *    dengan HTTP 200.
 *
 * Karena itu controller ini mendelegasikan pembuatan deposit ke
 * DepositCreationService (semantiknya membuat deposit), yang memanggil
 * gateway sesuai payment_gateway metode. Controller ini sendiri TIDAK
 * memanggil Http:: sama sekali.
 *
 * Parameter create():
 *  - method_id (alias CI: method) — id deposit_method aktif non-direct.
 *  - amount — nominal deposit (>= min_deposit metode).
 *  - phone_number (nullable) — nomor pengirim, meniru CI.
 *  - deposit_id (opsional) — bila diberikan, deposit Pending yang sudah
 *    ada milik user yang login diteruskan ke DepositCreationService
 *    dengan metode+nominal deposit tersebut (validasi kepemilikan;
 *    gerbang limit-Pending service menolak sebelum HTTP gateway).
 */
class PaydisiniCreateController extends Controller
{
    public function __construct(
        private readonly DepositCreationService $depositCreationService,
    ) {
    }

    public function create(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            // CI Deposit::new mewajibkan login (cookie smm_login); di sini
            // cukup dibalas JSON gagal ala CI tanpa HTTP apa pun.
            return response()->json([
                'result' => false,
                'type' => 'alert',
                'msg' => 'Silakan login terlebih dahulu.',
            ], 200);
        }

        $depositId = $request->input('deposit_id');

        if ($depositId !== null && $depositId !== '' && is_numeric($depositId)) {
            return $this->createForExistingDeposit($request, (int) $depositId);
        }

        $methodId = $request->input('method_id', $request->input('method'));
        $amount = $request->input('amount');
        $phoneNumber = $request->input('phone_number');

        $errors = [];

        if ($methodId === null || $methodId === '' || ! is_numeric($methodId)) {
            $errors['method'] = ['Metode Deposit wajib diisi.'];
        }

        if ($amount === null || $amount === '' || ! is_numeric($amount)) {
            $errors['amount'] = ['Jumlah Deposit wajib diisi.'];
        }

        if ($errors !== []) {
            return response()->json([
                'result' => false,
                'type' => 'form-validation',
                'msg' => $errors,
            ], 200);
        }

        try {
            $result = $this->depositCreationService->create($user, [
                'method_id' => (int) $methodId,
                'amount' => $amount,
                'phone_number' => $phoneNumber !== null && $phoneNumber !== ''
                    ? (string) $phoneNumber
                    : null,
            ]);
        } catch (DepositCreationException $e) {
            return response()->json([
                'result' => false,
                'type' => 'alert',
                'msg' => $e->getMessage(),
            ], 200);
        } catch (Throwable) {
            return response()->json([
                'result' => false,
                'type' => 'alert',
                'msg' => 'Terjadi kesalahan. (CODE A400)',
            ], 200);
        }

        $deposit = $result['deposit'];

        return response()->json([
            'result' => true,
            'type' => 'alert',
            'msg' => 'Deposit berhasil dibuat!',
            'redirect_url' => $result['redirect_url'] ?? url('/deposit/'.$deposit->id.'/invoice'),
            'deposit_id' => $deposit->id,
        ], 200);
    }

    /**
     * Jalur deposit_id: validasi kepemilikan + status Pending, lalu
     * diteruskan ke DepositCreationService dengan metode/nominal deposit
     * lama (gerbang limit-Pending service menolak sebelum ada HTTP
     * gateway).
     */
    private function createForExistingDeposit(Request $request, int $depositId): JsonResponse
    {
        $user = $request->user();

        $deposit = Deposit::query()->whereKey($depositId)->first();

        if (! $deposit) {
            return response()->json([
                'result' => false,
                'type' => 'alert',
                'msg' => 'Deposit tidak ditemukan.',
            ], 200);
        }

        // Validasi kepemilikan: deposit milik user lain ditolak.
        if ((int) $deposit->user_id !== (int) $user->id) {
            return response()->json([
                'result' => false,
                'type' => 'alert',
                'msg' => 'Anda tidak memiliki akses ke deposit ini.',
            ], 200);
        }

        if ((string) $deposit->status !== 'Pending') {
            return response()->json([
                'result' => false,
                'type' => 'alert',
                'msg' => 'Deposit tidak dapat diproses.',
            ], 200);
        }

        try {
            $result = $this->depositCreationService->create($user, [
                'method_id' => (int) $deposit->deposit_method_id,
                'amount' => $deposit->amount,
                'phone_number' => $deposit->phone_number,
            ]);
        } catch (DepositCreationException $e) {
            return response()->json([
                'result' => false,
                'type' => 'alert',
                'msg' => $e->getMessage(),
            ], 200);
        } catch (Throwable) {
            return response()->json([
                'result' => false,
                'type' => 'alert',
                'msg' => 'Terjadi kesalahan. (CODE A400)',
            ], 200);
        }

        $created = $result['deposit'];

        return response()->json([
            'result' => true,
            'type' => 'alert',
            'msg' => 'Deposit berhasil dibuat!',
            'redirect_url' => $result['redirect_url'] ?? url('/deposit/'.$created->id.'/invoice'),
            'deposit_id' => $created->id,
        ], 200);
    }
}
