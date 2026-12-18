<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\OrderList;
use App\Models\Service;
use App\Models\User;
use App\Support\LegacyText;
use App\Support\ServiceAverage;
use Illuminate\Support\Facades\DB;

class LandingController extends Controller
{
    public function __invoke()
    {
        return inertia('guest/Landing', [
            'stats' => [
                'totalUser' => $this->countOrZero(fn () => User::count()),
                'totalOrder' => $this->countOrZero(fn () => OrderList::count()),
                'totalService' => $this->countOrZero(fn () => Service::where('status', 1)->count()),
            ],
            'topServices' => $this->topServices(),
        ]);
    }

    /**
     * Layanan terlaris bulan berjalan (GLOBAL) untuk section "Daftar Layanan
     * Terbaik" di landing page — pola query sama dengan DashboardController
     * prop `top`, tetapi limit 9 dan hanya field publik aman untuk kartu.
     *
     * @return list<array{id: int, name: string, total: int, rupiah: float, price: float, type: string, average_time: string, min: int, max: int}>
     */
    private function topServices(): array
    {
        try {
            $now = now();

            return DB::table('service')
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
                    'service.min',
                    'service.max',
                )
                ->orderByDesc('total')
                ->orderByDesc('rupiah')
                ->limit(9)
                ->selectRaw('service.id AS id, service.name AS name, COUNT(order_list.price) AS total, COALESCE(SUM(order_list.price), 0) AS rupiah')
                ->addSelect([
                    'service.price',
                    'service.type',
                    'service.time',
                    'service_stats_cache.average_time_text',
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
                    'average_time' => ServiceAverage::resolve($row->average_time_text ?? null, $row->time ?? null),
                    'min' => (int) ($row->min ?? 0),
                    'max' => (int) ($row->max ?? 0),
                ])
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function countOrZero(callable $callback): int
    {
        try {
            return (int) $callback();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
