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
 * Pembuatan deposit via FlazPay Snap (CI request/Deposit::new cabang
 * FlazPay): user login membuat transaksi baru atau melanjutkan deposit
 * Pending yang sudah ada.
 */
class FlazpayCreateController extends Controller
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
