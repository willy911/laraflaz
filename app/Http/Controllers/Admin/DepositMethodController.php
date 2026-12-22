<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\DepositMethod;
use App\Models\DepositMethodeParam;
use App\Services\Media\ImageUploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin metode deposit — port CI admin/Deposit_method (index, form/store,
 * form/update, delete, status). Field mengikuti skema nyata deposit_method
 * (name, type, category, rate, description, min_deposit, payment_gateway,
 * payment_gateway_code, status, image); kredensial gateway tidak ada di
 * tabel ini (di website_config), jadi payment_gateway_code aman apa adanya
 * seperti CI.
 *
 * Baris param rate bertingkat (deposit_methode_param: pertama/kedua/
 * rate_key) diporting sebagai array opsional — update mengganti seluruh
 * baris dalam satu transaksi (CI delete + insert ulang). Toggle status:
 * input status eksplisit 0/1 bila diberikan (semantik CI status()), bila
 * tidak ada maka dibalik dari nilai sekarang.
 */
class DepositMethodController extends Controller
{
    use AuthorizesAdminOwner;

    private const TYPES = ['auto', 'manual', 'direct'];

    private const CATEGORIES = ['bank', 'emoney', 'pulsa', 'va', 'qris', 'mart', 'usd'];

    /**
     * Peta gateway form deposit (flazpay menggantikan gateway lama yang
     * sudah tidak dipakai).
     */
    private const GATEWAYS = [
        'tripay' => 'TRIPAY',
        'flazpay' => 'FLAZPAY',
        'qrisneo' => 'QRIS CODE NEO',
        'qrisdana' => 'QRIS CODE DANA',
    ];

    private const INDEX_PATH = '/admin/deposit-method';

    public function __construct(private readonly ImageUploadService $imageUpload) {}

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $type = (string) $request->query('type', '');
        $category = (string) $request->query('category', '');

        $query = DepositMethod::query()
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->when(in_array($status, ['0', '1'], true), fn ($query) => $query->where('status', (int) $status))
            ->when(in_array($type, self::TYPES, true), fn ($query) => $query->where('type', $type))
            ->when(in_array($category, self::CATEGORIES, true), fn ($query) => $query->where('category', $category));

        $methods = $this->applyTableSort($query, $request, 'id', 'desc', 'deposit_method')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (DepositMethod $method): array => $this->safeMethod($method));

        return Inertia::render('admin/deposit-methods/Index', [
            'methods' => $methods,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'type' => $type,
                'category' => $category,
            ],
            'options' => $this->options(),
        ]);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return Inertia::render('admin/deposit-methods/Create', [
            'options' => $this->options(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $this->validateMethod($request);

        $image = $this->storeImage($request);

        DB::transaction(function () use ($validated, $image, $request) {
            $method = DepositMethod::query()->create([
                'name' => $validated['name'],
                'type' => $validated['type'],
                'category' => $validated['category'],
                'rate' => $validated['rate'],
                'description' => $validated['description'],
                'min_deposit' => $validated['min_deposit'],
                'payment_gateway' => $validated['payment_gateway'] !== '' ? $validated['payment_gateway'] : null,
                'payment_gateway_code' => $validated['payment_gateway_code'] !== '' ? $validated['payment_gateway_code'] : null,
                'image' => $image,
                'status' => isset($validated['status']) && $validated['status'] !== ''
                    ? (int) $validated['status']
                    : 1,
            ]);

            if ($request->has('pertama')) {
                $this->replaceParams($method, $request);
            }
        });

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', 'Data berhasil ditambahkan.');
    }

    public function edit(Request $request, $id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $method = DepositMethod::query()->findOrFail($id);

        $params = DepositMethodeParam::query()
            ->where('methode_id', $method->id)
            ->orderBy('id')
            ->get()
            ->map(fn (DepositMethodeParam $param): array => [
                'pertama' => $param->pertama,
                'kedua' => $param->kedua,
                'rate_key' => $param->rate_key !== null ? (float) $param->rate_key : null,
            ])
            ->values();

        return Inertia::render('admin/deposit-methods/Edit', [
            'method' => $this->safeMethod($method),
            'params' => $params,
            'options' => $this->options(),
        ]);
    }

    public function update(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $method = DepositMethod::query()->findOrFail($id);

        $validated = $this->validateMethod($request, (int) $method->id);

        $image = $this->storeImage($request);

        DB::transaction(function () use ($method, $validated, $image, $request) {
            $attributes = [
                'name' => $validated['name'],
                'type' => $validated['type'],
                'category' => $validated['category'],
                'rate' => $validated['rate'],
                'description' => $validated['description'],
                'min_deposit' => $validated['min_deposit'],
                'payment_gateway' => $validated['payment_gateway'] !== '' ? $validated['payment_gateway'] : null,
                'payment_gateway_code' => $validated['payment_gateway_code'] !== '' ? $validated['payment_gateway_code'] : null,
            ];

            if (isset($validated['status']) && $validated['status'] !== '') {
                $attributes['status'] = (int) $validated['status'];
            }

            if ($image !== null) {
                $attributes['image'] = $image;
            }

            $method->forceFill($attributes)->save();

            if ($request->has('pertama')) {
                $this->replaceParams($method, $request);
            }
        });

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', 'Data #'.$method->id.' berhasil diperbaharui.');
    }

    public function destroy(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $method = DepositMethod::query()->findOrFail($id);

        DB::transaction(function () use ($method) {
            DepositMethodeParam::query()->where('methode_id', $method->id)->delete();
            $method->delete();
        });

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', 'Data #'.$id.' berhasil dihapus.');
    }

    public function toggleStatus(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $method = DepositMethod::query()->findOrFail($id);

        if ($request->has('status')) {
            $validated = $request->validate([
                'status' => ['required', 'in:0,1'],
            ], [
                'status.in' => 'Status tidak valid.',
            ]);
            $newStatus = (int) $validated['status'];
        } else {
            $newStatus = (int) $method->status === 1 ? 0 : 1;
        }

        $method->forceFill(['status' => $newStatus])->save();

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', 'Status berhasil diubah.');
    }

    /**
     * Validasi form mengikuti aturan CI Deposit_method::form()
     * (rate pada edit CI numeric; pada add hanya required — di sini
     * numeric untuk keduanya).
     *
     * @return array<string, mixed>
     */
    private function validateMethod(Request $request, ?int $ignoreId = null): array
    {
        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('deposit_method', 'name')->ignore($ignoreId),
            ],
            'type' => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            'category' => ['required', 'string', 'in:'.implode(',', self::CATEGORIES)],
            'rate' => ['required', 'numeric'],
            'description' => ['required', 'string'],
            'min_deposit' => ['required', 'numeric', 'gt:0'],
            'payment_gateway' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::GATEWAYS))],
            'payment_gateway_code' => ['nullable', 'string'],
            'status' => ['nullable', 'in:0,1'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:10240'],
            'pertama' => ['nullable', 'array'],
            'pertama.*' => ['nullable', 'numeric'],
            'kedua' => ['nullable', 'array'],
            'kedua.*' => ['nullable', 'numeric'],
            'rate_key' => ['nullable', 'array'],
            'rate_key.*' => ['nullable', 'numeric'],
        ]);

        // description CI memakai strip_tags; samakan di sini.
        $validated['description'] = strip_tags((string) $validated['description']);
        $validated['payment_gateway'] = (string) (
            DepositMethod::normalizeGateway($validated['payment_gateway'] ?? null) ?? ''
        );
        $validated['payment_gateway_code'] = (string) ($validated['payment_gateway_code'] ?? '');

        return $validated;
    }

    /** Ganti seluruh baris param metode (CI: delete lalu insert ulang). */
    private function replaceParams(DepositMethod $method, Request $request): void
    {
        DepositMethodeParam::query()->where('methode_id', $method->id)->delete();

        $pertama = (array) $request->input('pertama', []);
        $kedua = (array) $request->input('kedua', []);
        $rateKey = (array) $request->input('rate_key', []);

        $count = max(count($pertama), count($kedua), count($rateKey));

        for ($i = 0; $i < $count; $i++) {
            if (! isset($pertama[$i]) && ! isset($kedua[$i]) && ! isset($rateKey[$i])) {
                continue;
            }

            DepositMethodeParam::query()->create([
                'pertama' => isset($pertama[$i]) && $pertama[$i] !== '' ? $pertama[$i] : null,
                'kedua' => isset($kedua[$i]) && $kedua[$i] !== '' ? $kedua[$i] : null,
                'rate_key' => isset($rateKey[$i]) && $rateKey[$i] !== '' ? $rateKey[$i] : null,
                'methode_id' => $method->id,
            ]);
        }
    }

    /**
     * Path image ala CI ('assets/upload/...') di disk public, bila ada
     * unggahan. Coba CDN dulu; fallback ke disk public bila belum diatur
     * atau gagal.
     */
    private function storeImage(Request $request): ?string
    {
        if (! $request->hasFile('image')) {
            return null;
        }

        $file = $request->file('image');

        if (! $file instanceof UploadedFile) {
            return null;
        }

        $cdnUrl = $this->imageUpload->upload($file, 'assets/upload');

        if ($cdnUrl !== null) {
            return $cdnUrl;
        }

        return (string) $file->store('assets/upload', 'public');
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'types' => self::TYPES,
            'categories' => self::CATEGORIES,
            'gateways' => self::GATEWAYS,
        ];
    }

    /** @return array<string, mixed> */
    private function safeMethod(DepositMethod $method): array
    {
        return [
            'id' => (int) $method->id,
            'name' => $method->name,
            'type' => $method->type,
            'category' => $method->category,
            'rate' => (float) $method->rate,
            'description' => $method->description,
            'min_deposit' => (float) $method->min_deposit,
            'payment_gateway' => DepositMethod::normalizeGateway($method->payment_gateway),
            'payment_gateway_code' => $method->payment_gateway_code,
            'status' => (int) $method->status,
            'image' => $method->image,
        ];
    }
}
