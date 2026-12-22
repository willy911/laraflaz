<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\CustomPrice;
use App\Models\Service;
use App\Models\User;
use App\Services\Pricing\CustomPriceCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Harga khusus per pengguna/layanan (tabel custom_price).
 * Padanan CI admin/Custom_price (index, form, delete).
 *
 * Skema nyata (DESCRIBE custom_price di fp_test_dev):
 * id, user_id, service_id, price (double), profit (double).
 * Tidak ada timestamp. Satu baris per pasangan user+layanan
 * (CI menolak duplikat pasangan yang sama) — ditegakkan lewat
 * validasi unik komposit di sini.
 *
 * Mode harga (tanpa mengubah skema, lihat CustomPriceCalculator):
 *  - Dinamis: `price = -(discount_percent + 1)` (negatif), `profit` = profit
 *    provider/service (mengikuti service.profit). Admin hanya mengisi diskon;
 *    harga efektif mengikuti service.price - diskon.
 *  - Legacy/fixed: `price >= 0` adalah override harga final tetap.
 * Request TANPA field diskon (`discount`/`discount_percent`) tetap memakai
 * jalur legacy (validasi price & profit, simpan apa adanya). Bila field
 * diskon ADA (termasuk 0), gunakan mode dinamis; `profit` dari request
 * diabaikan.
 *
 * Nama field form CI adalah user/service; frontend Laravel memakai
 * user_id/service_id. Keduanya diterima (alias dinormalisasi di
 * store/update) agar wiring mandor fleksibel.
 *
 * Otorisasi route (auth:admin + level owner) diwiring mandor.
 */
class CustomPriceController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_URL = '/admin/custom-prices';

    public function __construct(private readonly CustomPriceCalculator $calculator) {}

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->input('search', ''));

        $query = CustomPrice::query()
            ->join('user', 'user.id', '=', 'custom_price.user_id')
            ->join('service', 'service.id', '=', 'custom_price.service_id')
            ->select([
                'custom_price.id',
                'custom_price.user_id',
                'user.username',
                'custom_price.service_id',
                'service.name as service_name',
                'service.price as service_price',
                'service.profit as service_profit',
                'custom_price.price',
                'custom_price.profit',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('user.username', 'like', '%'.$search.'%')
                        ->orWhere('service.name', 'like', '%'.$search.'%');
                });
            });

        $query = $this->applyTableSort($query, $request, 'id', 'desc', 'custom_price', [
            'username' => 'user.username',
            'service_name' => 'service.name',
            'service_price' => 'service.price',
            'service_profit' => 'service.profit',
        ]);

        $prices = $query->paginate(30)
            ->withQueryString()
            ->through(fn ($row): array => $this->present($row));

        return Inertia::render('admin/custom-prices/Index', [
            'customPrices' => $prices,
            'filters' => ['search' => $search],
        ]);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return Inertia::render('admin/custom-prices/Create', [
            'customPrice' => null,
            'users' => $this->userOptions(),
            'services' => $this->serviceOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $this->normalizeAliases($request);

        if ($this->hasDiscountInput($request)) {
            $this->normalizeDiscountAlias($request);
            $validated = $this->validateDynamic($request);
            $price = $this->calculator->encodePrice((float) $validated['discount']);
            $profit = $this->providerProfit((int) $validated['service_id']);
        } else {
            $validated = $this->validatePrice($request);
            $price = (float) $validated['price'];
            $profit = (float) $validated['profit'];
        }

        $customPrice = CustomPrice::create([
            'user_id' => (int) $validated['user_id'],
            'service_id' => (int) $validated['service_id'],
            'price' => $price,
            'profit' => $profit,
        ]);

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$customPrice->id} berhasil ditambahkan.");
    }

    public function edit(int $id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $customPrice = CustomPrice::query()->findOrFail($id);

        return Inertia::render('admin/custom-prices/Edit', [
            'customPrice' => $this->presentRow($customPrice),
            'users' => $this->userOptions(),
            'services' => $this->serviceOptions(),
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $this->normalizeAliases($request);
        $customPrice = CustomPrice::query()->findOrFail($id);

        if ($this->hasDiscountInput($request)) {
            $this->normalizeDiscountAlias($request);
            $validated = $this->validateDynamic($request, $customPrice);
            $price = $this->calculator->encodePrice((float) $validated['discount']);
            $profit = $this->providerProfit((int) $validated['service_id']);
        } else {
            $validated = $this->validatePrice($request, $customPrice);
            $price = (float) $validated['price'];
            $profit = (float) $validated['profit'];
        }

        $customPrice->forceFill([
            'user_id' => (int) $validated['user_id'],
            'service_id' => (int) $validated['service_id'],
            'price' => $price,
            'profit' => $profit,
        ])->save();

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil diperbarui.");
    }

    public function destroy(int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $customPrice = CustomPrice::query()->findOrFail($id);
        $customPrice->delete();

        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    /** Terima alias form CI (user/service) bila field kanonis kosong. */
    private function normalizeAliases(Request $request): void
    {
        if (! $request->filled('user_id') && $request->filled('user')) {
            $request->merge(['user_id' => $request->input('user')]);
        }

        if (! $request->filled('service_id') && $request->filled('service')) {
            $request->merge(['service_id' => $request->input('service')]);
        }
    }

    /** True bila request menyertakan field diskon (termasuk nilai 0/kosong). */
    private function hasDiscountInput(Request $request): bool
    {
        return $request->has('discount') || $request->has('discount_percent');
    }

    /** Terima alias discount_percent bila field kanonis discount tidak ada. */
    private function normalizeDiscountAlias(Request $request): void
    {
        if (! $request->has('discount') && $request->has('discount_percent')) {
            $request->merge(['discount' => $request->input('discount_percent')]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function baseRules(Request $request, ?CustomPrice $customPrice = null): array
    {
        return [
            'user_id' => [
                'required', 'integer',
                Rule::exists('user', 'id'),
                Rule::unique('custom_price', 'user_id')
                    ->where(fn ($query) => $query->where('service_id', (int) $request->input('service_id')))
                    ->ignore($customPrice?->id),
            ],
            'service_id' => [
                'required', 'integer',
                Rule::exists('service', 'id'),
            ],
        ];
    }

    /**
     * Validasi jalur legacy (tanpa field diskon): price >= 0 override tetap.
     *
     * @return array<string, mixed>
     */
    private function validatePrice(Request $request, ?CustomPrice $customPrice = null): array
    {
        return $request->validate([
            ...$this->baseRules($request, $customPrice),
            'price' => ['required', 'numeric', 'min:0'],
            'profit' => ['required', 'numeric', 'min:0'],
        ], $this->validationMessages());
    }

    /**
     * Validasi jalur dinamis (field diskon ada): hanya user, service, dan
     * diskon 0..100. Profit TIDAK diminta dari admin (mengikuti provider).
     *
     * @return array<string, mixed>
     */
    private function validateDynamic(Request $request, ?CustomPrice $customPrice = null): array
    {
        return $request->validate([
            ...$this->baseRules($request, $customPrice),
            'discount' => ['required', 'numeric', 'min:0', 'max:100'],
        ], $this->validationMessages());
    }

    /** Profit custom mengikuti profit provider yang tersimpan di service.profit. */
    private function providerProfit(int $serviceId): float
    {
        return round((float) (Service::query()->whereKey($serviceId)->value('profit') ?? 0), 2);
    }

    /**
     * @return array<string, string>
     */
    private function validationMessages(): array
    {
        return [
            'user_id.unique' => 'Harga khusus untuk pengguna & layanan ini sudah ada di database.',
            'user_id.exists' => 'Pengguna tidak ditemukan.',
            'service_id.exists' => 'Layanan tidak tersedia.',
        ];
    }

    /**
     * Presenter baris hasil join index.
     *
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        $storedPrice = (float) $row->price;
        $storedProfit = (float) $row->profit;
        $servicePrice = (float) ($row->service_price ?? 0);
        $serviceProfit = (float) ($row->service_profit ?? 0);

        $effective = $this->calculator->effective(
            $servicePrice,
            $serviceProfit,
            $storedPrice,
            $storedProfit,
        );

        return [
            'id' => (int) $row->id,
            'user_id' => (int) $row->user_id,
            'username' => (string) ($row->username ?? ''),
            'service_id' => (int) $row->service_id,
            'service_name' => (string) ($row->service_name ?? ''),
            'price' => $storedPrice,
            'profit' => $effective['profit'],
            'stored_profit' => $storedProfit,
            'service_price' => $servicePrice,
            'api_price' => max(0.0, round($servicePrice - $serviceProfit, 2)),
            'profit_provider' => $serviceProfit,
            'mode' => $effective['is_dynamic'] ? 'dynamic' : 'fixed',
            'is_dynamic' => $effective['is_dynamic'],
            'discount' => $effective['discount_percent'],
            'discount_percent' => $effective['discount_percent'],
            'discount_amount' => $effective['discount_amount'],
            'effective_price' => $effective['price'],
            'final_price' => $effective['price'],
            'effective_profit' => $effective['profit'],
        ];
    }

    /**
     * Presenter baris model untuk props form edit.
     *
     * @return array<string, mixed>
     */
    private function presentRow(CustomPrice $customPrice): array
    {
        $service = Service::query()->find($customPrice->service_id);
        $storedPrice = (float) $customPrice->price;
        $storedProfit = (float) $customPrice->profit;
        $servicePrice = (float) ($service?->price ?? 0);
        $serviceProfit = (float) ($service?->profit ?? 0);

        $effective = $this->calculator->effective(
            $servicePrice,
            $serviceProfit,
            $storedPrice,
            $storedProfit,
        );

        return [
            'id' => (int) $customPrice->id,
            'user_id' => (int) $customPrice->user_id,
            'service_id' => (int) $customPrice->service_id,
            'price' => $storedPrice,
            'profit' => $effective['profit'],
            'stored_profit' => $storedProfit,
            'service_price' => $servicePrice,
            'api_price' => max(0.0, round($servicePrice - $serviceProfit, 2)),
            'profit_provider' => $serviceProfit,
            'mode' => $effective['is_dynamic'] ? 'dynamic' : 'fixed',
            'is_dynamic' => $effective['is_dynamic'],
            'discount' => $effective['discount_percent'],
            'discount_percent' => $effective['discount_percent'],
            'discount_amount' => $effective['discount_amount'],
            'effective_price' => $effective['price'],
            'final_price' => $effective['price'],
            'effective_profit' => $effective['profit'],
        ];
    }

    /** @return list<array{id: int, username: string}> */
    private function userOptions(): array
    {
        return User::query()
            ->orderBy('username')
            ->select(['id', 'username'])
            ->get()
            ->map(fn (User $user): array => [
                'id' => (int) $user->id,
                'username' => (string) $user->username,
            ])
            ->all();
    }

    /**
     * Opsi layanan untuk form: harga jual, profit provider, harga API (base),
     * dan info provider seperlunya (tanpa field sensitif provider).
     *
     * @return list<array{id: int, name: string, price: float, profit: float, base_price: float, provider_name: string, provider_profit: float, provider_profit_type: string}>
     */
    private function serviceOptions(): array
    {
        return Service::query()
            ->with(['provider' => fn ($query) => $query->select(['id', 'name', 'profit', 'profit_type'])])
            ->orderBy('id')
            ->select(['id', 'name', 'price', 'profit', 'api_id'])
            ->get()
            ->map(function (Service $service): array {
                $price = (float) $service->price;
                $profit = (float) $service->profit;
                $provider = $service->provider;

                return [
                    'id' => (int) $service->id,
                    'name' => (string) $service->name,
                    'price' => $price,
                    'profit' => $profit,
                    'base_price' => max(0.0, round($price - $profit, 2)),
                    'provider_name' => (string) ($provider?->name ?? ''),
                    'provider_profit' => (float) ($provider?->profit ?? 0),
                    'provider_profit_type' => (string) ($provider?->profit_type ?? 'biasa'),
                ];
            })
            ->all();
    }
}
