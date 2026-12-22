<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\BankMutation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin log mutasi bank — port CI admin/Log_bank_mutation@index (read-only).
 *
 * Daftar field pada controller CI sudah basi terhadap skema nyata (CI memakai
 * code/bank/transid/date padahal tabel bank_mutation berisi
 * type/name/transaction_id/description/amount/status/created_at, sesuai view
 * CI). Di sini kolom nyata yang dipakai, dengan filter sederhana
 * search/type/status/tanggal. Kolom amount bertipe varchar pada skema,
 * jadi nilainya dipertahankan sebagai string persis dari DB.
 *
 * Otorisasi route (auth:admin + level owner, seperti CI) diwiring mandor.
 */
class LogBankMutationController extends Controller
{
    use AuthorizesAdminOwner;

    /** @var list<string> */
    public const TYPES = ['bank', 'emoney'];

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));
        $type = (string) $request->query('type', '');
        $status = (string) $request->query('status', '');
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $logsQuery = BankMutation::query()
            ->when(in_array($type, self::TYPES, true), fn ($query) => $query->where('type', $type))
            ->when(in_array($status, ['0', '1'], true), fn ($query) => $query->where('status', (int) $status))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('transaction_id', 'like', '%'.$search.'%')
                        ->orWhere('description', 'like', '%'.$search.'%')
                        ->orWhere('reference', 'like', '%'.$search.'%');
                });
            })
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1, fn ($query) => $query->where('created_at', '>=', $dateFrom.' 00:00:00'))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1, fn ($query) => $query->where('created_at', '<=', $dateTo.' 23:59:59'));

        $logs = $this->applyTableSort($logsQuery, $request, 'id', 'desc', 'bank_mutation')
            ->select([
                'id', 'type', 'name', 'transaction_id', 'amount', 'description',
                'reference', 'status', 'created_at', 'updated_at',
            ])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (BankMutation $log): array => [
                'id' => (int) $log->id,
                'type' => $log->type,
                'name' => $log->name,
                'transaction_id' => $log->transaction_id,
                // varchar pada skema: pertahankan persis, jangan di-cast float.
                'amount' => $log->amount,
                'description' => $log->description,
                'reference' => $log->reference,
                'status' => (int) $log->status,
                'created_at' => $log->created_at,
                'updated_at' => $log->updated_at,
            ]);

        return Inertia::render('admin/bank-mutations/Index', [
            'logs' => $logs,
            'filters' => [
                'search' => $search,
                'type' => $type,
                'status' => $status,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'types' => self::TYPES,
            'statuses' => [0, 1],
        ]);
    }
}
