<?php

namespace App\Http\Controllers\Api\Rest\V1;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposit\DepositCreationException;
use App\Services\Deposit\DepositCreationService;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DepositController extends Controller
{
    public function __construct(
        private DepositCreationService $depositCreationService
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $query = Deposit::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', trim((string) $request->input('status')));
        }

        $paginator = $query->paginate($this->resolvePerPage($request));

        $data = collect($paginator->items())
            ->map(fn (Deposit $deposit): array => $this->formatDeposit($deposit))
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

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'method_id' => ['required', 'numeric'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'phone_number' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->depositCreationService->create($user, [
                'method_id' => $validated['method_id'],
                'amount' => $validated['amount'],
                'phone_number' => $validated['phone_number'] ?? null,
            ]);
        } catch (DepositCreationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $deposit = $result['deposit'];

        return response()->json([
            'data' => [
                'id' => (int) $deposit->id,
                'amount' => $this->numericAmount($deposit->amount),
                'status' => $deposit->status !== null ? (string) $deposit->status : 'Pending',
                'redirect_url' => $result['redirect_url'] ?? null,
                'qrcode_url' => $result['qrcode_url'] ?? null,
                'invoice_url' => '/deposit/' . $deposit->id . '/invoice',
            ],
        ], 201);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $deposit = Deposit::query()
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        if (! $deposit) {
            return response()->json(['message' => 'Data tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $this->formatDeposit($deposit)]);
    }

    private function formatDeposit(Deposit $deposit): array
    {
        $createdAt = $deposit->created_at;

        if ($createdAt instanceof DateTimeInterface) {
            $createdAt = $createdAt->format('Y-m-d H:i:s');
        }

        return [
            'id' => (int) $deposit->id,
            'amount' => $this->numericAmount($deposit->amount),
            'status' => $deposit->status !== null ? (string) $deposit->status : null,
            'deposit_method_id' => (int) $deposit->deposit_method_id,
            'created_at' => $createdAt !== null ? (string) $createdAt : null,
        ];
    }

    private function numericAmount(mixed $value): int|float
    {
        $amount = (float) $value;

        return $amount == floor($amount) ? (int) $amount : $amount;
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
