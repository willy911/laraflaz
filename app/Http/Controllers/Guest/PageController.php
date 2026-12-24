<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\Info;
use App\Models\Page;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceFavorit;
use App\Models\ServiceStatsCache;
use App\Models\WebsiteConfig;
use App\Support\LegacyText;
use App\Support\SafeHtml;
use App\Support\ServiceAverage;
use App\Support\ServiceCategoryOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Response;

/**
 * Porting method publik CI `application/controllers/Page.php`.
 *
 * Kebutuhan auth mengikuti CI apa adanya dan TIDAK ditegakkan di controller
 * (mandor menaruh route di grup auth): `site`, `serviceDescription`, dan
 * `priceList` publik; `info`, `hallOfFame`, `monitoring`, `favorite`, dan
 * `unfavorite` membutuhkan login. `hallOfFame`/`monitoring` juga membawa flag
 * `enabled` dari website_config (`hall_of_fame_show` / `monitoring_show`);
 * seperti CI, keduanya abort(404) saat flag bukan `on`.
 *
 * Hanya field publik yang dikirim sebagai props: tanpa `profit`,
 * `custom_profit`, `api_id`, `api_service_id`, atau id pesanan.
 */
class PageController extends Controller
{
    private const MESSAGE_MUST_LOGIN = 'Anda harus Masuk terlebih dahulu.';

    private const PAGE_SIZE_OPTIONS = [20, 25, 50, 100];

    private const MONITORING_SIZE_OPTIONS = [10, 25, 50, 100];

    private const MONTH_NAMES = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    /**
     * Halaman statis dari tabel `page` berdasarkan slug (CI `Page::site`).
     */
    public function site($i = null): Response
    {
        if ($i === null || $i === '') {
            abort(404);
        }

        $page = Page::query()->where('slug', (string) $i)->first();

        if (! $page) {
            abort(404);
        }

        return inertia('guest/Page', [
            'page' => [
                'title' => $page->title,
                'slug' => $page->slug,
                'content' => $page->content,
            ],
        ]);
    }

    /**
     * Detail publik satu layanan aktif (CI `Page::service_description`).
     */
    public function serviceDescription($id): Response
    {
        $service = Service::query()
            ->select([
                'id',
                'service_category_id',
                'name',
                'description',
                'price',
                'min',
                'max',
                'type',
                'is_refill',
                'is_cancel',
                'time',
            ])
            ->with(['category' => fn ($query) => $query->select(['id', 'name'])])
            ->where('status', 1)
            ->find($id);

        if (! $service) {
            abort(404);
        }

        $cache = ServiceStatsCache::query()->where('service_id', $service->id)->first();

        return inertia('guest/ServiceDescription', [
            'service' => [
                'id' => (int) $service->id,
                'name' => $service->name,
                'category' => $service->category?->name,
                'description' => $service->description,
                'price' => (float) $service->price,
                'min' => (int) $service->min,
                'max' => (int) $service->max,
                'type' => $service->type,
                'is_refill' => (bool) $service->is_refill,
                'is_cancel' => (bool) $service->is_cancel,
                'average_time' => ServiceAverage::resolve($cache?->average_time_text, $service->time),
                'stats' => $this->serviceStats($cache),
                'recent_success' => $this->recentSuccess($cache),
            ],
        ]);
    }

    /**
     * Daftar harga layanan aktif (CI `Page::price_list`).
     */
    public function priceList(): Response
    {
        $perPage = $this->pageSize(request('rows'), self::PAGE_SIZE_OPTIONS, 20);
        $category = request('category');
        $search = trim((string) request('search', ''));

        $query = Service::query()
            ->select([
                'service.id',
                'service.service_category_id',
                'service.name',
                'service.price',
                'service.min',
                'service.max',
                'service.type',
                'service.is_refill',
                'service.time',
                'service_category.name as category_name',
                'service_stats_cache.average_time_text',
            ])
            ->leftJoin('service_category', 'service_category.id', '=', 'service.service_category_id')
            ->leftJoin('service_stats_cache', 'service_stats_cache.service_id', '=', 'service.id')
            ->where('service.status', 1);

        $this->applyTableSort($query, request(), '', 'asc', 'service', [
            'category' => 'service_category.name',
            'average_time' => 'service_stats_cache.average_time_text',
        ]);

        if (! ServiceCategoryOrder::applyToQuery($query, 'service.service_category_id')) {
            $query->orderBy('service_category.name');
        }

        $query->orderBy('service.price');

        if ($category !== null && $category !== '') {
            $query->where('service.service_category_id', (int) $category);
        }

        if ($search !== '') {
            // Cari berdasarkan ID layanan ATAU nama layanan. LIKE di-escape
            // agar karakter `%` dan `_` diperlakukan literal. Grup where
            // melindungi filter kategori di atas dari efek OR.
            $term = '%'.addcslashes($search, '\\%_').'%';

            $query->where(function ($inner) use ($search, $term) {
                if (ctype_digit($search)) {
                    $inner->where('service.id', (int) $search)
                        ->orWhere('service.name', 'like', $term);
                } else {
                    $inner->where('service.name', 'like', $term);
                }
            });
        }

        $services = $query->paginate($perPage)->withQueryString();

        // Ambil favorit halaman ini dalam satu query; tamu selalu false.
        $favoriteLookup = [];
        $userId = Auth::id();

        if ($userId) {
            $pageIds = $services->getCollection()->pluck('id')->all();

            if ($pageIds !== []) {
                $favoriteIds = ServiceFavorit::query()
                    ->where('user_id', $userId)
                    ->whereIn('service_id', $pageIds)
                    ->pluck('service_id')
                    ->all();

                $favoriteLookup = array_fill_keys(array_map('intval', $favoriteIds), true);
            }
        }

        $services->through(fn (Service $service) => [
            'id' => (int) $service->id,
            'name' => $service->name,
            'category' => $service->category_name,
            'price' => (float) $service->price,
            'min' => (int) $service->min,
            'max' => (int) $service->max,
            'type' => $service->type,
            'is_refill' => (bool) $service->is_refill,
            'average_time' => ServiceAverage::resolve($service->average_time_text, $service->time),
            'is_favorite' => isset($favoriteLookup[(int) $service->id]),
        ]);

        $categoryQuery = ServiceCategory::query();

        if (! ServiceCategoryOrder::applyToQuery($categoryQuery, 'service_category.id')) {
            $categoryQuery->orderBy('name');
        }

        return inertia('guest/PriceList', [
            'services' => $services,
            'categories' => $categoryQuery->get(['id', 'name']),
            'filters' => [
                'rows' => (string) $perPage,
                'category' => $category !== null ? (string) $category : '',
                'search' => $search,
            ],
            'rowsOptions' => self::PAGE_SIZE_OPTIONS,
        ]);
    }

    /**
     * Halaman informasi (CI `Page::info`). CI mewajibkan login.
     */
    public function info(): Response
    {
        $query = Info::query()
            ->select(['id', 'category', 'content', 'created_at']);

        $this->applyTableSort($query, request(), 'id', 'desc', 'info');

        $infos = $query
            ->paginate(20)
            ->withQueryString();

        $infos->through(fn (Info $info) => [
            'id' => (int) $info->id,
            'category' => $info->category,
            'category_label' => ucfirst((string) $info->category),
            'content' => SafeHtml::sanitize($info->content !== null ? (string) $info->content : ''),
            // `Info` memakai $timestamps=false sehingga created_at berupa
            // string mentah dari DB (bukan Carbon), kembalikan apa adanya.
            'created_at' => $info->created_at !== null ? (string) $info->created_at : null,
        ]);

        return inertia('guest/Info', [
            'infos' => $infos,
        ]);
    }

    /**
     * Papan peringkat bulanan (CI `Page::hof`).
     *
     * Periode yang diterima CI hanya `previous` (bulan lalu); nilai lain
     * dianggap bulan berjalan. CI mensyaratkan login dan
     * `website_config('hall_of_fame_show') === 'on'`; selain itu 404.
     */
    public function hallOfFame($period = null): Response
    {
        $enabled = $this->websiteConfigValue('hall_of_fame_show') === 'on';

        if (! $enabled) {
            abort(404);
        }

        $previous = $period === 'previous';
        $date = $previous ? now()->startOfMonth()->subMonthNoOverflow() : now()->startOfMonth();
        $month = (int) $date->month;
        $year = (int) $date->year;

        $orders = DB::table('user')
            ->join('order_list', 'order_list.user_id', '=', 'user.id')
            ->where('user.status', 1)
            ->where('order_list.status', 'Success')
            ->whereRaw('MONTH(order_list.created_at) = ?', [$month])
            ->whereRaw('YEAR(order_list.created_at) = ?', [$year])
            ->select('user.full_name')
            ->selectRaw('SUM(order_list.price) AS rupiah')
            ->selectRaw('COUNT(order_list.price) AS total')
            ->groupBy('user.id', 'user.full_name')
            ->orderByDesc('rupiah')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'name' => (string) $row->full_name,
                'rupiah' => (float) $row->rupiah,
                'total' => (int) $row->total,
            ])
            ->all();

        $deposits = DB::table('user')
            ->join('deposit', 'deposit.user_id', '=', 'user.id')
            ->where('user.status', 1)
            ->where('deposit.status', 'Success')
            ->whereRaw('MONTH(deposit.created_at) = ?', [$month])
            ->whereRaw('YEAR(deposit.created_at) = ?', [$year])
            ->select('user.full_name')
            ->selectRaw('SUM(deposit.balance) AS rupiah')
            ->selectRaw('COUNT(deposit.balance) AS total')
            ->groupBy('user.id', 'user.full_name')
            ->orderByDesc('rupiah')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'name' => (string) $row->full_name,
                'rupiah' => (float) $row->rupiah,
                'total' => (int) $row->total,
            ])
            ->all();

        $bestSelling = $this->serviceRanking($month, $year, 'total');
        $highestSales = $this->serviceRanking($month, $year, 'rupiah');

        return inertia('guest/HallOfFame', [
            'enabled' => $enabled,
            'period' => $previous ? 'previous' : 'current',
            'month' => $month,
            'year' => $year,
            'monthLabel' => self::MONTH_NAMES[$month].' '.$year,
            'order' => $orders,
            'deposit' => $deposits,
            'service' => $bestSelling,
            'high' => $highestSales,
        ]);
    }

    /**
     * Monitoring pesanan sukses terakhir (CI `Page::monitoring`).
     *
     * CI mensyaratkan login dan `website_config('monitoring_show') === 'on'`;
     * selain itu 404. Admin tetap boleh membuka route admin `/admin/monitoring`
     * meski fitur publik off (`enabled=false` memicu banner info di halaman).
     */
    public function monitoring(): Response
    {
        $enabled = $this->websiteConfigValue('monitoring_show') === 'on';
        $isAdminMonitoring = request()->is('admin/monitoring') && auth('admin')->check();

        if (! $enabled && ! $isAdminMonitoring) {
            abort(404);
        }

        $limit = $this->pageSize(request('rows'), self::MONITORING_SIZE_OPTIONS, 50);
        $category = request('category');
        $search = trim((string) request('search', ''));

        if (mb_strlen($search) > 30) {
            // CI redirect ke halaman monitoring; di sini input tidak wajar
            // diabaikan agar controller tidak bergantung pada URL route.
            $search = '';
        }

        $query = DB::table('order_list')
            ->leftJoin('service', 'service.id', '=', 'order_list.service_id')
            ->where('order_list.status', 'Success')
            ->select([
                'order_list.service_id',
                'order_list.created_at',
                'order_list.updated_at',
                'order_list.quantity',
                'service.name as service_name',
            ])
            ->orderByDesc('order_list.id');

        if ($category !== null && $category !== '') {
            $query->where('service.service_category_id', (int) $category);
        }

        if ($search !== '') {
            // Cari berdasarkan ID layanan (bila numerik) ATAU nama layanan.
            // LIKE di-escape agar `%` dan `_` literal; grup where melindungi
            // filter kategori di atas dari efek OR.
            $term = '%'.addcslashes($search, '\\%_').'%';

            $query->where(function ($inner) use ($search, $term) {
                if (ctype_digit($search)) {
                    $inner->where('order_list.service_id', (int) $search)
                        ->orWhere('service.name', 'like', $term);
                } else {
                    $inner->where('service.name', 'like', $term);
                }
            });
        }

        $rows = $query->limit($limit)->get()->map(function ($row) {
            $created = $row->created_at ? strtotime((string) $row->created_at) : null;
            $updated = $row->updated_at ? strtotime((string) $row->updated_at) : null;
            $duration = $created !== null && $updated !== null
                ? max(0, $updated - $created)
                : null;

            return [
                'service_id' => (int) $row->service_id,
                'service_name' => LegacyText::repairName($row->service_name),
                'quantity' => (int) $row->quantity,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
                'duration_seconds' => $duration,
            ];
        })->all();

        return inertia('guest/Monitoring', [
            'enabled' => $enabled,
            'rows' => $rows,
            'categories' => ServiceCategory::query()->orderBy('name')->get(['id', 'name']),
            'filters' => [
                'rows' => (string) $limit,
                'category' => $category !== null ? (string) $category : '',
                'search' => $search,
            ],
            'rowsOptions' => self::MONITORING_SIZE_OPTIONS,
        ]);
    }

    /**
     * Tambah layanan ke favorit (CI `Page::fav_service`).
     *
     * CI membalas JSON `{result, msg}` untuk request POST; perilaku itu
     * dipertahankan. Wajib login.
     */
    public function favorite(Request $request, $id): JsonResponse
    {
        $userId = Auth::id();

        if (! $userId) {
            return response()->json(['result' => false, 'msg' => self::MESSAGE_MUST_LOGIN]);
        }

        // Route boleh memakai model binding ({service}) atau id mentah.
        $serviceId = $id instanceof Service ? $id->getKey() : $id;
        $serviceId ??= $request->input('id');

        if ($serviceId === null || $serviceId === '') {
            return response()->json(['result' => false, 'msg' => 'Layanan tidak ditemukan.']);
        }

        $service = Service::query()->find($serviceId);

        if (! $service) {
            return response()->json(['result' => false, 'msg' => 'Layanan tidak ditemukan.']);
        }

        $exists = ServiceFavorit::query()
            ->where('user_id', $userId)
            ->where('service_id', $service->id)
            ->exists();

        if ($exists) {
            return response()->json([
                'result' => false,
                'msg' => 'Layanan ini sudah ditambahkan ke Favorit sebelumnya.',
            ]);
        }

        $inserted = ServiceFavorit::query()->insert([
            'category_id' => $service->service_category_id,
            'service_id' => $service->id,
            'user_id' => $userId,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);

        if (! $inserted) {
            return response()->json([
                'result' => false,
                'msg' => 'Layanan gagal ditambahkan ke Favorit.',
            ]);
        }

        return response()->json([
            'result' => true,
            'msg' => 'Layanan berhasil ditambahkan ke Favorit.',
        ]);
    }

    /**
     * Hapus layanan dari favorit (CI `Page::unfav_service`).
     *
     * Catatan: CI lama membandingkan `get_row()` yang mengembalikan `false`
     * dengan `!== null`, sehingga penghapusan saat belum favorit bisa error.
     * Di porting ini cabang tersebut dibalas pesan CI yang semestinya.
     */
    public function unfavorite(Request $request, $id): JsonResponse
    {
        $userId = Auth::id();

        if (! $userId) {
            return response()->json(['result' => false, 'msg' => self::MESSAGE_MUST_LOGIN]);
        }

        // Route boleh memakai model binding ({service}) atau id mentah.
        $serviceId = $id instanceof Service ? $id->getKey() : $id;
        $serviceId ??= $request->input('id');

        if ($serviceId === null || $serviceId === '') {
            return response()->json(['result' => false, 'msg' => 'Layanan tidak ditemukan.']);
        }

        $service = Service::query()->find($serviceId);

        if (! $service) {
            return response()->json(['result' => false, 'msg' => 'Layanan tidak ditemukan.']);
        }

        $favorite = ServiceFavorit::query()
            ->where('user_id', $userId)
            ->where('service_id', $service->id)
            ->first();

        if (! $favorite) {
            return response()->json([
                'result' => false,
                'msg' => 'Layanan ini tidak ada di Favorit.',
            ]);
        }

        $favorite->delete();

        return response()->json([
            'result' => true,
            'msg' => 'Layanan berhasil dihapus dari Favorit.',
        ]);
    }

    /**
     * Peringkat layanan: `sort=total` (terlaris) atau `sort=rupiah`
     * (penjualan tertinggi). CI tidak memfilter status pesanan pada dua
     * daftar ini; hanya layanan aktif dan periode bulan yang difilter.
     *
     * @return array<int, array{name: string, rupiah: float, total: int}>
     */
    private function serviceRanking(int $month, int $year, string $sort): array
    {
        return DB::table('service')
            ->join('order_list', 'order_list.service_id', '=', 'service.id')
            ->where('service.status', 1)
            ->whereRaw('MONTH(order_list.created_at) = ?', [$month])
            ->whereRaw('YEAR(order_list.created_at) = ?', [$year])
            ->select('service.name')
            ->selectRaw('SUM(order_list.price) AS rupiah')
            ->selectRaw('COUNT(order_list.price) AS total')
            ->groupBy('service.id', 'service.name')
            ->orderByDesc($sort)
            ->orderByDesc($sort === 'total' ? 'rupiah' : 'total')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'name' => (string) LegacyText::repairName((string) $row->name),
                'rupiah' => (float) $row->rupiah,
                'total' => (int) $row->total,
            ])
            ->all();
    }

    /**
     * @return array{total_orders: int, pending: int, in_progress: int, processing: int, success: int, partial: int, error: int}
     */
    private function serviceStats(?ServiceStatsCache $cache): array
    {
        return [
            'total_orders' => $cache ? (int) $cache->total_orders : 0,
            'pending' => $cache ? (int) $cache->pending_count : 0,
            'in_progress' => $cache ? (int) $cache->in_progress_count : 0,
            'processing' => $cache ? (int) $cache->processing_count : 0,
            'success' => $cache ? (int) $cache->success_count : 0,
            'partial' => $cache ? (int) $cache->partial_count : 0,
            'error' => $cache ? (int) $cache->error_count : 0,
        ];
    }

    /**
     * Ambil maksimal 3 pesanan sukses terakhir dari cache statistik.
     * Field sensitif (mis. id pesanan) tidak diteruskan ke publik.
     *
     * @return array<int, array{created_at: string, updated_at: string, quantity: int, duration_seconds: int|null}>
     */
    private function recentSuccess(?ServiceStatsCache $cache): array
    {
        if (! $cache || ! is_string($cache->recent_success_json) || $cache->recent_success_json === '') {
            return [];
        }

        $decoded = json_decode($cache->recent_success_json, true);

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
            ];
        }

        return $rows;
    }

    private function pageSize(mixed $value, array $allowed, int $default): int
    {
        $size = (int) $value;

        return in_array($size, $allowed, true) ? $size : $default;
    }

    private function websiteConfigValue(string $name): ?string
    {
        try {
            $value = WebsiteConfig::query()->where('name', $name)->value('value');

            return $value === null ? null : (string) $value;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
