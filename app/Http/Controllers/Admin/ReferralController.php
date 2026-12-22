<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\UserRefferal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin referral — port CI admin/Refferal@index (read-only).
 *
 * Join CI: user a pada user_refferal.user_id (alias `refferal`) dan user b
 * pada user_refferal.user_refferal_id (alias `username`). Di sini kedua
 * sisi diberi nama jelas (referrer/referred) dan alias CI tetap dikirim
 * sebagai `refferal`/`username` untuk paritas. Hanya field aman: id kedua
 * user, username kedua sisi, dan timestamp. LEFT JOIN agar baris dengan
 * user terhapus tetap tampil (CI memakai LEFT juga).
 *
 * Otorisasi route (auth:admin + level owner, seperti CI) diwiring mandor.
 */
class ReferralController extends Controller
{
    use AuthorizesAdminOwner;

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));
        $userId = trim((string) $request->query('user_id', ''));
        $referredId = trim((string) $request->query('referred_id', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $referralsQuery = UserRefferal::query()
            ->leftJoin('user as a', 'a.id', '=', 'user_refferal.user_id')
            ->leftJoin('user as b', 'b.id', '=', 'user_refferal.user_refferal_id')
            ->when($userId !== '' && ctype_digit($userId), fn ($query) => $query->where('user_refferal.user_id', (int) $userId))
            ->when($referredId !== '' && ctype_digit($referredId), fn ($query) => $query->where('user_refferal.user_refferal_id', (int) $referredId))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('a.username', 'like', '%'.$search.'%')
                        ->orWhere('b.username', 'like', '%'.$search.'%');
                });
            })
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1, fn ($query) => $query->where('user_refferal.created_at', '>=', $dateFrom.' 00:00:00'))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1, fn ($query) => $query->where('user_refferal.created_at', '<=', $dateTo.' 23:59:59'));

        $referrals = $this->applyTableSort($referralsQuery, $request, 'id', 'desc', 'user_refferal', [
            'referrer' => 'a.username',
            'referred' => 'b.username',
        ])
            ->select([
                'user_refferal.id', 'user_refferal.user_id',
                'user_refferal.user_refferal_id',
                'a.username as referrer_username', 'b.username as referred_username',
                'user_refferal.created_at', 'user_refferal.updated_at',
            ])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (UserRefferal $referral): array => [
                'id' => (int) $referral->id,
                'user_id' => (int) $referral->user_id,
                'user_refferal_id' => (int) $referral->user_refferal_id,
                'referrer_username' => $referral->getAttribute('referrer_username'),
                'referred_username' => $referral->getAttribute('referred_username'),
                // Alias persis select CI (a.username AS refferal,
                // b.username AS username) untuk paritas nama field.
                'refferal' => $referral->getAttribute('referrer_username'),
                'username' => $referral->getAttribute('referred_username'),
                'created_at' => $referral->created_at,
                'updated_at' => $referral->updated_at,
            ]);

        return Inertia::render('admin/referrals/Index', [
            'referrals' => $referrals,
            'filters' => [
                'search' => $search,
                'user_id' => $userId,
                'referred_id' => $referredId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }
}
