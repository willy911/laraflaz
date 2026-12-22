<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\LogLoginUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin log login pengguna — port CI admin/Log_login_user@index (read-only).
 *
 * CI memakai INNER JOIN ke tabel user; di sini LEFT JOIN agar baris log
 * yatim (user terhapus) tetap tampil tanpa username. Filter sederhana:
 * user_id, search (username/IP), rentang tanggal created_at. Hanya field
 * aman eksplisit yang dikirim.
 *
 * Otorisasi route (auth:admin + level owner, seperti CI) diwiring mandor.
 */
class LogLoginUserController extends Controller
{
    use AuthorizesAdminOwner;

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $userId = trim((string) $request->query('user_id', ''));
        $search = trim((string) $request->query('search', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $logsQuery = LogLoginUser::query()
            ->leftJoin('user as u', 'u.id', '=', 'log_login_user.user_id')
            ->when($userId !== '' && ctype_digit($userId), fn ($query) => $query->where('log_login_user.user_id', (int) $userId))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('u.username', 'like', '%'.$search.'%')
                        ->orWhere('log_login_user.ip_address', 'like', '%'.$search.'%');
                });
            })
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1, fn ($query) => $query->where('log_login_user.created_at', '>=', $dateFrom.' 00:00:00'))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1, fn ($query) => $query->where('log_login_user.created_at', '<=', $dateTo.' 23:59:59'));

        $logs = $this->applyTableSort($logsQuery, $request, 'id', 'desc', 'log_login_user', [
            'pengguna' => 'u.username',
            'username' => 'u.username',
        ])
            ->select([
                'log_login_user.id', 'log_login_user.user_id', 'u.username',
                'log_login_user.ip_address', 'log_login_user.user_agent',
                'log_login_user.created_at',
            ])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (LogLoginUser $log): array => [
                'id' => (int) $log->id,
                'user_id' => (int) $log->user_id,
                'username' => $log->getAttribute('username'),
                'ip_address' => $log->ip_address,
                'user_agent' => $log->user_agent,
                'created_at' => $log->created_at,
            ]);

        return Inertia::render('admin/login-user-logs/Index', [
            'logs' => $logs,
            'filters' => [
                'user_id' => $userId,
                'search' => $search,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }
}
