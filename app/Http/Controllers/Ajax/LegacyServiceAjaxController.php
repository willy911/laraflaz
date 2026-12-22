<?php

namespace App\Http\Controllers\Ajax;

use App\Http\Controllers\Controller;
use App\Models\CustomPrice;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceFavorit;
use App\Models\ServiceStatsCache;
use App\Services\Pricing\CustomPriceCalculator;
use App\Support\ServiceAverage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Porting endpoint AJAX baca CI `application/controllers/request/Service.php`
 * dan `request/Category.php`:
 *  - Category::list()       -> categoryList()
 *  - Service::search()      -> search()
 *  - Service::price_list()  -> priceList()
 *  - Service::service_description($id) -> serviceDescription()
 *  - Service::list()        -> list()
 *  - Service::detail()      -> detail()
 *  - Service::price()       -> price()
 *
 * Auth mengikuti CI: konstruktor CI hanya menolak request non-AJAX, tidak
 * mewajibkan login (guest boleh). Custom price hanya dipakai bila user
 * login. Pengecekan is_ajax_request CI TIDAK ditegakkan di controller ini
 * (deviasi sadar): semua method wajib mengembalikan JsonResponse dan
 * dipanggil langsung/diuji tanpa header AJAX; penegakan header AJAX
 * diserahkan ke wiring route mandor bila diperlukan. User login dibaca
 * dari sesi Laravel ($request->user()); helper CI user() (status=1,
 * is_verif=1, log_token) tidak direplikasi — autentikasi sesi sepenuhnya
 * urusan middleware route.
 *
 * Keamanan: hanya kolom publik yang dipilih/dikirim (id, kategori, name,
 * description, price, min, max, type, is_refill, is_cancel, time).
 * Kolom sensitif service (profit, custom_profit, api_id, api_service_id)
 * tidak pernah dipilih maupun dikirim. custom_price.profit hanya dibaca
 * internal oleh CustomPriceCalculator untuk menghitung harga efektif mode
 * dinamis dan tidak pernah dikirim ke respons publik. CI sendiri tidak
 * mengirim kolom sensitif pada endpoint-endpoint ini, jadi tidak ada
 * deviasi keamanan.
 *
 * Deviasi bentuk dari CI (teks & kunci CI dipertahankan):
 *  - price_list(): CI me-render view HTML `public/ajax/price-list`.
 *    Di sini dikembalikan JsonResponse berisi data yang sama persis dengan
 *    yang CI kirim ke view: ['service' => ..., 'service_category' => ...]
 *    (kolom slug service_category yang tidak dipakai view CI dihilangkan).
 *  - service_description($id): CI men-echo HTML tabel dan exit('Not found').
 *    Di sini dikembalikan JsonResponse ['msg' => field tabel, 'html' =>
 *    HTML CI persis]; id tidak ada -> JsonResponse berisi string
 *    "Not found" (teks CI sama, bungkus JSON). Id dibaca dari route param
 *    'id', lalu input 'id', lalu input 'service'.
 *  - categoryList()/list() tanpa POST: CI tidak mengeluarkan output sama
 *    sekali; di sini JsonResponse null (Laravel menulis body "{}").
 *  - Escape wildcard LIKE pada categoryList: CI membiarkan %/_ dari input
 *    berperilaku wildcard; di sini di-escape agar literal (perilaku untuk
 *    input teks biasa identik).
 *  - Nama kategori/layanan pada teks `<option>` di-escape htmlspecialchars
 *    (CI tidak meng-escape); untuk data normal output identik. Blok
 *    deskripsi/statistik tetap HTML seperti CI karena memang kontrak HTML.
 *  - search()/detail() menyertakan blok statistik & pesanan terakhir dari
 *    helper CI (get_service_stats_html/get_recent_success_html/get_
 *    service_average) yang direplikasi persis dari cache statistik lokal;
 *    tidak ada HTTP eksternal.
 */
class LegacyServiceAjaxController extends Controller
{
    public function __construct(private readonly CustomPriceCalculator $customPriceCalculator) {}

    /**
     * CI Category::list (POST category) — dropdown kategori yang punya
     * minimal satu layanan aktif. Guest boleh.
     *
     * @return JsonResponse body ['msg' => '<option...>...</option>']
     */
    public function categoryList(Request $request): JsonResponse
    {
        if (! $request->isMethod('POST') || $request->request->all() === []) {
            return response()->json(null);
        }

        $search = (string) $request->input('category', '');
        $escaped = addcslashes($search, '\\%_');

        $categories = ServiceCategory::query()
            ->select(['id', 'name'])
            ->where('name', 'like', '%'.$escaped.'%')
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('service')
                    ->whereColumn('service.service_category_id', 'service_category.id')
                    ->where('service.status', 1);
            })
            ->orderBy('name')
            ->get();

        $list = '<option value="">Pilih...</option>';
        foreach ($categories as $category) {
            $list .= '<option value="'.$category->id.'">'.e($category->name).'</option>';
        }

        return response()->json(['msg' => $list]);
    }

    /**
     * CI Service::search (POST id) — detail layanan aktif untuk form order
     * halaman tunggal. Guest boleh; custom price hanya untuk user login.
     */
    public function search(Request $request): JsonResponse
    {
        if (! $request->isMethod('POST') || $request->request->all() === []) {
            return response()->json(['msg' => [
                'type' => 'Default',
                'is_custom_price' => 0,
                'price' => 0,
                'min' => 'Min: 0',
                'max' => 'Max : 0',
                'description' => 'Invalid request.',
                'time' => 'Not Enough Data.',
            ]]);
        }

        $service = $this->activeService($request->input('id'), true);

        if (! $service) {
            $msg = [
                'type' => 'Default',
                'is_custom_price' => 0,
                'price' => 0,
                'min' => 'Min: 0',
                'max' => 'Max : 0',
                'description' => 'Deskripsi layanan.',
                'time' => 'Not Enough Data.',
            ];

            return response()->json(['msg' => $msg]);
        }

        $customPrice = $this->customPrice($request, $service->id);
        $effective = $this->customPriceCalculator->effectiveForService($service, $customPrice);
        $price = $effective['price'];
        $notes = $customPrice ? '<span style="color:red">[ Custom Price ]</span>' : '';

        $avgTime = $this->serviceAverage($service);
        $statsHtml = $this->serviceStatsHtml($service->id);
        $recentHtml = $this->recentSuccessHtml($service->id, 3);

        $detail = '';
        $detail .= htmlspecialchars((string) $service->name, ENT_QUOTES, 'UTF-8');
        $detail .= '</br>';
        $detail .= '<b> Harga : Rp. '.$this->currency($price).' '.$notes.' </b>';
        $detail .= '<hr>';
        $detail .= '<b>Deskripsi : </b></br>';
        $detail .= nl2br(e((string) $service->description)).'</br>';
        $detail .= '<hr>';
        $detail .= '<b>Waktu rata-rata : </b></br>';
        $detail .= $avgTime.'</br>';
        $detail .= $statsHtml;
        if ($recentHtml) {
            $detail .= $recentHtml;
        }

        $msg = [
            'category' => $service->category?->name ?? '-',
            'id' => (int) $service->id,
            'name' => $service->name,
            'type' => $service->type,
            'is_custom_price' => $customPrice ? '1' : '0',
            'price' => $customPrice ? $price : $this->currency($service->price),
            'min' => 'Min : '.$service->min,
            'max' => 'Max : '.$service->max,
            'description' => $detail,
            'time' => $avgTime,
            'is_refill' => (int) $service->is_refill,
            'is_cancel' => (int) $service->is_cancel,
        ];

        return response()->json(['msg' => $msg]);
    }

    /**
     * CI Service::price_list (POST category opsional, '' = semua) — data
     * view `public/ajax/price-list` sebagai JSON. Guest boleh.
     *
     * @return JsonResponse body ['service' => list per kategori,
     *                      'service_category' => kategori + count]
     *                      count CI menghitung semua layanan kategori (termasuk
     *                      nonaktif), sedangkan daftar service hanya yang aktif.
     */
    public function priceList(Request $request): JsonResponse
    {
        $categoryId = $request->input('category');

        $categories = ServiceCategory::query()
            ->select(['id', 'name'])
            ->when($categoryId !== null && $categoryId !== '', function ($query) use ($categoryId) {
                $query->where('id', $categoryId);
            })
            ->orderBy('name')
            ->get();

        $service = [];
        $serviceCategory = [];

        foreach ($categories as $key => $category) {
            $rows = Service::query()
                ->select([
                    'service.id',
                    'service.name',
                    'service.price',
                    'service.min',
                    'service.max',
                    'service.time',
                    'service_category.name as category_name',
                ])
                ->join('service_category', 'service_category.id', '=', 'service.service_category_id')
                ->where('service.service_category_id', $category->id)
                ->where('service.status', 1)
                ->orderBy('service.price')
                ->get();

            $service[$key] = $rows->map(fn (Service $row): array => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'price' => (float) $row->price,
                'min' => (int) $row->min,
                'max' => (int) $row->max,
                'time' => $row->time,
                'category_name' => $row->category_name,
            ])->all();

            $serviceCategory[$key] = [
                'id' => (int) $category->id,
                'name' => $category->name,
                'count' => Service::query()
                    ->where('service_category_id', $category->id)
                    ->count(),
            ];
        }

        return response()->json([
            'service' => $service,
            'service_category' => $serviceCategory,
        ]);
    }

    /**
     * CI Service::service_description($id) — modal detail layanan.
     * Id dari route param 'id', input 'id', atau input 'service'.
     * Guest boleh (konstruktor CI Service tidak mewajibkan login).
     */
    public function serviceDescription(Request $request): JsonResponse
    {
        $id = $request->route('id') ?? $request->input('id') ?? $request->input('service');

        $service = $this->activeService($id);

        if (! $service) {
            // CI: exit('Not found') — teks sama, dibungkus JSON.
            return response()->json('Not found');
        }

        // Escape konten layanan sebelum disusun menjadi HTML; konversi
        // penanda baris CI dilakukan setelah escape agar tag <br/> yang
        // dihasilkan tetap HTML, bukan ikut ter-escape.
        $description = e((string) $service->description);
        $description = str_replace('\r\nd', '<br/>', $description);
        $description = str_replace('\\r\\n', '<br/>', $description);
        $refill = $service->is_refill == '1' ? 'Ya' : 'Tidak';
        $cancel = $service->is_cancel == '1' ? 'Ya' : 'Tidak';
        $avgTime = $this->serviceAverage($service);

        $html = '<div class="table-responsive">';
        $html .= '    <table class="table table-bordered">';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">ID</th>';
        $html .= '            <td>'.$service->id.'</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Service</th>';
        $html .= '            <td>'.e((string) $service->name).'</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Min / Max</th>';
        $html .= '            <td>'.$service->min.' / '.$service->max.'</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Note</th>';
        $html .= '            <td>'.nl2br(trim($description)).'</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Price</th>';
        $html .= '            <td class="no-wrap-text"><span class="badge rounded-pill bg-info">Rp '.$this->currency($service->price).'</span> / 1K</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Type</th>';
        $html .= '            <td>'.e((string) $service->type).'</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Refill</th>';
        $html .= '            <td>'.ucwords($refill).'</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Cancel</th>';
        $html .= '            <td>'.ucwords($cancel).'</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Average Time</th>';
        $html .= '            <td>'.$this->serviceStatsHtml($service->id).'</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Average Time</th>';
        $html .= '            <td>'.$this->recentSuccessHtml($service->id, 3).'</td>';
        $html .= '        </tr>';
        $html .= '        <tr>';
        $html .= '            <th style="background-color: rgba(var(--bs-primary-rgb), 0.2);">Average Time</th>';
        $html .= '            <td>'.$avgTime.'</td>';
        $html .= '        </tr>';
        $html .= '    </table>';
        $html .= '</div>';

        return response()->json([
            'msg' => [
                'id' => (int) $service->id,
                'name' => $service->name,
                'min' => (int) $service->min,
                'max' => (int) $service->max,
                'description' => nl2br(trim($description)),
                'price' => $this->currency($service->price),
                'type' => $service->type,
                'is_refill' => (int) $service->is_refill,
                'is_cancel' => (int) $service->is_cancel,
                'refill' => ucwords($refill),
                'cancel' => ucwords($cancel),
                'time' => $avgTime,
                // Field terstruktur additive (key lama & `html` tetap utuh).
                // Sumber data sama dengan helper HTML di atas, sehingga angka
                // statistik tidak berubah — hanya dipaparkan per-field.
                // CI Page::service_description memakai get_service_average().
                'average_time' => $avgTime,
                'stats' => $this->serviceStats($service->id),
                'recent_success' => $this->recentSuccess($service->id, 3),
            ],
            'html' => $html,
        ]);
    }

    /**
     * CI Service::list (POST category, POST is_favorite opsional) —
     * dropdown layanan per kategori. Guest boleh; cabang favorit CI
     * menyaring user_id = user() sehingga untuk guest selalu kosong.
     */
    public function list(Request $request): JsonResponse
    {
        if (! $request->isMethod('POST') || $request->request->all() === []) {
            return response()->json(null);
        }

        $categoryId = $request->input('category');

        if ($request->input('is_favorite') == '1') {
            $rows = ServiceFavorit::query()
                ->select([
                    'service.id as service_id',
                    'service.name as service_name',
                    'service.price as service_price',
                ])
                ->join('service', 'service.id', '=', 'service_favorit.service_id')
                ->where('service.service_category_id', $categoryId)
                ->where('service.status', 1)
                ->where('service_favorit.user_id', $request->user()?->id)
                ->orderBy('service.price')
                ->get();

            if ($rows->isEmpty()) {
                return response()->json([
                    'msg' => '<option value="">Layanan tidak tersedia.</option>',
                ]);
            }

            $customPrices = $this->customPricesForUser(
                $request,
                $rows->pluck('service_id')->all()
            );

            $list = '<option value="">Pilih...</option>';
            foreach ($rows as $row) {
                $customPrice = $customPrices[(int) $row->service_id] ?? null;
                $price = (float) $row->service_price;

                if ($customPrice !== null) {
                    $effective = $this->customPriceCalculator->effective(
                        $price,
                        0.0,
                        (float) $customPrice->price,
                        (float) $customPrice->profit,
                    );
                    $price = $effective['price'];
                }

                $list .= '<option value="'.$row->service_id.'">'.$row->service_id.' - '.e($row->service_name)
                    .' - (Rp. '.number_format($price, 0, ',', '.').')</option>';
            }

            return response()->json(['msg' => $list]);
        }

        $services = Service::query()
            ->select(['id', 'name', 'price'])
            ->where('service_category_id', $categoryId)
            ->where('status', 1)
            ->orderBy('price')
            ->get();

        if ($services->isEmpty()) {
            return response()->json([
                'msg' => '<option value="">Layanan tidak tersedia.</option>',
            ]);
        }

        $customPrices = $this->customPricesForUser(
            $request,
            $services->pluck('id')->all()
        );

        $list = '<option value="">Pilih...</option>';
        foreach ($services as $service) {
            $customPrice = $customPrices[(int) $service->id] ?? null;
            $effective = $this->customPriceCalculator->effectiveForService($service, $customPrice);

            $list .= '<option value="'.$service->id.'">ID: '.$service->id.' - '.e($service->name)
                .' - Rp. '.$this->currency($effective['price']).'</option>';
        }

        return response()->json(['msg' => $list]);
    }

    /**
     * CI Service::detail (POST service) — varian detail untuk form order
     * massal. Guest boleh; custom price hanya untuk user login.
     */
    public function detail(Request $request): JsonResponse
    {
        if (! $request->isMethod('POST') || $request->request->all() === []) {
            return response()->json(['msg' => [
                'type' => 'Default',
                'is_custom_price' => 0,
                'price' => 0,
                'min' => 0,
                'max' => 0,
                'description' => 'Invalid request.',
                'time' => 'Not Enough Data.',
            ]]);
        }

        $service = $this->activeService($request->input('service'));

        if (! $service) {
            $msg = [
                'type' => 'Default',
                'is_custom_price' => 0,
                'price' => 0,
                'min' => 0,
                'max' => 0,
                'description' => 'Deskripsi layanan.',
                'time' => 'Not Enough Data.',
            ];

            return response()->json(['msg' => $msg]);
        }

        $customPrice = $this->customPrice($request, $service->id);
        $description = str_replace('\r\nd', '', (string) $service->description);
        $effective = $this->customPriceCalculator->effectiveForService($service, $customPrice);
        $price = $effective['price'];
        $notes = $customPrice ? '<span style="color:red">[ Custom Price ]</span>' : '';

        $avgTime = $this->serviceAverage($service);
        $statsHtml = $this->serviceStatsHtml($service->id);
        $recentHtml = $this->recentSuccessHtml($service->id, 3);

        $detail = '';
        $detail .= htmlspecialchars((string) $service->name, ENT_QUOTES, 'UTF-8').'<br />';
        $detail .= '<b> Harga : Rp. '.$this->currency($price).' '.$notes.'</b>';
        $detail .= '<hr>';
        $detail .= '<b>Deskripsi : </b><br />'.nl2br(e($description)).'<br />';
        $detail .= '<hr>';
        $detail .= '<b>Waktu rata-rata : </b><br />'.$avgTime.'<br />';
        $detail .= $statsHtml;
        $detail .= '<hr>';
        if ($recentHtml) {
            $detail .= $recentHtml;
        }

        $msg = [
            'type' => $service->type,
            'is_custom_price' => $customPrice ? '1' : '0',
            'price' => $customPrice ? $price : $this->currency($service->price),
            'min' => 'Min :'.(int) $service->min,
            'max' => 'Max :'.(int) $service->max,
            'description' => $detail,
            'time' => $avgTime,
            'is_refill' => (int) $service->is_refill,
            'is_cancel' => (int) $service->is_cancel,
        ];

        return response()->json(['msg' => $msg]);
    }

    /**
     * CI Service::price (POST service, POST quantity) — hitung harga untuk
     * quantity: round(price/1000 * quantity) diformat ribuan. CI memakai
     * get_by_id TANPA syarat status aktif (layanan nonaktif tetap
     * dihitung) dan tanpa layanan -> msg '0'; dipertahankan apa adanya.
     * Guest boleh; custom price hanya untuk user login.
     */
    public function price(Request $request): JsonResponse
    {
        if (! $request->isMethod('POST') || $request->request->all() === []) {
            return response()->json(['msg' => '0']);
        }

        $serviceId = $request->input('service');

        $service = ($serviceId === null || $serviceId === '')
            ? null
            : Service::query()->select(['id', 'price'])->find($serviceId);

        if (! $service) {
            return response()->json(['msg' => '0']);
        }

        $quantity = is_numeric($request->input('quantity'))
            ? (int) $request->input('quantity')
            : 0;

        $customPrice = $this->customPrice($request, $service->id);
        $effective = $this->customPriceCalculator->effectiveForService($service, $customPrice);
        $price = (float) $effective['price'];

        $count = number_format(round(($price / 1000) * $quantity), 0, ',', '.');

        return response()->json(['msg' => $count]);
    }

    /**
     * Layanan aktif dengan hanya kolom publik (CI get_row status=1).
     */
    private function activeService(mixed $id, bool $withCategory = false): ?Service
    {
        if ($id === null || $id === '') {
            return null;
        }

        return Service::query()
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
            ->when($withCategory, fn ($query) => $query->with([
                'category' => fn ($q) => $q->select(['id', 'name']),
            ]))
            ->where('status', 1)
            ->find($id);
    }

    /**
     * Custom price milik user login (CI: user_id = user(); guest tidak
     * pernah cocok). Kolom profit custom_price hanya dibaca internal oleh
     * CustomPriceCalculator dan tidak pernah dikirim ke respons publik.
     */
    private function customPrice(Request $request, mixed $serviceId): ?CustomPrice
    {
        $user = $request->user();

        if (! $user) {
            return null;
        }

        return CustomPrice::query()
            ->select(['id', 'service_id', 'user_id', 'price', 'profit'])
            ->where('service_id', $serviceId)
            ->where('user_id', $user->id)
            ->first();
    }

    /**
     * Peta custom_price milik user login untuk sekumpulan service id.
     * Profit hanya untuk kalkulasi internal, tidak pernah dikirim keluar.
     *
     * @param  array<int|string>  $serviceIds
     * @return array<int, CustomPrice>
     */
    private function customPricesForUser(Request $request, array $serviceIds): array
    {
        $user = $request->user();

        if (! $user || $serviceIds === []) {
            return [];
        }

        $ids = array_values(array_map('intval', $serviceIds));

        return CustomPrice::query()
            ->select(['id', 'service_id', 'user_id', 'price', 'profit'])
            ->where('user_id', $user->id)
            ->whereIn('service_id', $ids)
            ->get()
            ->keyBy(fn (CustomPrice $customPrice): int => (int) $customPrice->service_id)
            ->all();
    }

    /**
     * Helper CI currency(): number_format($value, 0, ".", ".").
     */
    private function currency(mixed $value): string
    {
        return number_format((float) $value, 0, '.', '.');
    }

    private function statsCache(mixed $serviceId): ?ServiceStatsCache
    {
        return ServiceStatsCache::query()
            ->where('service_id', $serviceId)
            ->first();
    }

    /**
     * Replikasi helper CI get_service_average(): average_time_text cache
     * bila terisi, selain itu kolom service.time.
     */
    private function serviceAverage(Service $service): string
    {
        $cache = $this->statsCache($service->id);

        return ServiceAverage::resolve($cache?->average_time_text, $service->time ?? '');
    }

    /**
     * Replikasi helper CI get_service_stats_html() persis dari cache
     * statistik lokal.
     */
    private function serviceStatsHtml(mixed $serviceId): string
    {
        $cache = $this->statsCache($serviceId);

        $total_orders = $cache ? (int) $cache->total_orders : 0;
        $counts = [
            'Pending' => $cache ? (int) $cache->pending_count : 0,
            'In Progress' => $cache ? (int) $cache->in_progress_count : 0,
            'Processing' => $cache ? (int) $cache->processing_count : 0,
            'Success' => $cache ? (int) $cache->success_count : 0,
            'Partial' => $cache ? (int) $cache->partial_count : 0,
            'Error' => $cache ? (int) $cache->error_count : 0,
        ];

        $status_list = ['Pending', 'In Progress', 'Processing', 'Success', 'Partial', 'Error'];

        $colors = [
            'Total' => ['#4e73df', '#fff'],
            'Pending' => ['#f6c23e', '#1f2d3d'],
            'In Progress' => ['#0ea5a5', '#fff'],
            'Processing' => ['#20c997', '#fff'],
            'Success' => ['#1cc88a', '#fff'],
            'Partial' => ['#858796', '#fff'],
            'Error' => ['#e74a3b', '#fff'],
        ];

        $makeBadge = function ($label, $bg, $fg = '#fff') {
            return '<span style="
                display:inline-block;
                padding:4px 10px;
                border-radius:999px;
                background:'.$bg.';
                color:'.$fg.';
                font-weight:600;
                font-size:12px;
                line-height:1;
                margin-right:10px;
                margin-bottom:8px; /* jarak antar badge */
                vertical-align:middle;">'.$label.'</span>';
        };

        $html = '<b>Statistik Pesanan</b><br/>';
        $html .= $makeBadge('Total Pesanan', $colors['Total'][0], $colors['Total'][1]);
        $html .= '<span style="color:#2c3e50;">'.number_format((int) $total_orders).' pesanan</span><br/><br/>';

        foreach ($status_list as $st) {
            $cnt = (int) $counts[$st];
            $pct = ($total_orders > 0) ? round(($cnt / $total_orders) * 100, 2) : 0;
            $html .= $makeBadge($st, $colors[$st][0], $colors[$st][1]);
            $html .= '<span style="color:#2c3e50;">'.$pct.'% ('.number_format($cnt).' pesanan)</span><br/>';
        }

        return $html;
    }

    /**
     * Replikasi helper CI get_recent_success_html(). Di Laravel fungsi
     * global time_elapsed_string() tidak ada, sehingga cabang fallback
     * helper CI yang dipakai (unit terbesar "yang lalu").
     */
    private function recentSuccessHtml(mixed $serviceId, int $limit = 3): string
    {
        $cache = $this->statsCache($serviceId);
        $rows = [];
        if ($cache && ! empty($cache->recent_success_json)) {
            $decoded = json_decode((string) $cache->recent_success_json, true);
            if (is_array($decoded)) {
                $rows = array_slice($decoded, 0, $limit);
            }
        }

        if (empty($rows)) {
            return '';
        }

        $fallback_elapsed = function ($datetime) {
            $now = new \DateTime;
            $ago = new \DateTime($datetime);
            $diff = $now->diff($ago);

            $diff->w = floor($diff->d / 7);
            $diff->d -= $diff->w * 7;

            $string = [
                'y' => 'tahun',
                'm' => 'bulan',
                'w' => 'minggu',
                'd' => 'hari',
                'h' => 'jam',
                'i' => 'menit',
                's' => 'detik',
            ];
            foreach ($string as $k => &$v) {
                if ($diff->$k) {
                    $v = $diff->$k.' '.$v;
                } else {
                    unset($string[$k]);
                }
            }
            $string = array_slice($string, 0, 1);

            return $string ? implode(', ', $string).' yang lalu' : 'baru saja';
        };

        $html = '<br/><b>Pesanan Terakhir</b><br/>';
        $html .= '<ul style="margin:6px 0 0 18px;color:#4e73df;">';

        foreach ($rows as $row) {
            if (! empty($row['created_at']) && ! empty($row['updated_at'])) {
                $created = strtotime((string) $row['created_at']);
                $done = strtotime((string) $row['updated_at']);

                $dur_secs = max(0, ($done === false ? 0 : $done) - ($created === false ? 0 : $created));
                $days = floor($dur_secs / 86400);
                $hours = floor(($dur_secs % 86400) / 3600);
                $minutes = floor(($dur_secs % 3600) / 60);

                $dur_parts = [];
                if ($days > 0) {
                    $dur_parts[] = $days.' Hari';
                }
                if ($hours > 0) {
                    $dur_parts[] = $hours.' Jam';
                }
                if ($minutes > 0) {
                    $dur_parts[] = $minutes.' Menit';
                }
                if (empty($dur_parts)) {
                    $dur_parts[] = '0 Menit';
                }

                $dur = implode(' ', $dur_parts);
                $ago = $fallback_elapsed((string) $row['updated_at']);
                $qty = number_format((int) ($row['quantity'] ?? 0));
                $html .= '<li>Selesai dalam waktu '.$dur.', '.$ago.' (Jumlah Pesanan: '.$qty.')</li>';
            }
        }

        $html .= '</ul>';

        return $html;
    }

    /**
     * Statistik pesanan terstruktur dari cache yang sama dengan
     * serviceStatsHtml() — angka/logika tidak diubah, hanya bentuk data.
     *
     * @return array{total_orders: int, pending: int, in_progress: int, processing: int, success: int, partial: int, error: int}
     */
    private function serviceStats(mixed $serviceId): array
    {
        $cache = $this->statsCache($serviceId);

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
     * Pesanan sukses terakhir terstruktur dari cache yang sama dengan
     * recentSuccessHtml() — hanya field tampilan (jumlah, durasi, waktu).
     *
     * @return array<int, array{quantity: int, duration_seconds: int|null, updated_at: string}>
     */
    private function recentSuccess(mixed $serviceId, int $limit = 3): array
    {
        $cache = $this->statsCache($serviceId);
        $rows = [];

        if (! $cache || empty($cache->recent_success_json)) {
            return $rows;
        }

        $decoded = json_decode((string) $cache->recent_success_json, true);

        if (! is_array($decoded)) {
            return $rows;
        }

        foreach (array_slice($decoded, 0, $limit) as $row) {
            if (! is_array($row) || empty($row['created_at']) || empty($row['updated_at'])) {
                continue;
            }

            $created = strtotime((string) $row['created_at']);
            $done = strtotime((string) $row['updated_at']);

            $rows[] = [
                'quantity' => (int) ($row['quantity'] ?? 0),
                'duration_seconds' => $created !== false && $done !== false
                    ? max(0, $done - $created)
                    : null,
                'updated_at' => (string) $row['updated_at'],
            ];
        }

        return $rows;
    }
}
