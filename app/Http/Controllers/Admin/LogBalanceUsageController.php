<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\LogBalanceUsage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin log penggunaan saldo — port CI admin/Log_balance_usage@index
 * (read-only). Filter sederhana user_id/type/category (+ search bebas
 * username/deskripsi) dengan pagination Laravel. Widget ringkasan
 * plus/minus CI tidak diporting (di luar brief).
 */
class LogBalanceUsageController extends Controller
{
    use AuthorizesAdminOwner;

    /** Nilai type yang dikenal (plus/minus) pada log_balance_usage. */
    public const TYPES = ['plus', 'minus'];

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $userId = trim((string) $request->query('user_id', ''));
        $type = (string) $request->query('type', '');
        $category = trim((string) $request->query('category', ''));
        $search = trim((string) $request->query('search', ''));

        $logsQuery = LogBalanceUsage::query()
            ->leftJoin('user as u', 'u.id', '=', 'log_balance_usage.user_id')
            ->when($userId !== '' && ctype_digit($userId), fn ($query) => $query->where('log_balance_usage.user_id', (int) $userId))
            ->when(in_array($type, self::TYPES, true), fn ($query) => $query->where('log_balance_usage.type', $type))
            ->when($category !== '', fn ($query) => $query->where('log_balance_usage.category', 'like', '%'.$category.'%'))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('u.username', 'like', '%'.$search.'%')
                        ->orWhere('log_balance_usage.description', 'like', '%'.$search.'%');
                });
            });

        $logs = $this->applyTableSort($logsQuery, $request, 'id', 'desc', 'log_balance_usage', [
            'username' => 'u.username',
        ])
            ->select([
                'log_balance_usage.id', 'log_balance_usage.user_id', 'u.username',
                'log_balance_usage.type', 'log_balance_usage.category',
                'log_balance_usage.amount', 'log_balance_usage.beginning_balance',
                'log_balance_usage.last_balance', 'log_balance_usage.description',
                'log_balance_usage.created_at',
            ])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (LogBalanceUsage $log): array => [
                'id' => (int) $log->id,
                'user_id' => (int) $log->user_id,
                'username' => $log->getAttribute('username'),
                'type' => $log->type,
                'category' => $log->category,
                'amount' => (float) $log->amount,
                'beginning_balance' => (float) $log->beginning_balance,
                'last_balance' => (float) $log->last_balance,
                'description' => $log->description,
                'created_at' => $log->created_at,
            ]);

        return Inertia::render('admin/balance-logs/Index', [
            'logs' => $logs,
            'filters' => [
                'user_id' => $userId,
                'type' => $type,
                'category' => $category,
                'search' => $search,
            ],
            'types' => self::TYPES,
        ]);
    }
}
