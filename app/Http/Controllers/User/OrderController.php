<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\ServiceFavorit;
use App\Services\Order\OrderPlacementException;
use App\Services\Order\OrderPlacementService;
use App\Support\ServiceAverage;
use App\Support\ServiceCategoryOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderPlacementService $orderPlacementService,
    ) {
    }

    public function create(Request $request): InertiaResponse
    {
        $userId = $request->user()?->id;
        $services = $this->activeServices(is_numeric($userId) ? (int) $userId : null);

        // Preselect layanan dari query ?id={serviceId} (pola tombol cart
        // dashboard CI: order/single?id=...). Hanya id numerik yang ada di
        // daftar layanan aktif yang diteruskan; id tak valid/tidak aktif/
        // tidak numerik diabaikan diam-diam (initialServiceId null).
        $initialServiceId = null;
        $rawId = $request->query('id');

        if (is_scalar($rawId)) {
            $candidate = filter_var($rawId, FILTER_VALIDATE_INT);

            if ($candidate !== false && in_array($candidate, array_column($services, 'id'), true)) {
                $initialServiceId = $candidate;
            }
        }

        return Inertia::render('user/order/single', [
            'services' => $services,
            'initialServiceId' => $initialServiceId,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->input('order_mode') === 'mass') {
            return $this->storeMassal($request);
        }

        $validated = $request->validate([
            'service_id' => ['required', 'numeric'],
            'target' => ['required', 'string'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'comments' => ['nullable', 'string'],
            'custom_comments' => ['nullable', 'string'],
            'custom_link' => ['nullable', 'string'],
            'usernames' => ['nullable', 'string'],
            'hashtags' => ['nullable', 'string'],
            'hastag' => ['nullable', 'string'],
            'hashtag' => ['nullable', 'string'],
            'poll' => ['nullable', 'string'],
            'username' => ['nullable', 'string'],
            'mentions_custom_list' => ['nullable', 'string'],
            'comment_replies' => ['nullable', 'string'],
        ]);

        $data = $validated;
        $data['ip_address'] = $request->ip();

        // Alias hashtag -> hastag (ejaan CI Api memakai 'hastag').
        if (! empty($data['hashtag'] ?? null) && empty($data['hastag'] ?? null)) {
            $data['hastag'] = $data['hashtag'];
        }

        $idempotencyKey = $request->input('idempotency_key');
        if (! is_scalar($idempotencyKey) || trim((string) $idempotencyKey) === '') {
            $idempotencyKey = $request->header('Idempotency-Key');
        }
        if (is_scalar($idempotencyKey) && trim((string) $idempotencyKey) !== '') {
            $data['idempotency_key'] = (string) $idempotencyKey;
        }

        try {
            $order = $this->orderPlacementService->place($request->user(), $data, 'web');
        } catch (OrderPlacementException $e) {
            return back()
                ->withErrors(['service_id' => $e->getMessage()])
                ->with('responseError', $e->getMessage())
                ->withInput();
        }

        return redirect('/order/history/' . $order->id)
            ->with('responseSuccess', 'Pesanan berhasil dibuat!');
    }

    /**
     * Format yang diterima (implementasi minimal dari massal lama CI):
     *  - Utama : `targets` = array string target per baris + `quantity` sama
     *            untuk semua baris. Item boleh juga ['target' => ..., 'quantity' => ...]
     *            bila quantity per baris berbeda.
     *  - Lama  : `data_order` = string baris "Target|Jumlah" (views massal.php
     *            CI, maksimum 50 baris).
     *
     * Catatan perbedaan dari CI massal lama: CI menolak service non-Default
     * untuk massal; versi sederhana ini membiarkan OrderPlacementService
     * menangani type apa pun (termasuk derivasi quantity-nya).
     */
    private function storeMassal(Request $request): RedirectResponse
    {
        $request->validate([
            'service_id' => ['required', 'numeric'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'targets' => ['nullable', 'array'],
            'data_order' => ['nullable', 'string'],
        ]);

        $rows = $this->massalRows($request);

        if ($rows === []) {
            $message = 'Target wajib diisi.';

            return back()
                ->withErrors(['service_id' => $message])
                ->with('responseError', $message)
                ->withInput();
        }

        if (count($rows) > 50) {
            $message = 'Maksimal 50 baris perintah.';

            return back()
                ->withErrors(['service_id' => $message])
                ->with('responseError', $message)
                ->withInput();
        }

        $success = 0;
        $failed = 0;

        foreach ($rows as $row) {
            if (! $row['valid']) {
                $failed++;
                continue;
            }

            try {
                $this->orderPlacementService->place($request->user(), [
                    'service_id' => $request->input('service_id'),
                    'target' => $row['target'],
                    'quantity' => $row['quantity'],
                    'ip_address' => $request->ip(),
                ], 'web');
                $success++;
            } catch (OrderPlacementException) {
                $failed++;
            }
        }

        if ($success > 0) {
            $message = $success . ' pesanan berhasil dibuat.';
            if ($failed > 0) {
                $message .= ' ' . $failed . ' gagal.';
            }

            return redirect('/order/history')->with('responseSuccess', $message);
        }

        $message = 'Semua pesanan gagal dibuat.';

        return redirect('/order/history')->with('responseError', $message);
    }

    /**
     * Daftar layanan aktif untuk form. Hanya field publik yang dikirim ke
     * React — profit dan field api_* tidak boleh bocor ke client.
     *
     * @return array<int, array{id: int, name: string, category_name: ?string, price: float, min: int, max: int, type: string, time: string, average_time: string, description: string, is_refill: string, is_cancel: string, stats: array{total_orders: int, pending: int, in_progress: int, processing: int, success: int, partial: int, error: int}, avg_quantity: int, recent_success: array<int, array{created_at: string, updated_at: string, quantity: int, duration_seconds: int|null, ago: string}>, is_favorite: bool}>
     */
    private function activeServices(?int $favoriteUserId = null): array
    {
        $query = Service::query()
            ->select(
                'service.*',
                'service_stats_cache.average_time_text',
                'service_stats_cache.total_orders',
                'service_stats_cache.pending_count',
                'service_stats_cache.in_progress_count',
                'service_stats_cache.processing_count',
                'service_stats_cache.success_count',
                'service_stats_cache.partial_count',
                'service_stats_cache.error_count',
                'service_stats_cache.recent_success_json',
            )
            ->with('category')
            ->leftJoin('service_stats_cache', 'service_stats_cache.service_id', '=', 'service.id')
            ->where('service.status', 1);

        if (! ServiceCategoryOrder::applyToQuery($query, 'service.service_category_id')) {
            $query->orderBy('service.service_category_id');
        }

        $services = $query
            ->orderBy('service.name')
            ->get();

        // Tandai layanan favorit milik user yang sedang request (paritas
        // legacy CI Order::single via tabel service_favorit). Tamu selalu false.
        $favoriteLookup = [];

        if ($favoriteUserId !== null) {
            $serviceIds = $services->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            if ($serviceIds !== []) {
                $favoriteIds = ServiceFavorit::query()
                    ->where('user_id', $favoriteUserId)
                    ->whereIn('service_id', $serviceIds)
                    ->pluck('service_id')
                    ->all();

                $favoriteLookup = array_fill_keys(array_map('intval', $favoriteIds), true);
            }
        }

        return $services
            ->map(fn (Service $service) => [
                'id' => (int) $service->id,
                'name' => $service->name,
                'category_name' => $service->category?->name,
                'price' => (float) $service->price,
                'min' => (int) $service->min,
                'max' => (int) $service->max,
                'type' => (string) ($service->type ?? 'Default'),
                // Field tampilan saja (badge refill/cancel + estimasi waktu +
                // deskripsi layanan). Nilai mentah legacy (0/1/null) diteruskan
                // apa adanya agar perilaku badge identik dengan daftar harga.
                'time' => (string) ($service->time ?? ''),
                // Waktu rata-rata dari cache statistik (paritas /price-list);
                // fallback ke kolom `time` bila cache belum ada.
                'average_time' => ServiceAverage::resolve($service->average_time_text, $service->time),
                'description' => (string) ($service->description ?? ''),
                'is_refill' => $service->is_refill === null ? '' : (string) $service->is_refill,
                'is_cancel' => $service->is_cancel === null ? '' : (string) $service->is_cancel,
                // Ringkasan pesanan dari cache statistik (tab "Ringkasan
                // Pesanan"): aditif, default 0 bila baris cache belum ada.
                'stats' => [
                    'total_orders' => (int) ($service->total_orders ?? 0),
                    'pending' => (int) ($service->pending_count ?? 0),
                    'in_progress' => (int) ($service->in_progress_count ?? 0),
                    'processing' => (int) ($service->processing_count ?? 0),
                    'success' => (int) ($service->success_count ?? 0),
                    'partial' => (int) ($service->partial_count ?? 0),
                    'error' => (int) ($service->error_count ?? 0),
                ],
                'avg_quantity' => $this->averageQuantity($service->recent_success_json),
                // Maks 3 pesanan sukses terakhir (legacy "Pesanan Terakhir"):
                // teks relatif `ago` dihitung di server (paritas time_elapsed_string).
                'recent_success' => $this->recentSuccess($service->recent_success_json),
                'is_favorite' => isset($favoriteLookup[(int) $service->id]),
            ])
            ->all();
    }

    /**
     * Rata-rata jumlah (quantity) pesanan sukses terbaru dari JSON cache.
     * Toleran terhadap null/string kosong/JSON invalid: kembalikan 0.
     */
    private function averageQuantity(mixed $recentSuccessJson): int
    {
        if (! is_string($recentSuccessJson) || trim($recentSuccessJson) === '') {
            return 0;
        }

        $decoded = json_decode($recentSuccessJson, true);

        if (! is_array($decoded)) {
            return 0;
        }

        $quantities = [];

        foreach ($decoded as $row) {
            if (! is_array($row) || ! array_key_exists('quantity', $row)) {
                continue;
            }

            $quantity = $row['quantity'];

            if (! is_numeric($quantity)) {
                continue;
            }

            $quantity = (float) $quantity;

            if ($quantity > 0) {
                $quantities[] = $quantity;
            }
        }

        if ($quantities === []) {
            return 0;
        }

        return (int) floor(array_sum($quantities) / count($quantities));
    }

    /**
     * Maksimal 3 pesanan sukses terakhir dari JSON cache statistik, dengan
     * durasi (detik) dan teks waktu relatif (`ago`) ala legacy.
     *
     * @return array<int, array{created_at: string, updated_at: string, quantity: int, duration_seconds: int|null, ago: string}>
     */
    private function recentSuccess(mixed $recentSuccessJson): array
    {
        if (! is_string($recentSuccessJson) || trim($recentSuccessJson) === '') {
            return [];
        }

        $decoded = json_decode($recentSuccessJson, true);

        if (! is_array($decoded)) {
            return [];
        }

        $rows = [];

        foreach (array_slice($decoded, 0, 3) as $row) {
            if (! is_array($row) || empty($row['created_at']) || empty($row['updated_at'])) {
                continue;
            }

            $created = strtotime((string) $row['created_at']);
            $updated = strtotime((string) $row['updated_at']);

            $rows[] = [
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
                'quantity' => (int) ($row['quantity'] ?? 0),
                'duration_seconds' => $created !== false && $updated !== false
                    ? max(0, $updated - $created)
                    : null,
                'ago' => $this->timeAgo((string) $row['updated_at']),
            ];
        }

        return array_values($rows);
    }

    /**
     * Waktu relatif tanpa akhiran "s" (paritas contoh tampilan legacy):
     * unit pertama non-zero dari tahun/bulan/minggu/hari/jam/menit/detik.
     */
    private function timeAgo(string $datetime): string
    {
        try {
            $ago = new \DateTimeImmutable($datetime);
        } catch (\Throwable) {
            return 'baru saja';
        }

        $diff = (new \DateTimeImmutable())->diff($ago);
        $weeks = intdiv($diff->d, 7);
        $days = $diff->d - ($weeks * 7);

        $units = [
            'tahun' => $diff->y,
            'bulan' => $diff->m,
            'minggu' => $weeks,
            'hari' => $days,
            'jam' => $diff->h,
            'menit' => $diff->i,
            'detik' => $diff->s,
        ];

        foreach ($units as $label => $value) {
            if ($value > 0) {
                return "{$value} {$label} yang lalu";
            }
        }

        return 'baru saja';
    }

    /**
     * @return array<int, array{target: ?string, quantity: mixed, valid: bool}>
     */
    private function massalRows(Request $request): array
    {
        $dataOrder = $request->input('data_order');

        if (is_string($dataOrder) && trim($dataOrder) !== '') {
            $rows = [];

            foreach (preg_split('/\r\n|\r|\n/', $dataOrder) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }

                $parts = explode('|', $line);

                if (count($parts) !== 2 || trim($parts[0]) === '' || ! is_numeric(trim($parts[1]))) {
                    $rows[] = ['target' => null, 'quantity' => null, 'valid' => false];
                    continue;
                }

                $rows[] = [
                    'target' => trim($parts[0]),
                    'quantity' => trim($parts[1]),
                    'valid' => true,
                ];
            }

            return $rows;
        }

        $targets = $request->input('targets');

        if (! is_array($targets)) {
            return [];
        }

        $rows = [];

        foreach ($targets as $item) {
            if (is_array($item)) {
                $target = isset($item['target']) && is_string($item['target']) ? trim($item['target']) : null;
                $quantity = $item['quantity'] ?? $request->input('quantity');
                $valid = $target !== null && $target !== '' && is_numeric($quantity);
            } else {
                $target = is_string($item) ? trim($item) : null;
                $quantity = $request->input('quantity');
                $valid = $target !== null && $target !== '' && is_numeric($quantity);
            }

            $rows[] = [
                'target' => $target !== '' ? $target : null,
                'quantity' => $quantity,
                'valid' => $valid,
            ];
        }

        return $rows;
    }
}
