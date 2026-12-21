<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiProvider;
use App\Models\ServiceCategory;
use App\Services\Fetch\ProviderFetchException;
use App\Services\Fetch\ProviderServiceFetchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

/**
 * Admin pengambil layanan provider (owner-only ala CI):
 *  - GET halaman Inertia: byId, single, catOnCat, massalByCategory, massal,
 *    getServices.
 *  - POST JSON: fetchById, singleCategories, singleServices, singleImport,
 *    catOnCatCategories, catOnCatImport, massalByCategoryCategories,
 *    massalByCategoryImport, massalImport, getServicesFetch,
 *    getServicesImport.
 *
 * Non-owner: halaman di-redirect ke /admin + flash responseError, endpoint
 * JSON membalas 403 {status: 'error', message: 'Akses Tidak Sah!'}.
 * Semua panggilan HTTP provider dilakukan lewat ProviderServiceFetchService.
 * Route diwiring mandor (tidak diubah di sini).
 */
class ServiceFetchController extends Controller
{
    private const OWNER_ERROR = 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.';

    public function __construct(private readonly ProviderServiceFetchService $fetch) {}

    // ------------------------------------------------------------------
    // Halaman Inertia (GET)
    // ------------------------------------------------------------------

    public function byId(Request $request): InertiaResponse|RedirectResponse
    {
        if ($deny = $this->pageDenied()) {
            return $deny;
        }

        return Inertia::render('admin/fetch-service/ById', [
            'providers' => $this->providerProps(),
            'categories' => $this->categoryProps(),
        ]);
    }

    public function single(Request $request): InertiaResponse|RedirectResponse
    {
        if ($deny = $this->pageDenied()) {
            return $deny;
        }

        return Inertia::render('admin/fetch-service/Single', [
            'providers' => $this->providerProps(),
            'categories' => $this->categoryProps(),
        ]);
    }

    public function catOnCat(Request $request): InertiaResponse|RedirectResponse
    {
        if ($deny = $this->pageDenied()) {
            return $deny;
        }

        return Inertia::render('admin/fetch-service/CatOnCat', [
            'providers' => $this->providerProps(),
            'categories' => $this->categoryProps(),
        ]);
    }

    public function massalByCategory(Request $request): InertiaResponse|RedirectResponse
    {
        if ($deny = $this->pageDenied()) {
            return $deny;
        }

        return Inertia::render('admin/fetch-service/MassalByCategory', [
            'providers' => $this->providerProps(),
        ]);
    }

    public function massal(Request $request): InertiaResponse|RedirectResponse
    {
        if ($deny = $this->pageDenied()) {
            return $deny;
        }

        return Inertia::render('admin/fetch-service/Massal', [
            'providers' => $this->providerProps(),
        ]);
    }

    public function getServices(Request $request): InertiaResponse|RedirectResponse
    {
        if ($deny = $this->pageDenied()) {
            return $deny;
        }

        return Inertia::render('admin/fetch-service/GetServices', [
            'providers' => $this->providerProps(),
            'categories' => $this->categoryProps(),
        ]);
    }

    // ------------------------------------------------------------------
    // JSON POST
    // ------------------------------------------------------------------

    public function fetchById(Request $request): JsonResponse
    {
        return $this->guardJson(function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), array_merge([
                'api_id' => ['required', 'integer', Rule::exists('api', 'id')],
                'service_ids' => ['required', 'string'],
                'with_category' => ['nullable'],
                'service_category_id' => ['nullable', 'integer', Rule::exists('service_category', 'id')],
            ], $this->pricingRules()));

            if ($validator->fails()) {
                return $this->validationError($validator->errors()->toArray());
            }

            $data = $validator->validated();
            $withCategory = $this->toBool($request->input('with_category', false));

            $categoryId = array_key_exists('service_category_id', $data) && $data['service_category_id'] !== null
                ? (int) $data['service_category_id']
                : null;

            if (! $withCategory && $categoryId === null) {
                return $this->validationError([
                    'service_category_id' => ['Kategori layanan wajib dipilih.'],
                ]);
            }

            $ids = $this->parseServiceIds((string) $data['service_ids']);

            if ($ids === []) {
                return $this->validationError([
                    'service_ids' => ['Daftar ID layanan wajib diisi.'],
                ]);
            }

            $provider = $this->fetch->provider((int) $data['api_id']);
            $mapped = $this->fetch->fetchMapped($provider, $this->pricingInput($request), $withCategory, $ids);
            $selected = $this->filterByServiceIds($mapped, $ids);

            $categoryResolver = $withCategory
                ? fn (array $item): int => $this->fetch->findOrCreateCategory((string) $item['category'])
                : fn (array $item): int => (int) $categoryId;

            $result = $this->fetch->importMapped($provider, $selected, $categoryResolver);

            return $this->successResponse($this->importMessage($result), [
                'inserted' => $result['inserted'],
                'skipped' => $result['skipped'],
                'services' => $selected,
            ]);
        });
    }

    public function singleCategories(Request $request): JsonResponse
    {
        return $this->guardJson(function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), $this->apiIdRules());

            if ($validator->fails()) {
                return $this->validationError($validator->errors()->toArray());
            }

            $provider = $this->fetch->provider((int) $validator->validated()['api_id']);
            $categories = $this->fetch->categoryOptions($provider);

            return $this->successResponse(
                $categories === []
                    ? 'Tidak ada kategori layanan pada provider.'
                    : 'Kategori layanan berhasil dimuat.',
                ['categories' => $categories]
            );
        });
    }

    public function singleServices(Request $request): JsonResponse
    {
        return $this->guardJson(function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), array_merge([
                'api_id' => ['required', 'integer', Rule::exists('api', 'id')],
                'category' => ['nullable', 'string'],
            ], $this->pricingRules()));

            if ($validator->fails()) {
                return $this->validationError($validator->errors()->toArray());
            }

            $data = $validator->validated();
            $category = isset($data['category']) ? trim((string) $data['category']) : '';

            $provider = $this->fetch->provider((int) $data['api_id']);
            $mapped = $this->fetch->fetchMapped($provider, $this->pricingInput($request), $category !== '');

            if ($category !== '') {
                $needle = $this->fetch->normalizeCategoryName($category);
                $mapped = array_values(array_filter(
                    $mapped,
                    fn (array $item): bool => $item['category'] === $needle
                ));
            }

            return $this->successResponse(
                $mapped === [] ? 'Tidak ada layanan yang ditemukan.' : 'Layanan provider berhasil dimuat.',
                ['services' => $mapped]
            );
        });
    }

    public function singleImport(Request $request): JsonResponse
    {
        return $this->guardJson(function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), array_merge([
                'api_id' => ['required', 'integer', Rule::exists('api', 'id')],
                'service_ids' => ['required', 'array', 'min:1'],
                'service_ids.*' => ['required'],
                'service_category_id' => ['required', 'integer', Rule::exists('service_category', 'id')],
            ], $this->pricingRules()));

            if ($validator->fails()) {
                return $this->validationError($validator->errors()->toArray());
            }

            $data = $validator->validated();
            $ids = [];

            foreach ((array) $data['service_ids'] as $raw) {
                if (! is_scalar($raw)) {
                    continue;
                }

                $id = trim((string) $raw);

                if ($id !== '' && ! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }

            if ($ids === []) {
                return $this->validationError([
                    'service_ids' => ['Daftar ID layanan wajib diisi.'],
                ]);
            }

            $provider = $this->fetch->provider((int) $data['api_id']);
            $mapped = $this->fetch->fetchMapped($provider, $this->pricingInput($request), false, $ids);
            $selected = $this->filterByServiceIds($mapped, $ids);
            $categoryId = (int) $data['service_category_id'];

            $result = $this->fetch->importMapped(
                $provider,
                $selected,
                fn (array $item): int => $categoryId
            );

            return $this->successResponse($this->importMessage($result), [
                'inserted' => $result['inserted'],
                'skipped' => $result['skipped'],
            ]);
        });
    }

    public function catOnCatCategories(Request $request): JsonResponse
    {
        return $this->singleCategories($request);
    }

    public function catOnCatImport(Request $request): JsonResponse
    {
        return $this->guardJson(function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), array_merge([
                'api_id' => ['required', 'integer', Rule::exists('api', 'id')],
                'category_api' => ['required', 'string'],
                'service_category_id' => ['required', 'integer', Rule::exists('service_category', 'id')],
            ], $this->pricingRules()));

            if ($validator->fails()) {
                return $this->validationError($validator->errors()->toArray());
            }

            $data = $validator->validated();
            $provider = $this->fetch->provider((int) $data['api_id']);
            $mapped = $this->fetch->fetchMapped($provider, $this->pricingInput($request), true);
            $needle = $this->fetch->normalizeCategoryName((string) $data['category_api']);
            $selected = array_values(array_filter(
                $mapped,
                fn (array $item): bool => $item['category'] === $needle
            ));
            $categoryId = (int) $data['service_category_id'];

            $result = $this->fetch->importMapped(
                $provider,
                $selected,
                fn (array $item): int => $categoryId
            );

            return $this->successResponse($this->importMessage($result), [
                'inserted' => $result['inserted'],
                'skipped' => $result['skipped'],
            ]);
        });
    }

    public function massalByCategoryCategories(Request $request): JsonResponse
    {
        return $this->singleCategories($request);
    }

    public function massalByCategoryImport(Request $request): JsonResponse
    {
        return $this->guardJson(function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), array_merge([
                'api_id' => ['required', 'integer', Rule::exists('api', 'id')],
                'category_api' => ['required', 'string'],
            ], $this->pricingRules()));

            if ($validator->fails()) {
                return $this->validationError($validator->errors()->toArray());
            }

            $data = $validator->validated();
            $provider = $this->fetch->provider((int) $data['api_id']);
            $mapped = $this->fetch->fetchMapped($provider, $this->pricingInput($request), true);
            $needle = $this->fetch->normalizeCategoryName((string) $data['category_api']);
            $selected = array_values(array_filter(
                $mapped,
                fn (array $item): bool => $item['category'] === $needle
            ));

            $result = $this->fetch->importMapped(
                $provider,
                $selected,
                fn (array $item): int => $this->fetch->findOrCreateCategory((string) $item['category'])
            );

            return $this->successResponse($this->importMessage($result), [
                'inserted' => $result['inserted'],
                'skipped' => $result['skipped'],
            ]);
        });
    }

    public function massalImport(Request $request): JsonResponse
    {
        return $this->guardJson(function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), array_merge(
                $this->apiIdRules(),
                $this->pricingRules()
            ));

            if ($validator->fails()) {
                return $this->validationError($validator->errors()->toArray());
            }

            $data = $validator->validated();
            $provider = $this->fetch->provider((int) $data['api_id']);
            $mapped = $this->fetch->fetchMapped($provider, $this->pricingInput($request), true);

            $result = $this->fetch->importMapped(
                $provider,
                $mapped,
                fn (array $item): int => $this->fetch->findOrCreateCategory((string) $item['category'])
            );

            return $this->successResponse($this->importMessage($result), [
                'inserted' => $result['inserted'],
                'skipped' => $result['skipped'],
            ]);
        });
    }

    public function getServicesFetch(Request $request): JsonResponse
    {
        return $this->guardJson(function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), array_merge(
                $this->apiIdRules(),
                $this->pricingRules()
            ));

            if ($validator->fails()) {
                return $this->validationError($validator->errors()->toArray());
            }

            $data = $validator->validated();
            $provider = $this->fetch->provider((int) $data['api_id']);
            $mapped = $this->fetch->fetchMapped($provider, $this->pricingInput($request), true);

            return $this->successResponse('Layanan provider berhasil diambil.', [
                'services' => $mapped,
                'provider_categories' => $this->fetch->providerCategories($mapped),
            ]);
        });
    }

    public function getServicesImport(Request $request): JsonResponse
    {
        return $this->guardJson(function () use ($request): JsonResponse {
            $validator = Validator::make($request->all(), array_merge([
                'api_id' => ['required', 'integer', Rule::exists('api', 'id')],
                'mappings' => ['required', 'array', 'min:1'],
                'mappings.*.api_category' => ['required', 'string'],
                'mappings.*.service_category_id' => ['nullable', 'integer', Rule::exists('service_category', 'id')],
                'mappings.*.new_category_name' => ['nullable', 'string', 'max:100'],
                'mappings.*.import' => ['nullable'],
            ], $this->pricingRules()));

            if ($validator->fails()) {
                return $this->validationError($validator->errors()->toArray());
            }

            $data = $validator->validated();
            $provider = $this->fetch->provider((int) $data['api_id']);
            $mapped = $this->fetch->fetchMapped($provider, $this->pricingInput($request), true);

            $inserted = 0;
            $skipped = 0;

            foreach ((array) $data['mappings'] as $mapping) {
                $import = true;

                if (array_key_exists('import', $mapping) && $mapping['import'] !== null) {
                    $import = $this->toBool($mapping['import']);
                }

                if (! $import) {
                    continue;
                }

                $apiCategoryRaw = (string) ($mapping['api_category'] ?? '');
                $needle = $this->fetch->normalizeCategoryName($apiCategoryRaw);

                $explicitId = $mapping['service_category_id'] ?? null;

                if ($explicitId !== null && $explicitId !== '') {
                    $categoryId = (int) $explicitId;
                } elseif (isset($mapping['new_category_name']) && trim((string) $mapping['new_category_name']) !== '') {
                    $categoryId = $this->fetch->findOrCreateCategory((string) $mapping['new_category_name']);
                } else {
                    $categoryId = $this->fetch->findOrCreateCategory($apiCategoryRaw);
                }

                if ($categoryId <= 0) {
                    continue;
                }

                $selected = array_values(array_filter(
                    $mapped,
                    fn (array $item): bool => $item['category'] === $needle
                ));

                $result = $this->fetch->importMapped(
                    $provider,
                    $selected,
                    fn (array $item): int => $categoryId
                );

                $inserted += $result['inserted'];
                $skipped += $result['skipped'];
            }

            return $this->successResponse(
                "Berhasil memproses layanan: {$inserted} ditambahkan, {$skipped} dilewati (duplikat).",
                [
                    'inserted' => $inserted,
                    'skipped' => $skipped,
                ]
            );
        });
    }

    // ------------------------------------------------------------------
    // Helper
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function apiIdRules(): array
    {
        return [
            'api_id' => ['required', 'integer', Rule::exists('api', 'id')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pricingRules(): array
    {
        return [
            'currency' => ['nullable', Rule::in(['idr', 'dollar_us'])],
            'kurs' => ['nullable', 'numeric'],
            'profit_type' => ['nullable', Rule::in(['biasa', 'persen'])],
            'profit' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pricingInput(Request $request): array
    {
        return $request->only(['currency', 'kurs', 'profit_type', 'profit']);
    }

    private function isOwner(): bool
    {
        $admin = auth('admin')->user();

        return $admin !== null && (string) ($admin->level ?? '') === 'owner';
    }

    private function pageDenied(): ?RedirectResponse
    {
        if ($this->isOwner()) {
            return null;
        }

        return redirect('/admin')->with('responseError', self::OWNER_ERROR);
    }

    private function jsonDenied(): ?JsonResponse
    {
        if ($this->isOwner()) {
            return null;
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Akses Tidak Sah!',
        ], 403);
    }

    /**
     * @param  callable(): JsonResponse  $action
     */
    private function guardJson(callable $action): JsonResponse
    {
        if ($deny = $this->jsonDenied()) {
            return $deny;
        }

        try {
            return $action();
        } catch (ProviderFetchException $e) {
            return $this->errorResponse($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return $this->validationError(['general' => [$e->getMessage()]]);
        } catch (Throwable $e) {
            logger()->error('ServiceFetch: '.$e->getMessage());

            return $this->errorResponse('Terjadi kesalahan saat memproses permintaan.');
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function successResponse(string $message, array $extra = []): JsonResponse
    {
        return response()->json(array_merge([
            'status' => 'success',
            'message' => $message,
        ], $extra));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function errorResponse(string $message, int $httpStatus = 200, array $extra = []): JsonResponse
    {
        return response()->json(array_merge([
            'status' => 'error',
            'message' => $message,
        ], $extra), $httpStatus);
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    private function validationError(array $errors): JsonResponse
    {
        $first = 'Data tidak valid.';

        foreach ($errors as $messages) {
            if (is_array($messages) && isset($messages[0])) {
                $first = (string) $messages[0];
                break;
            }

            if (is_string($messages)) {
                $first = $messages;
                break;
            }
        }

        return response()->json([
            'status' => 'error',
            'message' => $first,
            'errors' => $errors,
        ], 422);
    }

    /**
     * @param  array{inserted: int, skipped: int}  $result
     */
    private function importMessage(array $result): string
    {
        return "Berhasil memproses layanan: {$result['inserted']} ditambahkan, {$result['skipped']} dilewati (duplikat).";
    }

    /**
     * @return list<string>
     */
    private function parseServiceIds(string $raw): array
    {
        $parts = preg_split('/[\s,;]+/', $raw) ?: [];
        $ids = [];

        foreach ($parts as $part) {
            $id = trim((string) $part);

            if ($id !== '' && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param  list<array<string, mixed>>  $mapped
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private function filterByServiceIds(array $mapped, array $ids): array
    {
        $wanted = [];

        foreach ($ids as $id) {
            $wanted[(string) $id] = true;
        }

        $selected = [];

        foreach ($mapped as $item) {
            if (isset($wanted[(string) ($item['service_id'] ?? '')])) {
                $selected[] = $item;
            }
        }

        return $selected;
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'ya'], true);
        }

        return false;
    }

    /**
     * Props provider aman: tanpa kredensial (api_key/secret_key).
     *
     * @return list<array{id: int, name: string, currency: string, kurs: float, profit: float, profit_type: string}>
     */
    private function providerProps(): array
    {
        return ApiProvider::query()
            ->orderBy('name')
            ->get()
            ->map(fn (ApiProvider $provider): array => [
                'id' => (int) $provider->id,
                'name' => (string) $provider->name,
                'currency' => (string) ($provider->currency ?? 'idr'),
                'kurs' => (float) ($provider->kurs ?? 0),
                'profit' => (float) ($provider->profit ?? 0),
                'profit_type' => (string) ($provider->profit_type ?? 'biasa'),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function categoryProps(): array
    {
        return ServiceCategory::query()
            ->orderBy('name')
            ->select(['id', 'name'])
            ->get()
            ->map(fn (ServiceCategory $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
            ])
            ->values()
            ->all();
    }
}
