<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\LogBalanceUsage;
use App\Models\LogLoginUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Halaman log milik user login — port CI `User::log_login()` dan
 * `User::log_balance_usage()` (halaman terpisah dari /user/settings).
 *
 * Kontrak:
 * - /user/log-login (alias /user/log_login) -> komponen
 *   `user/profile/login-logs`, hanya baris log_login_user milik user login.
 * - /user/log-balance-usage (alias /user/log_balance_usage) -> komponen
 *   `user/profile/balance-logs`, hanya baris log_balance_usage milik user.
 *
 * Filter mengikuti CI: rows (10/25/50/100, default 10), search trim
 * (login: id/ip_address/user_agent; balance: amount/beginning_balance/
 * last_balance) dalam grup OR yang dibungkus closure agar tidak bocor ke
 * filter lain, rentang tanggal created_at inklusif (fallback 2000-01-01
 * s.d. akhir bulan berjalan bila kedua tanggal tidak valid/terbalik),
 * serta category balance yang hanya berlaku bila ada di map CI.
 *
 * Semua query memakai binding Laravel (tanpa interpolasi raw) dan hanya
 * mengirim allowlist field aman (tanpa user_id/data sensitif user).
 */
class AccountLogController extends Controller
{
    /** @var array<int, int> Opsi baris CI `User::log_*`. */
    private const ROWS_OPTIONS = [10, 25, 50, 100];

    private const PER_PAGE_DEFAULT = 10;

    /** @var array<string, string> Map kategori CI (kunci = nilai DB, nilai = label). */
    private const CATEGORIES = [
        'place order' => 'PLACE ORDER',
        'deposit' => 'DEPOSIT',
        'refund order' => 'REFUND ORDER',
        'refferal' => 'REFFERAL',
    ];

    private const DEFAULT_START_DATE = '2000-01-01';

    public function loginLogs(Request $request): InertiaResponse
    {
        $userId = $this->authenticatedUserId($request);
        $rows = $this->perPage($request->query('rows'));
        $search = trim((string) $request->query('search', ''));
        $startDate = trim((string) $request->query('start_date', ''));
        $endDate = trim((string) $request->query('end_date', ''));
        [$start, $end] = $this->dateRange($startDate, $endDate);

        $query = LogLoginUser::query()
            ->select(['id', 'ip_address', 'user_agent', 'created_at'])
            ->where('user_id', $userId)
            ->whereDate('created_at', '>=', $start)
            ->whereDate('created_at', '<=', $end)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function (Builder $inner) use ($like): void {
                    $inner->where('id', 'like', $like)
                        ->orWhere('ip_address', 'like', $like)
                        ->orWhere('user_agent', 'like', $like);
                });
            });

        $this->applyTableSort($query, $request, 'id', 'desc', 'log_login_user');

        $logs = $query
            ->paginate($rows)
            ->withQueryString()
            ->through(fn (LogLoginUser $log): array => [
                'id' => (int) $log->id,
                'ip_address' => $log->ip_address !== null ? (string) $log->ip_address : null,
                'user_agent' => $log->user_agent !== null ? (string) $log->user_agent : null,
                'created_at' => $log->created_at,
            ]);

        return Inertia::render('user/profile/login-logs', [
            'logs' => $logs,
            'filters' => [
                'rows' => (string) $rows,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'search' => $search,
            ],
            'rowsOptions' => self::ROWS_OPTIONS,
        ]);
    }

    public function balanceLogs(Request $request): InertiaResponse
    {
        $userId = $this->authenticatedUserId($request);
        $rows = $this->perPage($request->query('rows'));
        $search = trim((string) $request->query('search', ''));
        $category = trim((string) $request->query('category', ''));
        $startDate = trim((string) $request->query('start_date', ''));
        $endDate = trim((string) $request->query('end_date', ''));
        [$start, $end] = $this->dateRange($startDate, $endDate);

        $query = LogBalanceUsage::query()
            ->select([
                'id', 'type', 'category', 'amount', 'beginning_balance',
                'last_balance', 'description', 'created_at',
            ])
            ->where('user_id', $userId)
            ->whereDate('created_at', '>=', $start)
            ->whereDate('created_at', '<=', $end)
            ->when(
                array_key_exists($category, self::CATEGORIES),
                fn (Builder $query) => $query->where('category', $category)
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function (Builder $inner) use ($like): void {
                    $inner->where('amount', 'like', $like)
                        ->orWhere('beginning_balance', 'like', $like)
                        ->orWhere('last_balance', 'like', $like);
                });
            });

        $this->applyTableSort($query, $request, 'id', 'desc', 'log_balance_usage');

        $logs = $query
            ->paginate($rows)
            ->withQueryString()
            ->through(fn (LogBalanceUsage $log): array => [
                'id' => (int) $log->id,
                'type' => $log->type,
                'category' => $log->category,
                'amount' => (float) $log->amount,
                'beginning_balance' => (float) $log->beginning_balance,
                'last_balance' => (float) $log->last_balance,
                'description' => $log->description,
                'created_at' => $log->created_at,
            ]);

        return Inertia::render('user/profile/balance-logs', [
            'logs' => $logs,
            'filters' => [
                'rows' => (string) $rows,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'search' => $search,
                'category' => $category,
            ],
            'rowsOptions' => self::ROWS_OPTIONS,
            'categories' => self::CATEGORIES,
        ]);
    }

    private function authenticatedUserId(Request $request): int
    {
        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        return (int) $user->getKey();
    }

    private function perPage(mixed $value): int
    {
        $raw = is_scalar($value) ? (string) $value : '';

        return in_array($raw, array_map('strval', self::ROWS_OPTIONS), true)
            ? (int) $raw
            : self::PER_PAGE_DEFAULT;
    }

    /**
     * Rentang tanggal efektif: pakai query hanya bila keduanya valid
     * YYYY-MM-DD dan start <= end; selain itu fallback CI
     * 2000-01-01 s.d. akhir bulan berjalan.
     *
     * @return array{0: string, 1: string}
     */
    private function dateRange(string $startQuery, string $endQuery): array
    {
        if (
            $this->isValidDate($startQuery)
            && $this->isValidDate($endQuery)
            && $startQuery <= $endQuery
        ) {
            return [$startQuery, $endQuery];
        }

        return [self::DEFAULT_START_DATE, date('Y-m-t')];
    }

    private function isValidDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
