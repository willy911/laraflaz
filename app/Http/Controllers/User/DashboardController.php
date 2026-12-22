<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Support\LegacyText;
use App\Support\SafeHtml;
use App\Support\ServiceAverage;
use App\Support\UsernameMask;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Dashboard pengguna — port CI `Auth@index` cabang login
 * (flazpedia.com/application/controllers/Auth.php:15-87, view
 * public/auth/index.php).
 *
 * Data mengikuti CI:
 *  - widget_order: SUM(price)/COUNT(id) order milik user login.
 *  - widget_deposit: SUM(amount)/COUNT(id) deposit status Success
 *    milik user login. Di CI data ini dimuat tetapi tidak dirender
 *    view dashboard maupun template header (vertical/horizontal);
 *    tetap dikirim sebagai prop sesuai kontrak unit ini.
 *  - recomended: service_recommended JOIN service aktif (inner join,
 *    status=1), urut nama ASC, limit 50.
 *  - top: layanan terlaris bulan berjalan GLOBAL — service RIGHT JOIN
 *    order_list bulan ini, GROUP BY service, urut total DESC lalu
 *    rupiah DESC, limit 10 (klausa WHERE CI menyaring baris yatim
 *    dari right join, sehingga efektif layanan aktif yang punya
 *    order bulan ini).
 *  - info: info terbaru 5 (id DESC).
 *  - table/banner: semua banner.
 *  - log: service_log terbaru 5. Di CI dimuat (`$log`) tetapi tidak
 *    dipakai view dashboard/template header; tetap dikirim sebagai
 *    prop aman sesuai kontrak unit ini.
 *  - lastOrders: 10 order terbaru (order_list LEFT JOIN user) untuk
 *    marquee dashboard ala wuzzuser; hanya username yang di-mask
 *    server-side (App\Support\UsernameMask, fallback 'User' saat kosong)
 *    + nama layanan (tanpa target/id/field sensitif; username mentah
 *    tidak pernah dikirim ke browser).
 *  - recomended & top diperkaya field layanan publik (price, type,
 *    time, average_time, is_refill, is_cancel, min, max) untuk kartu
 *    layanan. `time` tetap nilai mentah service.time; `average_time`
 *    memakai service_stats_cache.average_time_text bila terisi dengan
 *    fallback ke service.time (lihat App\Support\ServiceAverage).
 *
 * Keamanan: hanya field aman yang dikirim. password/pin/api_key/token
 * dan field sensitif lain tidak pernah disertakan; saldo/widget
 * selalu dibatasi user login ($request->user()).
 */
class DashboardController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $user = $request->user();
        $userId = $user !== null ? (int) $user->id : 0;

        $widgetOrder = DB::table('order_list')
            ->where('user_id', $userId)
            ->selectRaw('COALESCE(SUM(price), 0) AS rupiah, COUNT(id) AS total')
            ->first();

        $widgetDeposit = DB::table('deposit')
            ->where('user_id', $userId)
            ->where('status', 'Success')
            ->selectRaw('COALESCE(SUM(amount), 0) AS rupiah, COUNT(id) AS total')
            ->first();

        $now = now();

        return Inertia::render('user/dashboard', [
            'profile' => [
                'id' => $user !== null ? (int) $user->id : null,
                'username' => $user !== null && $user->username !== null ? (string) $user->username : null,
                'full_name' => $user !== null && $user->full_name !== null ? (string) $user->full_name : null,
                'balance' => $user !== null ? (float) $user->balance : 0.0,
                'level' => $user !== null && $user->level !== null ? (string) $user->level : null,
            ],
            'widgetOrder' => [
                'rupiah' => (float) ($widgetOrder->rupiah ?? 0),
                'total' => (int) ($widgetOrder->total ?? 0),
            ],
            'widgetDeposit' => [
                'rupiah' => (float) ($widgetDeposit->rupiah ?? 0),
                'total' => (int) ($widgetDeposit->total ?? 0),
            ],
            'recomended' => DB::table('service_recommended')
                ->join('service', 'service.id', '=', 'service_recommended.service_id')
                ->leftJoin('service_stats_cache', 'service_stats_cache.service_id', '=', 'service.id')
                ->where('service.status', 1)
                ->orderBy('service.name')
                ->limit(50)
                ->get([
                    'service_recommended.service_id',
                    'service.name',
                    'service.price',
                    'service.type',
                    'service.time',
                    'service_stats_cache.average_time_text',
                    'service.is_refill',
                    'service.is_cancel',
                    'service.min',
                    'service.max',
                ])
                ->map(fn ($row): array => [
                    'service_id' => (int) $row->service_id,
                    'id' => (int) $row->service_id,
                    'name' => (string) LegacyText::repairName((string) $row->name),
                    'price' => (float) ($row->price ?? 0),
                    'type' => $row->type !== null ? (string) $row->type : 'Default',
                    'time' => $row->time !== null ? (string) $row->time : '',
                    'average_time' => ServiceAverage::resolve($row->average_time_text ?? null, $row->time ?? null),
                    'is_refill' => (bool) $row->is_refill,
                    'is_cancel' => (bool) $row->is_cancel,
                    'min' => (int) ($row->min ?? 0),
                    'max' => (int) ($row->max ?? 0),
                ])
                ->all(),
            'top' => DB::table('service')
                ->rightJoin('order_list', 'order_list.service_id', '=', 'service.id')
                ->leftJoin('service_stats_cache', 'service_stats_cache.service_id', '=', 'service.id')
                ->where('service.status', 1)
                ->whereMonth('order_list.created_at', $now->month)
                ->whereYear('order_list.created_at', $now->year)
                ->groupBy(
                    'service.id',
                    'service.name',
                    'service.price',
                    'service.type',
                    'service.time',
                    'service_stats_cache.average_time_text',
                    'service.is_refill',
                    'service.is_cancel',
                    'service.min',
                    'service.max',
                )
                ->orderByDesc('total')
                ->orderByDesc('rupiah')
                ->limit(10)
                ->selectRaw('service.id AS id, service.name AS name, COUNT(order_list.price) AS total, COALESCE(SUM(order_list.price), 0) AS rupiah')
                ->addSelect([
                    'service.price',
                    'service.type',
                    'service.time',
                    'service_stats_cache.average_time_text',
                    'service.is_refill',
                    'service.is_cancel',
                    'service.min',
                    'service.max',
                ])
                ->get()
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'name' => (string) LegacyText::repairName((string) $row->name),
                    'total' => (int) $row->total,
                    'rupiah' => (float) $row->rupiah,
                    'price' => (float) ($row->price ?? 0),
                    'type' => $row->type !== null ? (string) $row->type : 'Default',
                    'time' => $row->time !== null ? (string) $row->time : '',
                    'average_time' => ServiceAverage::resolve($row->average_time_text ?? null, $row->time ?? null),
                    'is_refill' => (bool) $row->is_refill,
                    'is_cancel' => (bool) $row->is_cancel,
                    'min' => (int) ($row->min ?? 0),
                    'max' => (int) ($row->max ?? 0),
                ])
                ->all(),
            'lastOrders' => DB::table('order_list')
                ->leftJoin('user', 'user.id', '=', 'order_list.user_id')
                ->orderByDesc('order_list.id')
                ->limit(10)
                ->get(['order_list.service', 'user.username'])
                ->map(function ($row): array {
                    $masked = UsernameMask::mask($row->username !== null ? (string) $row->username : null);

                    return [
                        'user' => $masked !== '' ? $masked : 'User',
                        'service' => (string) LegacyText::repairName((string) ($row->service ?? '')),
                    ];
                })
                ->all(),
            'banners' => DB::table('banner')
                ->orderBy('id')
                ->get(['image', 'url'])
                ->map(fn ($row): array => [
                    'image' => $row->image !== null ? (string) $row->image : null,
                    'url' => $row->url !== null ? (string) $row->url : null,
                ])
                ->all(),
            'infos' => DB::table('info')
                ->orderByDesc('id')
                ->limit(5)
                ->get(['category', 'content', 'created_at'])
                ->map(fn ($row): array => [
                    'category' => $row->category !== null ? (string) $row->category : null,
                    'content' => $row->content !== null ? SafeHtml::sanitize((string) $row->content) : null,
                    'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
                ])
                ->all(),
            'logs' => DB::table('service_log')
                ->orderByDesc('id')
                ->limit(5)
                ->get(['id', 'service_id', 'name', 'type', 'update_type', 'note', 'updated_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'service_id' => $row->service_id !== null ? (int) $row->service_id : null,
                    'name' => $row->name !== null ? LegacyText::repairName((string) $row->name) : null,
                    'type' => $row->type !== null ? (string) $row->type : null,
                    'update_type' => $row->update_type !== null ? (string) $row->update_type : null,
                    'note' => $row->note !== null ? (string) $row->note : null,
                    'updated_at' => $row->updated_at !== null ? (string) $row->updated_at : null,
                ])
                ->all(),
        ]);
    }
}
