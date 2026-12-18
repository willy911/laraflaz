<?php

namespace App\Http\Controllers\Api\Rest\V1;

use App\Http\Controllers\Controller;
use App\Models\OrderList;
use App\Models\User;
use App\Services\Legacy\LegacyOrderActionException;
use App\Services\Legacy\OrderActionService;
use App\Services\Order\OrderPlacementException;
use App\Services\Order\OrderPlacementService;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        private OrderPlacementService $orderPlacementService,
        private OrderActionService $orderActionService
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'service_id' => ['required', 'numeric'],
            'target' => ['required', 'string'],
            'quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $data = [
            'service_id' => $validated['service_id'],
            'target' => $validated['target'],
            'quantity' => $validated['quantity'],
        ];

        // Field opsional yang diterima OrderPlacementService::place().
        $optionalFields = [
            'comments',
            'custom_comments',
            'custom_comment',
            'custom_link',
            'usernames',
            'inputMentions',
            'mentions',
            'hashtags',
            'hastag',
            'hashtag',
            'inputMentionsHashtag',
            'poll',
            'inputPoll',
            'username',
            'inputCommentLikes',
            'mentions_custom_list',
            'inputMentionsCustomList',
            'mentionsCustomList',
            'comment_replies',
            'custom_comments_package',
            'inputCustomCommentsPackage',
        ];

        foreach ($optionalFields as $field) {
            if ($request->has($field)) {
                $data[$field] = $request->input($field);
            }
        }

        $data['ip_address'] = $request->filled('ip_address')
            ? $request->input('ip_address')
            : $request->ip();

        try {
            $order = $this->orderPlacementService->place($user, $data, 'api');
        } catch (OrderPlacementException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->formatOrder($order)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $query = OrderList::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', trim((string) $request->input('status')));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));

            $query->where(function ($query) use ($search): void {
                $query->where('target', 'like', '%' . $search . '%');

                if (is_numeric($search)) {
                    $query->orWhere('id', (int) $search);
                }
            });
        }

        $paginator = $query->paginate($this->resolvePerPage($request));

        $data = collect($paginator->items())
            ->map(fn (OrderList $order): array => $this->formatOrder($order))
            ->values()
            ->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $order = OrderList::query()
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        if (! $order) {
            return response()->json(['message' => 'Data tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $this->formatOrder($order)]);
    }

    public function cancel(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        try {
            $result = $this->orderActionService->requestCancel($user, (int) $id);
        } catch (LegacyOrderActionException $e) {
            return $this->actionFailure($e);
        }

        return response()->json([
            'data' => [
                'order_id' => (int) ($result['order_id'] ?? (int) $id),
                'cancel_id' => isset($result['cancel_id']) ? (int) $result['cancel_id'] : null,
                'message' => (string) ($result['msg'] ?? $result['message'] ?? ''),
            ],
        ]);
    }

    public function refill(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        try {
            $result = $this->orderActionService->requestRefill($user, (int) $id);
        } catch (LegacyOrderActionException $e) {
            return $this->actionFailure($e);
        }

        return response()->json([
            'data' => [
                'order_id' => (int) ($result['order_id'] ?? (int) $id),
                'refill_id' => isset($result['refill_id']) ? (int) $result['refill_id'] : null,
                'message' => (string) ($result['msg'] ?? $result['message'] ?? ''),
            ],
        ]);
    }

    private function actionFailure(LegacyOrderActionException $e): JsonResponse
    {
        if ($e->getMessage() === 'Pesanan tidak ditemukan') {
            return response()->json(['message' => 'Data tidak ditemukan.'], 404);
        }

        return response()->json(['message' => $e->getMessage()], 422);
    }

    private function formatOrder(OrderList $order): array
    {
        $createdAt = $order->created_at;

        if ($createdAt instanceof DateTimeInterface) {
            $createdAt = $createdAt->format('Y-m-d H:i:s');
        }

        return [
            'id' => (int) $order->id,
            'service_id' => (int) $order->service_id,
            'target' => $order->target !== null ? (string) $order->target : null,
            'quantity' => (int) $order->quantity,
            'price' => (float) $order->price,
            'status' => $order->status !== null ? (string) $order->status : null,
            'created_at' => $createdAt !== null ? (string) $createdAt : null,
        ];
    }

    private function resolvePerPage(Request $request): int
    {
        $perPage = $request->input('per_page', 50);

        if (! is_numeric($perPage)) {
            return 50;
        }

        return max(1, min(100, (int) $perPage));
    }
}
