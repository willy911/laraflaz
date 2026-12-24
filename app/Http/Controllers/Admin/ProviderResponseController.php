<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\ServiceProviderResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin log respon API provider upstream (read-only).
 *
 * Menampilkan baris `service_provider_responses` dengan filter search/type/
 * status/date range dan sorting server-side. Relasi provider tidak pernah
 * dikirim mentah: payload hanya berisi field eksplisit yang aman (tanpa
 * api_key/secret_key).
 */
class ProviderResponseController extends Controller
{
    use AuthorizesAdminOwner;

    /** @var array<string, string> Nilai type yang dikenal => label tampilan. */
    public const TYPES = [
        'order_cancel_create' => 'Order Cancel',
        'order_refill_create' => 'Order Refill',
    ];

    /** @var array<string, string> Nilai status yang dikenal => label tampilan. */
    public const STATUSES = [
        'success' => 'Success',
        'fail' => 'Fail',
    ];

    /** @var list<string> Kolom yang boleh dipakai untuk sorting. */
    private const SORTABLE_COLUMNS = [
        'id',
        'created_at',
        'type',
        'status',
        'order_id',
        'service_provider_id',
    ];

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $rawType = trim((string) $request->query('type', ''));
        $type = array_key_exists($rawType, self::TYPES) ? $rawType : '';

        $rawStatus = trim((string) $request->query('status', ''));
        $status = array_key_exists($rawStatus, self::STATUSES) ? $rawStatus : '';

        $rawDateFrom = trim((string) $request->query('date_from', ''));
        $dateFrom = $rawDateFrom !== '' && strtotime($rawDateFrom) !== false ? $rawDateFrom : '';

        $rawDateTo = trim((string) $request->query('date_to', ''));
        $dateTo = $rawDateTo !== '' && strtotime($rawDateTo) !== false ? $rawDateTo : '';

        $search = trim((string) $request->query('search', ''));

        // cancel_list di skema fp_test/fp_test_dev tidak punya kolom status;
        // hanya minta kolom itu bila memang ada agar eager load tidak error.
        $cancelColumns = $this->getTableColumns('cancel_list');
        $orderCancelColumns = in_array('status', $cancelColumns, true) ? 'id,status' : 'id';

        $query = ServiceProviderResponse::query()->with([
            'user:id,username',
            'service:id,name',
            'serviceProvider:id,name',
            'order:id,status',
            'orderRefill:id,status',
            'orderCancel:'.$orderCancelColumns,
        ]);

        // Hanya tipe yang diizinkan yang tampil; baris lama tipe lain tetap
        // tersimpan di DB tetapi tidak ditampilkan di halaman ini.
        $query->whereIn('type', array_keys(self::TYPES));

        if ($type !== '') {
            $query->where('type', $type);
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        if ($dateFrom !== '') {
            $query->whereDate('created_at', '>=', date('Y-m-d', strtotime($dateFrom)));
        }

        if ($dateTo !== '') {
            $query->whereDate('created_at', '<=', date('Y-m-d', strtotime($dateTo)));
        }

        if ($search !== '') {
            $this->applySearch($query, $search);
        }

        $this->applySort($query, $request);

        $responses = $query->paginate(20)
            ->withQueryString()
            ->through(fn (ServiceProviderResponse $row): array => [
                'id' => (int) $row->id,
                'created_at' => $this->formatCreatedAt($row->created_at),
                'type' => $row->type,
                'status' => $row->status,
                'user_id' => $this->nullableInt($row->user_id),
                'username' => $row->user?->username,
                'service_id' => $this->nullableInt($row->service_id),
                'service_name' => $row->service?->name,
                'service_provider_id' => $this->nullableInt($row->service_provider_id),
                'provider_name' => $row->serviceProvider?->name,
                'order_id' => $this->nullableInt($row->order_id),
                'order_refill_id' => $this->nullableInt($row->order_refill_id),
                'order_cancel_id' => $this->nullableInt($row->order_cancel_id),
                'logs' => $row->logs ?? [],
            ]);

        return Inertia::render('admin/providers/Response', [
            'responses' => $responses,
            'filters' => [
                'search' => $search,
                'type' => $type,
                'status' => $status,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'types' => $this->options(self::TYPES),
            'statuses' => $this->options(self::STATUSES),
        ]);
    }

    private function applySearch(Builder $query, string $search): void
    {
        $like = '%'.$search.'%';

        $query->where(function (Builder $query) use ($search, $like) {
            if (ctype_digit($search)) {
                foreach ([
                    'id',
                    'order_id',
                    'order_refill_id',
                    'order_cancel_id',
                    'service_id',
                    'service_provider_id',
                ] as $column) {
                    $query->orWhere($column, 'like', $like);
                }
            }

            $query->orWhereHas('user', function (Builder $userQuery) use ($like) {
                $userQuery->where('username', 'like', $like);
            });

            $query->orWhereHas('service', function (Builder $serviceQuery) use ($like) {
                $serviceQuery->where('name', 'like', $like);
            });

            $query->orWhereHas('serviceProvider', function (Builder $providerQuery) use ($like) {
                $providerQuery->where('name', 'like', $like);
            });

            $query->orWhere('logs', 'like', $like);
        });
    }

    private function applySort(Builder $query, Request $request): void
    {
        $rawSort = $request->query('sort', 'id');
        $sort = is_string($rawSort) && in_array($rawSort, self::SORTABLE_COLUMNS, true)
            ? $rawSort
            : 'id';

        $rawDirection = $request->query('direction', 'desc');
        $direction = is_string($rawDirection) && strtolower($rawDirection) === 'asc'
            ? 'asc'
            : 'desc';

        $query->orderBy($sort, $direction);
    }

    private function formatCreatedAt(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return (string) $value;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param  array<string, string>  $options
     * @return list<array{value: string, label: string}>
     */
    private function options(array $options): array
    {
        $result = [];
        foreach ($options as $value => $label) {
            $result[] = [
                'value' => (string) $value,
                'label' => $label,
            ];
        }

        return $result;
    }
}
