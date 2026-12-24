<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Services\Payment\DepositCompletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin deposit — port CI admin/Deposit (index, detail, confirm, status,
 * delete; report/filter sesi tidak diporting).
 *
 * Konfirmasi/kredit saldo SELALU lewat DepositCompletionService
 * (completeByReference/cancelByReference dengan gateway '' = lookup
 * reference saja), persis jalur callback gateway: transisi Pending ->
 * Success/Canceled idempoten, kredit + log_balance_usage + bonus referral
 * dilakukan service dalam satu transaksi. Tidak ada kredit manual di sini.
 *
 * updateStatus dibatasi: deposit final tidak bisa diubah-ubah (CI status()
 * juga hanya menerima deposit Pending); status 'Pending' pada deposit yang
 * masih Pending = no-op info. CI status() lama tidak mengkredit saat
 * Success — di sini Success sengaja dialihkan ke jalur confirm (brief).
 *
 * Field aman: reference, payment_gateway, payment_gateway_response, dan
 * payment_gateway_callback tidak pernah dikirim ke React (dipakai hanya
 * di server untuk memanggil service).
 */
class DepositController extends Controller
{
    use AuthorizesAdminOwner;

    /** Daftar status persis CI admin/Deposit::index()/confirm()/status(). */
    public const STATUSES = ['Pending', 'Success', 'Canceled'];

    private const INDEX_PATH = '/admin/deposit';

    public function __construct(
        private readonly DepositCompletionService $depositCompletionService,
    ) {
    }

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('search', ''));

        $depositsQuery = Deposit::query()
            ->leftJoin('user as u', 'u.id', '=', 'deposit.user_id')
            ->leftJoin('deposit_method as m', 'm.id', '=', 'deposit.deposit_method_id')
            ->when($status !== '', fn ($query) => $query->where('deposit.status', $status))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    if (ctype_digit($search)) {
                        $query->where('deposit.id', (int) $search);
                    }
                    $query->orWhere('u.username', 'like', '%'.$search.'%')
                        ->orWhere('m.name', 'like', '%'.$search.'%');
                });
            });

        $deposits = $this->applyTableSort($depositsQuery, $request, 'id', 'desc', 'deposit', [
            'username' => 'u.username',
            'deposit_method_name' => 'm.name',
        ])
            ->select([
                'deposit.id', 'deposit.user_id', 'u.username',
                'deposit.deposit_method_id', 'm.name as deposit_method_name',
                'deposit.amount', 'deposit.balance', 'deposit.status',
                'deposit.phone_number', 'deposit.created_at', 'deposit.updated_at',
            ])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Deposit $deposit): array => $this->safeDeposit($deposit));

        return Inertia::render('admin/deposits/Index', [
            'deposits' => $deposits,
            'filters' => [
                'status' => $status,
                'search' => $search,
            ],
            'statuses' => self::STATUSES,
        ]);
    }

    public function show(Request $request, $id): InertiaResponse|JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $deposit = Deposit::query()
            ->leftJoin('user as u', 'u.id', '=', 'deposit.user_id')
            ->leftJoin('deposit_method as m', 'm.id', '=', 'deposit.deposit_method_id')
            ->where('deposit.id', $id)
            ->select([
                'deposit.id', 'deposit.user_id', 'u.username',
                'deposit.deposit_method_id', 'm.name as deposit_method_name',
                'deposit.amount', 'deposit.balance', 'deposit.status',
                'deposit.phone_number', 'deposit.created_at', 'deposit.updated_at',
            ])
            ->first();

        abort_if($deposit === null, 404);

        $data = [
            'deposit' => $this->safeDeposit($deposit),
            'statuses' => self::STATUSES,
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('admin/deposits/Show', $data);
    }

    /**
     * Konfirmasi manual admin (CI confirm Success). Hanya deposit Pending
     * yang diproses lewat service; deposit final dibalas info tanpa
     * memanggil service (tidak ada kredit ganda).
     */
    public function confirm(Request $request, $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $this->isJsonActionRequest($request)
                ? $this->actionError($request, 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.', 403)
                : $denied;
        }

        $deposit = Deposit::query()->findOrFail($id);

        if ($deposit->status !== 'Pending') {
            return $this->actionSuccess($request, 'Deposit #'.$deposit->id.' sudah '.$deposit->status.'; tidak ada perubahan.');
        }

        return $this->complete($request, $deposit);
    }

    public function updateStatus(Request $request, $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $this->isJsonActionRequest($request)
                ? $this->actionError($request, 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.', 403)
                : $denied;
        }

        $deposit = Deposit::query()->findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', self::STATUSES)],
        ], [
            'status.required' => 'Status wajib diisi.',
            'status.in' => 'Status tidak valid.',
        ]);

        $requested = $validated['status'];

        if ($deposit->status !== 'Pending') {
            if ($requested === $deposit->status) {
                return $this->actionSuccess($request, 'Deposit #'.$deposit->id.' sudah '.$deposit->status.'; tidak ada perubahan.');
            }

            return $this->actionError($request, 'Deposit #'.$deposit->id.' sudah final ('.$deposit->status.') dan tidak bisa diubah.');
        }

        return match ($requested) {
            'Success' => $this->complete($request, $deposit),
            'Canceled' => $this->cancel($request, $deposit),
            default => $this->actionSuccess($request, 'Deposit #'.$deposit->id.' tetap Pending.'),
        };
    }

    public function destroy(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $deposit = Deposit::query()->findOrFail($id);
        $deposit->delete();

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', 'Data #'.$id.' berhasil dihapus.');
    }

    /** Pending -> Success lewat service penyelesaian (jalur callback). */
    private function complete(Request $request, Deposit $deposit): RedirectResponse|JsonResponse
    {
        $reference = trim((string) ($deposit->reference ?? ''));

        if ($reference === '') {
            return $this->actionError($request, 'Referensi deposit kosong; konfirmasi gagal.');
        }

        $completed = $this->depositCompletionService->completeByReference(
            $reference,
            '',
            $this->adminRawMarker($request, $deposit, 'admin_confirm'),
            (float) $deposit->amount,
        );

        if (! $completed) {
            return $this->actionError($request, 'Konfirmasi deposit gagal; deposit tidak berubah.');
        }

        return $this->actionSuccess($request, 'Konfirmasi deposit berhasil! Deposit #'.$deposit->id.' Success.');
    }

    /** Pending -> Canceled lewat service penyelesaian (jalur callback). */
    private function cancel(Request $request, Deposit $deposit): RedirectResponse|JsonResponse
    {
        $reference = trim((string) ($deposit->reference ?? ''));

        if ($reference === '') {
            return $this->actionError($request, 'Referensi deposit kosong; pembatalan gagal.');
        }

        $canceled = $this->depositCompletionService->cancelByReference(
            $reference,
            '',
            $this->adminRawMarker($request, $deposit, 'admin_cancel'),
            (float) $deposit->amount,
        );

        if (! $canceled) {
            return $this->actionError($request, 'Pembatalan deposit gagal; deposit tidak berubah.');
        }

        return $this->actionSuccess($request, 'Deposit #'.$deposit->id.' berhasil dibatalkan.');
    }

    /**
     * Request JSON murni mendapat JSON; request Inertia (header X-Inertia)
     * tetap redirect + flash walau menerima Accept JSON.
     */
    private function isJsonActionRequest(Request $request): bool
    {
        return ($request->wantsJson() || $request->expectsJson())
            && ! $request->headers->has('X-Inertia');
    }

    private function actionSuccess(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($this->isJsonActionRequest($request)) {
            return response()->json([
                'status' => true,
                'message' => $message,
            ]);
        }

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', $message);
    }

    private function actionError(Request $request, string $message, int $status = 422): RedirectResponse|JsonResponse
    {
        if ($this->isJsonActionRequest($request)) {
            return response()->json([
                'status' => false,
                'message' => $message,
            ], $status);
        }

        return back(fallback: self::INDEX_PATH)
            ->with('responseError', $message);
    }

    /** Raw callback penanda admin yang disimpan service ke deposit. */
    private function adminRawMarker(Request $request, Deposit $deposit, string $event): string
    {
        $admin = $request->user('admin');

        return (string) json_encode([
            'event' => $event,
            'deposit_id' => (int) $deposit->id,
            'admin_id' => $admin !== null ? (int) $admin->getKey() : null,
            'at' => now()->toDateTimeString(),
        ]);
    }

    /**
     * Field aman eksplisit ke React (tanpa reference/gateway/response).
     *
     * @return array<string, mixed>
     */
    private function safeDeposit(Deposit $deposit): array
    {
        return [
            'id' => (int) $deposit->id,
            'user_id' => (int) $deposit->user_id,
            'username' => $deposit->getAttribute('username'),
            'deposit_method_id' => (int) $deposit->deposit_method_id,
            'deposit_method_name' => $deposit->getAttribute('deposit_method_name'),
            'amount' => (float) $deposit->amount,
            'balance' => (float) $deposit->balance,
            'status' => $deposit->status,
            'phone_number' => $deposit->phone_number,
            'created_at' => $deposit->created_at,
            'updated_at' => $deposit->updated_at,
        ];
    }
}
