<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\OrderList;
use App\Models\Service;
use App\Models\User;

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
        ]);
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
