<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\OrderList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class OrderHistoryController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $status = $request->query('status');

        $orders = OrderList::query()
            ->where('user_id', $request->user()->id)
            ->when(
                is_string($status) && $status !== '',
                fn (Builder $query) => $query->where('status', $status)
            )
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (OrderList $order): array => $this->safeOrder($order, false));

        return Inertia::render('user/order/history', [
            'orders' => $orders,
            'filters' => [
                'status' => is_string($status) ? $status : '',
            ],
        ]);
    }

    public function show(Request $request, int|string $id): InertiaResponse|JsonResponse
    {
        $order = OrderList::query()
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if ($request->wantsJson()) {
            return response()->json(['order' => $this->safeOrder($order, true)]);
        }

        return Inertia::render('user/order/detail', [
            'order' => $this->safeOrder($order, true),
        ]);
    }

    /**
     * Field aman eksplisit yang boleh dikirim ke React.
     *
     * Field sensitif server/provider (api_id, api_order_id, api_log_order,
     * api_log_status) dan field internal (profit, total_refund, is_refill,
     * is_cancel, ip_address, next_refill, next_cancel) tidak pernah dikirim.
     */
    private function safeOrder(OrderList $order, bool $detail): array
    {
        $data = [
            'id' => $order->id,
            'service_id' => $order->service_id,
            'service' => $order->service,
            'target' => $order->target,
            'quantity' => $order->quantity,
            'price' => $order->price,
            'status' => $order->status,
            'start_count' => $order->start_count,
            'remains' => $order->remains,
            'created_at' => $order->created_at,
        ];

        if ($detail) {
            $data['updated_at'] = $order->updated_at;
            $data['custom_comments'] = $order->custom_comments;
            $data['is_api'] = $order->is_api;
            $data['is_refund'] = $order->is_refund;
        }

        return $data;
    }
}
