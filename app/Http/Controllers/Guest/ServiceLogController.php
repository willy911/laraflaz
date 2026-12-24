<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\ServiceLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Porting CI `Page::service_log()` (halaman "Log Layanan").
 *
 * Bentuk data mengikuti CI: `service_log` diurut `id DESC`, default 20
 * baris, filter `rows` (10/25/50/100) dan `type` (whitelist tipe CI +
 * dukungan refill/cancel),
 * kolom yang dikirim persis kolom yang dirender view CI: id layanan,
 * nama, tipe update, catatan, waktu update. Tabel `service_log` tidak
 * menyimpan data pengguna/pesanan, jadi tidak ada field sensitif yang
 * perlu dibuang — test tetap mengunci daftar kuncinya.
 *
 * CI mewajibkan login (`session userdata login`); controller ini tidak
 * menegakkan gate karena penempatan route ditentukan wiring mandor
 * (pola sama dengan `PageController`). Halaman memakai layout guest
 * sehingga tetap dapat dibuka tanpa sesi.
 */
class ServiceLogController extends Controller
{
    /** @var array<int, string> Opsi baris CI `Page::service_log`. */
    private const ROWS_OPTIONS = [10, 25, 50, 100];

    /** @var array<string, string> Map tipe CI (kunci = nilai DB, nilai = label). */
    private const TYPE_OPTIONS = [
        'PRICE INCREASE' => 'Harga naik',
        'PRICE DECREASE' => 'Turun harga',
        'ACTIVATED' => 'Aktif Kembali',
        'NEW SERVICE' => 'Layanan baru',
        'DISABLED' => 'Layanan Nonaktif',
        'REFILL ENABLED' => 'Refill Diaktifkan',
        'REFILL DISABLED' => 'Refill Dinonaktifkan',
        'CANCEL ENABLED' => 'Cancel Diaktifkan',
        'CANCEL DISABLED' => 'Cancel Dinonaktifkan',
    ];

    private const PER_PAGE_DEFAULT = 20;

    public function index(Request $request): InertiaResponse
    {
        $perPage = $this->perPage($request->query('rows'));
        $type = $this->validType($request->query('type'));

        $query = ServiceLog::query()
            ->select(['id', 'service_id', 'name', 'type', 'update_type', 'note', 'updated_at'])
            ->when($type !== null, fn (Builder $query): Builder => $query->where('update_type', $type));

        $this->applyTableSort($query, $request, 'id', 'desc', 'service_log');

        $logs = $query
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (ServiceLog $log): array => $this->safeLog($log));

        return Inertia::render('guest/ServiceLog', [
            'logs' => $logs,
            'filters' => [
                'rows' => (string) $perPage,
                'type' => $type ?? '',
            ],
            'rowsOptions' => self::ROWS_OPTIONS,
            'typeOptions' => collect(self::TYPE_OPTIONS)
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
        $size = (int) $value;

        return in_array($size, self::ROWS_OPTIONS, true) ? $size : self::PER_PAGE_DEFAULT;
    }

    private function validType(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return array_key_exists($value, self::TYPE_OPTIONS) ? $value : null;
    }

    /**
     * Field aman eksplisit per baris log (sesuai kolom view CI).
     *
     * @return array{id: int, service_id: mixed, name: mixed, type: mixed, update_type: mixed, note: mixed, updated_at: mixed, service_available: bool}
     */
    private function safeLog(ServiceLog $log): array
    {
        // CI menonaktifkan tautan detail untuk tipe yang sudah tidak ada.
        $available = ! in_array($log->type, ['MAINTENANCE', 'DELETED', 'DIHAPUS'], true);

        return [
            'id' => (int) $log->id,
            'service_id' => $log->service_id,
            'name' => $log->name,
            'type' => $log->type,
            'update_type' => $log->update_type,
            'note' => $log->note,
            'updated_at' => $log->updated_at,
            'service_available' => $available,
        ];
    }
}
