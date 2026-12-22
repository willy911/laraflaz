<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\LogLoginAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin log login admin — port CI admin/Log_login_admin@index (read-only).
 *
 * CI memakai INNER JOIN ke tabel admin; di sini LEFT JOIN agar baris log
 * yatim (admin terhapus) tetap tampil tanpa username. Filter sederhana:
 * admin_id, search (username/IP), rentang tanggal created_at.
 * Hanya field aman eksplisit yang dikirim (tidak ada kolom secret pada
 * tabel ini; user_agent ditampilkan CI dan dipertahankan).
 *
 * Otorisasi route (auth:admin + level owner, seperti CI) diwiring mandor.
 */
class LogLoginAdminController extends Controller
{
    use AuthorizesAdminOwner;

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $adminId = trim((string) $request->query('admin_id', ''));
        $search = trim((string) $request->query('search', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $logsQuery = LogLoginAdmin::query()
            ->leftJoin('admin as a', 'a.id', '=', 'log_login_admin.admin_id')
            ->when($adminId !== '' && ctype_digit($adminId), fn ($query) => $query->where('log_login_admin.admin_id', (int) $adminId))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('a.username', 'like', '%'.$search.'%')
                        ->orWhere('log_login_admin.ip_address', 'like', '%'.$search.'%');
                });
            })
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1, fn ($query) => $query->where('log_login_admin.created_at', '>=', $dateFrom.' 00:00:00'))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1, fn ($query) => $query->where('log_login_admin.created_at', '<=', $dateTo.' 23:59:59'));

        $logs = $this->applyTableSort($logsQuery, $request, 'id', 'desc', 'log_login_admin', [
            'admin' => 'a.username',
            'username' => 'a.username',
        ])
            ->select([
                'log_login_admin.id', 'log_login_admin.admin_id', 'a.username',
                'log_login_admin.ip_address', 'log_login_admin.user_agent',
                'log_login_admin.created_at',
            ])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (LogLoginAdmin $log): array => [
                'id' => (int) $log->id,
                'admin_id' => (int) $log->admin_id,
                'username' => $log->getAttribute('username'),
                'ip_address' => $log->ip_address,
                'user_agent' => $log->user_agent,
                'created_at' => $log->created_at,
            ]);

        return Inertia::render('admin/login-admin-logs/Index', [
            'logs' => $logs,
            'filters' => [
                'admin_id' => $adminId,
                'search' => $search,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }
}
