<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Models\LogBalanceUsage;
use App\Models\User;
use App\Models\UserRefferal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin Kirim Saldo (direct deposit) — port CI admin/Deposit::direct().
 *
 * GET  /admin/deposit/direct  -> halaman mandiri (admin/deposits/Direct)
 * POST /admin/deposit/direct  -> kirim saldo langsung ke pengguna
 *
 * Semantik legacy dipertahankan:
 *  - Validasi user & deposit_method harus ada di DB; amount numeric > 0.
 *  - Dalam satu transaksi: insert deposit Success (amount = balance),
 *    cari user_refferal dengan user_refferal_id = user.id (quirk CI),
 *    kredit bonus referral dari website_config.bonus_refferal, lalu
 *    kredit user target. Masing-masing kredit menulis log_balance_usage.
 *  - Reference diisi karena kolom reference NOT NULL di skema Laravel
 *    (CI tidak mengisinya); format mengikuti StaffController::transfer.
 *  - Baris user yang terlibat dikunci (lockForUpdate) dengan urutan id
 *    menaik agar saldo aman dan terhindar dari deadlock.
 */
class DirectDepositController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_PATH = '/admin/deposit/direct';

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $users = User::query()
            ->orderBy('username')
            ->get(['id', 'username', 'full_name', 'balance'])
            ->map(static fn (User $user): array => [
                'id' => (int) $user->id,
                'username' => (string) $user->username,
                'full_name' => (string) $user->full_name,
                'balance' => (float) $user->balance,
            ])
            ->values()
            ->all();

        $depositMethods = DepositMethod::query()
            ->where('type', 'direct')
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (DepositMethod $method): array => [
                'id' => (int) $method->id,
                'name' => (string) $method->name,
            ])
            ->values()
            ->all();

        return Inertia::render('admin/deposits/Direct', [
            'users' => $users,
            'depositMethods' => $depositMethods,
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'user' => ['required', 'integer', Rule::exists('user', 'id')],
            'deposit_method' => [
                'required',
                'integer',
                Rule::exists('deposit_method', 'id')
                    ->where('type', 'direct')
                    ->where('status', 1),
            ],
            'amount' => ['required', 'numeric', 'gt:0'],
        ], [
            'user.required' => 'Pengguna wajib dipilih.',
            'user.integer' => 'Pengguna tidak di temukan.',
            'user.exists' => 'Pengguna tidak di temukan.',
            'deposit_method.required' => 'Metode Deposit wajib dipilih.',
            'deposit_method.integer' => 'Metode Deposit tidak tersedia.',
            'deposit_method.exists' => 'Metode Deposit tidak tersedia.',
            'amount.required' => 'Jumlah wajib diisi.',
            'amount.numeric' => 'Jumlah harus berupa angka.',
            'amount.gt' => 'Jumlah harus lebih dari 0.',
        ]);

        $userId = (int) $validated['user'];
        $methodId = (int) $validated['deposit_method'];
        $amount = (float) $validated['amount'];
        $now = now()->format('Y-m-d H:i:s');

        $result = DB::transaction(function () use ($userId, $methodId, $amount, $now): array {
            // Quirk legacy CI admin/Deposit::direct(): baris referral dicari
            // dengan user_refferal_id = user.id (bukan id deposit).
            $referralRow = UserRefferal::query()
                ->where('user_refferal_id', $userId)
                ->first();

            $referrerId = $referralRow !== null ? (int) $referralRow->user_id : null;

            $lockIds = array_values(array_unique(array_filter(
                [$userId, $referrerId],
                static fn (?int $id): bool => $id !== null && $id > 0,
            )));
            sort($lockIds);

            $lockedUsers = $lockIds === []
                ? collect()
                : User::query()
                    ->whereIn('id', $lockIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy(static fn (User $user): int => (int) $user->id);

            $user = $lockedUsers->get($userId);

            if (! $user instanceof User) {
                throw ValidationException::withMessages([
                    'user' => 'Pengguna tidak di temukan.',
                ]);
            }

            $deposit = Deposit::query()->create([
                'user_id' => $user->id,
                'deposit_method_id' => $methodId,
                'amount' => $amount,
                'balance' => $amount,
                'status' => 'Success',
                'phone_number' => null,
                // Kolom reference NOT NULL di skema Laravel; CI tidak mengisinya.
                'reference' => 'TRF-'.Str::upper(Str::random(20)),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $bonusPercent = (int) (DB::table('website_config')
                ->where('name', 'bonus_refferal')
                ->value('value') ?? 0);

            // --- Bonus referral dulu (urutan CI) ---
            if ($referralRow !== null && $referrerId !== null) {
                $referrer = $lockedUsers->get($referrerId);

                if ($referrer instanceof User) {
                    $bonusAmount = $amount * $bonusPercent / 100;
                    $referralBeginning = (float) $referrer->balance;
                    $referralLast = $referralBeginning + $bonusAmount;

                    $referrer->forceFill(['balance' => $referralLast])->save();

                    LogBalanceUsage::query()->create([
                        'user_id' => $referrer->id,
                        'type' => 'plus',
                        'category' => 'refferal',
                        'amount' => $bonusAmount,
                        'beginning_balance' => $referralBeginning,
                        'last_balance' => $referralLast,
                        'description' => 'Bonus refferal dari #'.$user->username.'.',
                        'created_at' => $now,
                    ]);

                    // Bila referrer adalah user target sendiri, muat ulang
                    // saldo agar kredit target tidak menimpa bonus referral.
                    if ((int) $referrer->id === (int) $user->id) {
                        $user->refresh();
                    }
                }
            }

            // --- Kredit user target + log deposit ---
            $beginningBalance = (float) $user->balance;
            $lastBalance = $beginningBalance + $amount;

            $user->forceFill(['balance' => $lastBalance])->save();

            LogBalanceUsage::query()->create([
                'user_id' => $user->id,
                'type' => 'plus',
                'category' => 'deposit',
                'amount' => $amount,
                'beginning_balance' => $beginningBalance,
                'last_balance' => $lastBalance,
                'description' => 'Deposit #'.$deposit->id.'.',
                'created_at' => $now,
            ]);

            return [
                'username' => (string) $user->username,
                'amount' => $amount,
            ];
        });

        $message = 'Pengguna: '.$result['username'].' - Jumlah: Rp '.number_format($result['amount'], 0, ',', '.');

        if ($request->expectsJson()) {
            return response()->json([
                'result' => true,
                'type' => 'alert',
                'msg' => $message,
                'redirect_url' => url(self::INDEX_PATH),
            ]);
        }

        return redirect(self::INDEX_PATH)->with('responseSuccess', $message);
    }
}
