<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Models\DepositMethodeParam;
use App\Services\Deposit\DepositCreationException;
use App\Services\Deposit\DepositCreationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class DepositController extends Controller
{
    public function __construct(
        private readonly DepositCreationService $depositCreationService,
    ) {}

    public function create(Request $request): InertiaResponse
    {
        $methodModels = DepositMethod::query()
            ->where('status', 1)
            ->where('type', '!=', 'direct')
            ->orderBy('id')
            ->get();

        $methodIds = $methodModels->pluck('id')->all();

        $paramsByMethod = $methodIds === []
            ? collect()
            : DepositMethodeParam::query()
                ->whereIn('methode_id', $methodIds)
                ->orderBy('id')
                ->get()
                ->groupBy('methode_id');

        $methods = $methodModels
            ->map(static function (DepositMethod $method) use ($paramsByMethod): array {
                $params = $paramsByMethod->get($method->id, collect());

                return [
                    'id' => $method->id,
                    'name' => $method->name,
                    'category' => $method->category,
                    'description' => $method->description,
                    'min_deposit' => $method->min_deposit,
                    'type' => $method->type,
                    'image' => $method->image,
                    'rate' => (float) $method->rate,
                    'params' => $params
                        ->map(static fn (DepositMethodeParam $param): array => [
                            'pertama' => (float) $param->pertama,
                            'kedua' => (float) $param->kedua,
                            'rate_key' => (float) $param->rate_key,
                            'type' => (string) ($param->type ?? ''),
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->all();

        $pending = Deposit::query()
            ->with('method:id,name')
            ->where('user_id', $request->user()->id)
            ->where('status', 'Pending')
            ->orderBy('id')
            ->first();

        return Inertia::render('user/deposit/new', [
            'methods' => $methods,
            'pendingDeposit' => $pending ? $this->safeDeposit($pending) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse|SymfonyResponse
    {
        $validated = $request->validate([
            'method_id' => ['required', 'numeric'],
            'amount' => ['required', 'numeric', 'min:1'],
            'phone_number' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->depositCreationService->create($request->user(), [
                'method_id' => (int) $validated['method_id'],
                'amount' => $validated['amount'],
                'phone_number' => $validated['phone_number'] ?? null,
            ]);
        } catch (DepositCreationException $e) {
            return back()
                ->withErrors(['method_id' => $e->getMessage()])
                ->with('responseError', $e->getMessage())
                ->withInput();
        }

        $message = 'Deposit berhasil dibuat. Silakan selesaikan pembayaran.';
        $redirectUrl = $result['redirect_url'] ?? null;

        if ($this->isHttpUrl($redirectUrl)) {
            session()->flash('responseSuccess', $message);

            return Inertia::location(trim((string) $redirectUrl));
        }

        return redirect('/deposit/'.$result['deposit']->id.'/invoice')
            ->with('responseSuccess', $message);
    }

    public function invoice(Request $request, int|string $id): InertiaResponse
    {
        $deposit = Deposit::query()
            ->with('method:id,name,category,description')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        [$redirectUrl, $qrcodeUrl] = $this->extractUrls($deposit->payment_gateway_response);

        $safe = $this->safeDeposit($deposit, true);
        $safe['redirect_url'] = $redirectUrl;
        $safe['qrcode_url'] = $qrcodeUrl;

        return Inertia::render('user/deposit/invoice', [
            'deposit' => $safe,
            'redirect_url' => $redirectUrl,
            'qrcode_url' => $qrcodeUrl,
        ]);
    }

    public function cancel(Request $request, int|string $id): RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! Hash::check((string) $validated['password'], (string) $request->user()->password)) {
            return back()
                ->withErrors(['password' => 'Password salah'])
                ->with('responseError', 'Password salah');
        }

        $canceled = DB::transaction(function () use ($request, $id): bool {
            $deposit = Deposit::query()
                ->where('id', $id)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->first();

            if (! $deposit || $deposit->status !== 'Pending') {
                return false;
            }

            $deposit->forceFill([
                'status' => 'Canceled',
                'updated_at' => now()->toDateTimeString(),
            ])->save();

            return true;
        });

        if (! $canceled) {
            return back()
                ->withErrors(['deposit' => 'Deposit tidak dapat dibatalkan.'])
                ->with('responseError', 'Deposit tidak dapat dibatalkan.');
        }

        return redirect('/deposit/history')
            ->with('responseSuccess', 'Permintaan deposit berhasil dibatalkan.');
    }

    /**
     * Field aman eksplisit yang boleh dikirim ke React. Respons gateway
     * mentah (payment_gateway_response/callback) tidak pernah dikirim utuh.
     */
    private function safeDeposit(Deposit $deposit, bool $withMethodDetail = false): array
    {
        $safe = [
            'id' => $deposit->id,
            'deposit_method_id' => $deposit->deposit_method_id,
            'amount' => $deposit->amount,
            'balance' => $deposit->balance,
            'status' => $deposit->status,
            'reference' => $deposit->reference,
            'phone_number' => $deposit->phone_number,
            'created_at' => $deposit->created_at,
            'updated_at' => $deposit->updated_at,
            'payment_gateway' => $deposit->payment_gateway,
        ];

        if ($withMethodDetail) {
            $safe['method'] = $deposit->method ? [
                'id' => $deposit->method->id,
                'name' => $deposit->method->name,
                'category' => $deposit->method->category,
                'description' => $deposit->method->description,
            ] : null;
        } elseif ($deposit->method) {
            $safe['method'] = [
                'id' => $deposit->method->id,
                'name' => $deposit->method->name,
            ];
        }

        return $safe;
    }

    /**
     * Ekstrak redirect/qr HANYA URL http(s) dari payment_gateway_response
     * JSON. Kunci: redirect_url, checkout_url (redirect); qrcode_url,
     * qr_url, qr_code, qrContent, qrcode (qr, hanya bila http(s)).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function extractUrls(mixed $rawResponse): array
    {
        if (! is_string($rawResponse) || trim($rawResponse) === '') {
            return [null, null];
        }

        $decoded = json_decode($rawResponse, true);

        if (! is_array($decoded)) {
            return [null, null];
        }

        $redirect = $this->firstHttpUrl($decoded, ['redirect_url', 'checkout_url']);
        $qr = $this->firstHttpUrl($decoded, ['qrcode_url', 'qr_url', 'qr_code', 'qrContent', 'qrcode']);

        return [$redirect, $qr];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $keys
     */
    private function firstHttpUrl(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && $this->isHttpUrl($payload[$key])) {
                return trim((string) $payload[$key]);
            }
        }

        foreach ($payload as $value) {
            if (is_array($value)) {
                $found = $this->firstHttpUrl($value, $keys);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function isHttpUrl(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $lower = strtolower(trim($value));

        return str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://');
    }
}
