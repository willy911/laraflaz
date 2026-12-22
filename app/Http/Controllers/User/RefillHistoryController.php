<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\RefillList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Porting CI `Order::refill_history()` (halaman "Riwayat Refill").
 *
 * Sumber data persis wie CI: `refill_list` LEFT JOIN `order_list`
 * (`order_list.id = refill_list.order_id`), difilter `refill_list.user_id`
 * milik user login, urut `refill_list.id DESC`.
 *
 * Deviasi sadar dari CI lama:
 * - Pencarian CI memakai `refill.target` (tabel tak ada) sehingga akan
 *   error; di sini diperbaiki menjadi `refill_list.target` dan wildcard
 *   LIKE di-escape.
 * - Input `rows`/`status` tak valid diabaikan (tanpa filter) alih-alih
 *   redirect keluar, mengikuti pola controller Laravel yang sudah ada.
 *   Opsi yang diterima sama persis dengan CI.
 * - Field provider/internal (`api_id`, `api_refill_id`, `api_log_refill`,
 *   `user_id`) tidak pernah dikirim ke React; hanya field yang ditampilkan
 *   view CI: id refill, id pesanan, service, target, status, created_at.
 */
class RefillHistoryController extends Controller
{
    /** @var array<string, string> Opsi baris CI `Order::refill_history`. */
    private const ROWS_OPTIONS = [
        '10' => '10',
        '25' => '25',
        '50' => '50',
        '100' => '100',
    ];

    /** @var array<string, string> Map status CI (kunci = nilai DB, nilai = label). */
    private const STATUS_OPTIONS = [
        'pending' => 'Pending',
        'processing' => 'Processing',
        'In Progress' => 'Processing',
        'success' => 'Completed',
        'canceled' => 'Canceled',
        'error' => 'Canceled',
        'partial' => 'Partial',
    ];

    private const PER_PAGE_DEFAULT = 10;

    public function index(Request $request): InertiaResponse
    {
        $perPage = $this->perPage($request->query('rows'));
        $status = $this->validStatus($request->query('status'));
        $search = trim((string) $request->query('search', ''));
        $userId = $request->user()?->id ?? Auth::id();

        $query = RefillList::query()
            ->select([
                'refill_list.*',
                'order_list.id as order_id',
            ])
            ->leftJoin('order_list', 'order_list.id', '=', 'refill_list.order_id')
            ->where('refill_list.user_id', $userId)
            ->when(
                $status !== null,
                fn (Builder $query) => $query->where('refill_list.status', $status)
            )
            ->when(
                $search !== '',
                function (Builder $query) use ($search): void {
                    $escaped = addcslashes(strtolower($search), '\\%_');
                    $query->where(function (Builder $inner) use ($escaped): void {
                        $inner->where('refill_list.id', 'like', '%'.$escaped.'%')
                            ->orWhere('refill_list.target', 'like', '%'.$escaped.'%');
                    });
                }
            );

        $this->applyTableSort($query, $request, 'id', 'desc', 'refill_list', [
            'refill_id' => 'refill_list.id',
            'order_id' => 'order_list.id',
        ]);

        $refills = $query
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (RefillList $refill): array => $this->safeRefill($refill));

        return Inertia::render('user/order/refill-history', [
            'refills' => $refills,
            'filters' => [
                'rows' => (string) $perPage,
                'status' => $status ?? '',
                'search' => $search,
            ],
            'rowsOptions' => array_keys(self::ROWS_OPTIONS),
            'statusOptions' => collect(self::STATUS_OPTIONS)
                ->map(fn (string $label, string $value): array => [
                    'value' => $value,
                    'label' => $label,
                ])
                ->values()
                ->all(),
        ]);
    }

    private function perPage(mixed $value): int
    {
        $value = (string) ($value ?? '');

        return array_key_exists($value, self::ROWS_OPTIONS)
            ? (int) $value
            : self::PER_PAGE_DEFAULT;
    }

    private function validStatus(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return array_key_exists($value, self::STATUS_OPTIONS) ? $value : null;
    }

    /**
     * Field aman eksplisit per baris refill (sesuai kolom view CI).
     *
     * @return array{id: int, refill_id: int, order_id: int|null, service: mixed, target: mixed, status: mixed, created_at: mixed}
     */
    private function safeRefill(RefillList $refill): array
    {
        return [
            'id' => (int) $refill->id,
            'refill_id' => (int) $refill->id,
            'order_id' => $refill->order_id !== null ? (int) $refill->order_id : null,
            'service' => $refill->service,
            'target' => $refill->target,
            'status' => $refill->status,
            'created_at' => $refill->created_at,
        ];
    }
}
