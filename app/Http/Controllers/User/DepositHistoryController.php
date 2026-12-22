<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class DepositHistoryController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $status = $request->query('status');

        $query = Deposit::query()
            ->select('deposit.*')
            ->with('method:id,name')
            ->leftJoin('deposit_method', 'deposit_method.id', '=', 'deposit.deposit_method_id')
            ->where('deposit.user_id', $request->user()->id)
            ->when(
                is_string($status) && $status !== '',
                fn (Builder $query) => $query->where('deposit.status', $status)
            );

        $this->applyTableSort($query, $request, 'id', 'desc', 'deposit', [
            'deposit_method_name' => 'deposit_method.name',
        ]);

        $deposits = $query
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Deposit $deposit): array => $this->safeDeposit($deposit));

        return Inertia::render('user/deposit/history', [
            'deposits' => $deposits,
            'filters' => [
                'status' => is_string($status) ? $status : '',
            ],
        ]);
    }

    public function show(Request $request, int|string $id): InertiaResponse|JsonResponse
    {
        $deposit = Deposit::query()
            ->with('method:id,name')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if ($request->wantsJson()) {
            return response()->json(['deposit' => $this->safeDeposit($deposit)]);
        }

        return Inertia::render('user/deposit/detail', [
            'deposit' => $this->safeDeposit($deposit),
        ]);
    }

    /**
     * Field aman eksplisit yang boleh dikirim ke React.
     *
     * Field gateway internal (payment_gateway_response,
     * payment_gateway_callback, reference) tidak pernah dikirim.
     */
    private function safeDeposit(Deposit $deposit): array
    {
        return [
            'id' => $deposit->id,
            'deposit_method_id' => $deposit->deposit_method_id,
            'deposit_method_name' => $deposit->method?->name,
            'amount' => $deposit->amount,
            'balance' => $deposit->balance,
            'status' => $deposit->status,
            'phone_number' => $deposit->phone_number,
            'created_at' => $deposit->created_at,
            'updated_at' => $deposit->updated_at,
        ];
    }
}
