<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Halaman admin Hall of Fame (padanan CI admin/User::hof).
 *
 * Hanya admin level `owner`; level lain di-redirect ke /admin dengan flash
 * error seperti OrderReportController. Menampilkan 10 pengguna teratas untuk
 * pesanan sukses dan deposit sukses pada rentang tanggal `start`-`end`
 * (default awal s.d. akhir bulan berjalan), hanya user berstatus aktif.
 */
class HallOfFameController extends Controller
{
    private const DATE_FORMAT = 'Y-m-d';

    private const LEADERBOARD_LIMIT = 10;

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        $admin = $request->user('admin') ?? Auth::guard('admin')->user();

        if ($admin?->level !== 'owner') {
            return redirect('/admin')
                ->with('responseError', 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.');
        }

        [$start, $end] = $this->resolveRange($request);

        $rangeStart = $start.' 00:00:00';
        $rangeEndExclusive = Carbon::createFromFormat(self::DATE_FORMAT, $end)
            ->addDay()
            ->format(self::DATE_FORMAT).' 00:00:00';

        return Inertia::render('admin/hall-of-fame/Index', [
            'order' => $this->leaderboard('order_list', 'price', $rangeStart, $rangeEndExclusive),
            'deposit' => $this->leaderboard('deposit', 'balance', $rangeStart, $rangeEndExclusive),
            'start' => $start,
            'end' => $end,
            'filters' => [
                'start' => $start,
                'end' => $end,
            ],
        ]);
    }

    /**
     * @return list<array{username: string, rupiah: float, total: int}>
     */
    private function leaderboard(string $table, string $amountColumn, string $rangeStart, string $rangeEndExclusive): array
    {
        return DB::table('user')
            ->join($table, $table.'.user_id', '=', 'user.id')
            ->where('user.status', 1)
            ->where($table.'.status', 'Success')
            ->where($table.'.created_at', '>=', $rangeStart)
            ->where($table.'.created_at', '<', $rangeEndExclusive)
            ->select('user.username')
            ->selectRaw('SUM('.$table.'.'.$amountColumn.') AS rupiah')
            ->selectRaw('COUNT('.$table.'.'.$amountColumn.') AS total')
            ->groupBy('user.id', 'user.username')
            ->orderByDesc('rupiah')
            ->orderByDesc('total')
            ->limit(self::LEADERBOARD_LIMIT)
            ->get()
            ->map(fn ($row) => [
                'username' => (string) $row->username,
                'rupiah' => (float) $row->rupiah,
                'total' => (int) $row->total,
            ])
            ->all();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveRange(Request $request): array
    {
        $start = $this->parseDate($request->query('start'));
        $end = $this->parseDate($request->query('end'));

        if ($start === null || $end === null) {
            return [now()->format('Y-m-01'), now()->format('Y-m-t')];
        }

        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        return [$start, $end];
    }

    private function parseDate(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();

        if ($date === false) {
            return null;
        }

        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $date->format(self::DATE_FORMAT) === $value ? $value : null;
    }
}
