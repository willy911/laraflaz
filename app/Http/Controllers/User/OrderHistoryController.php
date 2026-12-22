<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\OrderList;
use App\Services\Legacy\LegacyOrderActionException;
use App\Services\Legacy\OrderActionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class OrderHistoryController extends Controller
{
    private const HISTORY_PATH = '/order/history';

    private const REFILL_SUCCESS_MESSAGE = 'Refill berhasil diproses';

    private const CANCEL_SUCCESS_MESSAGE = 'Cancel berhasil diproses, Mohon tunggu 10-20 Menit';

    /** Cooldown cancel user Flazpedia setelah cancel web berhasil: 24 jam. */
    private const CANCEL_COOLDOWN_MINUTES = 1440;

    /** Status (lowercase, sudah trim) yang mengizinkan refill. */
    private const REFILL_ALLOWED_STATUSES = ['success', 'completed'];

    /** Status (lowercase, sudah trim) yang melarang cancel. */
    private const CANCEL_BLOCKED_STATUSES = ['error', 'partial', 'success', 'completed'];

    public function __construct(
        private readonly OrderActionService $orderActionService,
    ) {}

    public function index(Request $request): InertiaResponse
    {
        $status = $request->query('status');
        $search = $this->searchTerm($request->query('search', ''));
        $like = '%'.addcslashes($search, '\\%_').'%';

        $query = OrderList::query()
            ->where('user_id', $request->user()->id)
            ->when(
                is_string($status) && $status !== '',
                fn (Builder $query) => $query->where('status', $status)
            )
            ->when(
                $search !== '',
                function (Builder $query) use ($like): void {
                    $query->where(function (Builder $inner) use ($like): void {
                        $inner->where('order_list.id', 'like', $like)
                            ->orWhere('order_list.target', 'like', $like)
                            ->orWhere('order_list.service', 'like', $like);
                    });
                }
            );

        $this->applyTableSort($query, $request, 'id', 'desc', 'order_list');

        $orders = $query
            ->paginate(15)
            ->withQueryString()
            ->through(fn (OrderList $order): array => $this->safeOrder($order, false));

        return Inertia::render('user/order/history', [
            'orders' => $orders,
            'filters' => [
                'status' => is_string($status) ? $status : '',
                'search' => $search,
            ],
        ]);
    }

    private function searchTerm(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        return trim($value);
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

    public function refill(Request $request, int|string $id): JsonResponse|RedirectResponse
    {
        $isJson = $this->isJsonActionRequest($request);
        $user = $request->user();

        $order = OrderList::query()
            ->where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (! $order) {
            return $isJson
                ? $this->jsonActionError('Pesanan tidak ditemukan', 404)
                : $this->redirectHistoryError('Pesanan tidak ditemukan.');
        }

        if ((int) $order->is_refill !== 1 || ! $this->statusAllowsRefill($order)) {
            return $isJson
                ? $this->jsonActionError('Refill belum bisa digunakan.', 422)
                : $this->redirectHistoryError('Refill belum bisa digunakan.');
        }

        try {
            $result = $this->orderActionService->requestRefill($user, (int) $order->id);
        } catch (LegacyOrderActionException $e) {
            if ($isJson) {
                return $this->jsonActionError(
                    $e->getMessage(),
                    $e->getMessage() === 'Pesanan tidak ditemukan' ? 404 : 422
                );
            }

            return $this->redirectHistoryError($e->getMessage());
        }

        if ($isJson) {
            return response()->json([
                'status' => true,
                'message' => self::REFILL_SUCCESS_MESSAGE,
                'data' => [
                    'refill_id' => (int) ($result['refill_id'] ?? 0),
                    'order_id' => (int) ($result['order_id'] ?? $order->id),
                ],
            ]);
        }

        return $this->redirectHistorySuccess(self::REFILL_SUCCESS_MESSAGE);
    }

    public function cancel(Request $request, int|string $id): JsonResponse|RedirectResponse
    {
        $isJson = $this->isJsonActionRequest($request);
        $user = $request->user();

        $order = OrderList::query()
            ->where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (! $order) {
            return $isJson
                ? $this->jsonActionError('Pesanan tidak ditemukan', 404)
                : $this->redirectHistoryError('Pesanan tidak ditemukan.');
        }

        if ((int) $order->is_cancel !== 1 || ! $this->statusAllowsCancel($order)) {
            return $isJson
                ? $this->jsonActionError('Pesanan tidak dapat dibatalkan.', 422)
                : $this->redirectHistoryError('Pesanan tidak dapat dibatalkan.');
        }

        try {
            $result = $this->orderActionService->requestCancel(
                $user,
                (int) $order->id,
                self::CANCEL_COOLDOWN_MINUTES
            );
        } catch (LegacyOrderActionException $e) {
            if ($isJson) {
                return $this->jsonActionError(
                    $e->getMessage(),
                    $e->getMessage() === 'Pesanan tidak ditemukan' ? 404 : 422
                );
            }

            return $this->redirectHistoryError($e->getMessage());
        }

        if ($isJson) {
            return response()->json([
                'status' => true,
                'message' => self::CANCEL_SUCCESS_MESSAGE,
                'data' => [
                    'cancel_id' => (int) ($result['cancel_id'] ?? 0),
                    'order_id' => (int) ($result['order_id'] ?? $order->id),
                ],
            ]);
        }

        return $this->redirectHistorySuccess(self::CANCEL_SUCCESS_MESSAGE);
    }

    /**
     * Request JSON murni mendapat JSON; request Inertia (header X-Inertia)
     * tetap redirect + flash walau menerima Accept JSON.
     */
    private function isJsonActionRequest(Request $request): bool
    {
        return ($request->wantsJson() || $request->expectsJson())
            && ! $request->headers->has('X-Inertia');
    }

    private function jsonActionError(string $message, int $status): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => $message,
        ], $status);
    }

    private function redirectHistorySuccess(string $message): RedirectResponse
    {
        return redirect(self::HISTORY_PATH)->with('responseSuccess', $message);
    }

    private function redirectHistoryError(string $message): RedirectResponse
    {
        return redirect(self::HISTORY_PATH)->with('responseError', $message);
    }

    /**
     * Field aman eksplisit yang boleh dikirim ke React.
     *
     * Field sensitif server/provider (api_id, api_order_id, api_log_order,
     * api_log_status) dan field internal (profit, total_refund, ip_address,
     * next_refill, next_cancel) tidak pernah dikirim pada detail. Khusus list
     * riwayat (bukan detail), React menerima flag kelayakan tombol aksi:
     * is_refill/is_cancel (bool), next_refill/next_cancel (raw DB), serta
     * refill_available/cancel_available (bool).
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
        } else {
            $data['is_refill'] = (int) $order->is_refill === 1;
            $data['is_cancel'] = (int) $order->is_cancel === 1;
            $data['next_refill'] = $order->next_refill !== null ? (string) $order->next_refill : null;
            $data['next_cancel'] = $order->next_cancel !== null ? (string) $order->next_cancel : null;
            $data['refill_available'] = $this->refillAvailable($order);
            $data['cancel_available'] = $this->cancelAvailable($order);
        }

        return $data;
    }

    private function normalizedStatus(OrderList $order): string
    {
        return strtolower(trim((string) $order->status));
    }

    private function statusAllowsRefill(OrderList $order): bool
    {
        return in_array($this->normalizedStatus($order), self::REFILL_ALLOWED_STATUSES, true);
    }

    private function statusAllowsCancel(OrderList $order): bool
    {
        return ! in_array($this->normalizedStatus($order), self::CANCEL_BLOCKED_STATUSES, true);
    }

    private function refillAvailable(OrderList $order): bool
    {
        return (int) $order->is_refill === 1
            && $this->statusAllowsRefill($order)
            && $this->cooldownPassed($order->next_refill);
    }

    private function cancelAvailable(OrderList $order): bool
    {
        return (int) $order->is_cancel === 1
            && $this->statusAllowsCancel($order)
            && $this->cooldownPassed($order->next_cancel);
    }

    /**
     * Semantik legacy: time() > strtotime(next_*). Nilai kosong/tak terbaca
     * dianggap lolos (tersedia).
     */
    private function cooldownPassed(mixed $value): bool
    {
        if ($value === null || trim((string) $value) === '') {
            return true;
        }

        $timestamp = strtotime((string) $value);

        if ($timestamp === false) {
            return true;
        }

        return now()->getTimestamp() > $timestamp;
    }
}
