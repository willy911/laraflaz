<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\ApiProvider;
use App\Services\Provider\ProviderResponseLogger;
use App\Support\ProviderParam;
use App\Support\SafeOutboundUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

/**
 * Provider upstream (tabel `api`), gabungan CI admin/Api + admin/Apis.
 *
 * Tumpang tindih CI: Apis@index identik dengan Api@index; Apis@form adalah
 * varian Api@form yang sekaligus membuat baris konfigurasi endpoint
 * (api_profile/api_service/api_order/api_status/api_refill/api_cancel/
 * api_refill_status + api_request_param dengan api_key terpasang).
 * Di sini digabung: store() membuat baris `api`; bila end_point diisi,
 * konfigurasi endpoint + param default ala Apis@form ikut dibuat.
 *
 * Masking: kolom api_key & secret_key pada tabel `api` adalah secret
 * provider upstream. Keduanya tidak pernah dikirim mentah ke browser:
 * props hanya berisi placeholder '••••••••' bila terisi + flag filled.
 * Pada update, secret kosong/placeholder/tidak dikirim = pertahankan lama;
 * hanya nilai baru non-kosong yang disimpan. (api_profile.end_point dan
 * api_request_param.param_value yang memuat api key hanya dipakai
 * server-side pada profile(), tidak pernah masuk props.)
 *
 * profile() (= CI Api@get_profile): POST form_params dari
 * api_request_param (api_type=profile) ke api_profile.end_point, cari
 * balance_key secara rekursif di JSON, konversi kurs bila
 * currency=dollar_us, simpan balance. Kegagalan apa pun -> back dengan
 * flash error tanpa membocorkan secret mentah.
 *
 * Otorisasi route (auth:admin + level owner) diwiring mandor.
 */
class ApiProviderController extends Controller
{
    use AuthorizesAdminOwner;

    /** Placeholder untuk secret provider yang terisi (bukan nilai asli). */
    private const MASK = '••••••••';

    /** @var list<string> */
    private const SECRET_COLUMNS = ['api_key', 'secret_key'];

    /** @var list<string> */
    private const DEFAULT_PARAMETER_KEYS = ['api_id', 'api_key', 'secret_key'];

    /** @var list<string> */
    private const ENDPOINT_TYPES = ['profile', 'service', 'order', 'status', 'refill', 'status_refill', 'cancel'];

    /** @var array<string, string> */
    private const ENDPOINT_TABLES = [
        'profile' => 'api_profile',
        'service' => 'api_service',
        'order' => 'api_order',
        'status' => 'api_status',
        'refill' => 'api_refill',
        'status_refill' => 'api_refill_status',
        'cancel' => 'api_cancel',
    ];

    /** @var array<string, list<string>> */
    private const ENDPOINT_KEY_FIELDS = [
        'profile' => ['balance_key'],
        'service' => [
            'data_service_key', 'service_id_key', 'service_type_key', 'category_key',
            'service_name_key', 'description_key', 'min_key', 'max_key', 'price_key',
            'refill_key', 'cancel_key',
        ],
        'order' => ['order_id_key'],
        'status' => ['status_key', 'start_count_key', 'remains_key'],
        'refill' => ['refill_id_key'],
        'status_refill' => ['refill_id_key'],
        'cancel' => ['cancel_id_key'],
    ];

    /** @var array<string, string> */
    private const ENDPOINT_KEY_LABELS = [
        'balance_key' => 'Account Balance',
        'data_service_key' => 'Data Service Key',
        'service_id_key' => 'Service ID Key',
        'service_type_key' => 'Service Type Key',
        'category_key' => 'Category Key',
        'service_name_key' => 'Service Name Key',
        'description_key' => 'Description Key',
        'min_key' => 'Min Key',
        'max_key' => 'Max Key',
        'price_key' => 'Price Key',
        'refill_key' => 'Refill Key',
        'cancel_key' => 'Cancel Key',
        'order_id_key' => 'Order ID Key',
        'status_key' => 'Status Key',
        'start_count_key' => 'Start Count Key',
        'remains_key' => 'Remains Key',
        'refill_id_key' => 'Refill ID Key',
        'cancel_id_key' => 'Cancel ID Key',
    ];

    /** @var list<string> */
    private const PARAM_TARGETS = ['api_key', 'secret_key', 'api_id'];

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status');

        $query = ApiProvider::query();

        if ($search !== '') {
            $query->where('name', 'like', '%'.$search.'%');
        }

        if (in_array($status, [0, 1, '0', '1'], true)) {
            $query->where('status', (int) $status);
        }

        $query = $this->applyTableSort($query, $request, 'id', 'desc', 'api');

        $providers = $query->paginate(30)
            ->withQueryString()
            ->through(fn (ApiProvider $provider): array => array_merge($this->present($provider), [
                'endpoints' => $this->loadEndpoints($provider),
            ]));

        return Inertia::render('admin/providers/index', [
            'providers' => $providers,
            'filters' => [
                'search' => $search,
                'status' => in_array($status, [0, 1, '0', '1'], true) ? (string) $status : '',
            ],
        ]);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return Inertia::render('admin/providers/form', [
            'provider' => null,
            'endpoints' => $this->defaultEndpoints(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $request->validate($this->rules());

        $currency = $validated['currency'] ?? 'idr';

        // Bila request mengirim `default_parameters`, map tersebut menjadi
        // sumber otoritatif untuk 3 kolom default provider; key yang tidak
        // ada dianggap kosong. Tanpa `default_parameters`, perilaku lama
        // (field top-level) dipertahankan.
        $defaultParameters = $this->parseDefaultParameters($request);
        $apiId = $defaultParameters !== null
            ? (string) ($defaultParameters['api_id'] ?? '')
            : (string) ($validated['api_id'] ?? '');
        $apiKey = $defaultParameters !== null
            ? (string) ($defaultParameters['api_key'] ?? '')
            : (string) ($validated['api_key'] ?? '');
        $secretKey = $defaultParameters !== null
            ? (string) ($defaultParameters['secret_key'] ?? '')
            : (string) ($validated['secret_key'] ?? '');

        $provider = new ApiProvider([
            'name' => $validated['name'],
            'api_id' => $apiId,
            'api_key' => $apiKey,
            'secret_key' => $secretKey,
            'currency' => $currency,
            'kurs' => $currency === 'dollar_us' ? (float) ($validated['kurs'] ?? 0) : 0,
            'profit_type' => $validated['profit_type'] ?? 'biasa',
            'profit' => $validated['profit'] ?? 0,
            'is_auto_update' => $request->boolean('is_auto_update'),
            'is_manual' => $request->boolean('is_manual'),
            'status' => isset($validated['status']) ? (int) $validated['status'] : 1,
        ]);

        $provider->save();

        // Provider manual tidak memakai konfigurasi endpoint upstream
        // (paritas CI admin/Api@form: mode manual hanya menyimpan nama +
        // is_auto_update), jadi payload endpoint diabaikan.
        if (! (bool) $provider->is_manual) {
            $endpoints = $request->input('endpoints');
            if ($request->has('endpoints') && is_array($endpoints)) {
                $this->saveEndpoints($provider, $endpoints);
            } else {
                $endPoint = trim((string) ($validated['end_point'] ?? ''));
                if ($endPoint !== '') {
                    $this->seedEndpointConfig(
                        (int) $provider->id,
                        $endPoint,
                        $apiKey
                    );
                }
            }
        }

        return redirect('/admin/api-providers')
            ->with('responseSuccess', 'Data #'.$provider->id.' berhasil ditambahkan.');
    }

    public function show(int $id, ?Request $request = null): InertiaResponse|JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $provider = ApiProvider::query()->findOrFail($id);

        $profileConfig = null;
        if (Schema::hasTable('api_profile')) {
            $row = DB::table('api_profile')->where('api_id', $id)->first();
            if ($row !== null) {
                $profileConfig = [
                    'end_point' => (string) $row->end_point,
                    'method' => (string) ($row->method ?? 'POST'),
                    'balance_key' => (string) ($row->balance_key ?? ''),
                ];
            }
        }

        $data = [
            'provider' => $this->present($provider),
            'profileConfig' => $profileConfig,
        ];

        $request ??= request();

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('admin/providers/show', $data);
    }

    public function edit(int $id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $provider = ApiProvider::query()->findOrFail($id);

        return Inertia::render('admin/providers/form', [
            'provider' => $this->present($provider),
            'endpoints' => $this->loadEndpoints($provider),
        ]);
    }

    /**
     * Perbarui provider.
     *
     * Semantik default parameter:
     * - Bila request memuat `default_parameters` (array), map tersebut
     *   otoritatif untuk `api_id`, `api_key`, `secret_key`.
     *   * `api_id`: value baris `api_id` atau '' bila baris dihapus.
     *   * `api_key`/`secret_key`: baris dihapus -> kolom dikosongkan;
     *     value non-kosong & bukan MASK -> ditimpa; kosong/MASK ->
     *     pertahankan nilai lama (placeholder rahasia).
     * - Bila `default_parameters` tidak dikirim, perilaku top-level lama
     *   dipertahankan: secret kosong/tidak dikirim = preserve.
     */
    public function update(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $provider = ApiProvider::query()->findOrFail($id);

        $validated = $request->validate($this->rules($id));

        $defaultParameters = $this->parseDefaultParameters($request);

        $data = [
            'name' => $validated['name'],
        ];

        if ($defaultParameters !== null) {
            $data['api_id'] = (string) ($defaultParameters['api_id'] ?? '');
        } elseif (array_key_exists('api_id', $validated)) {
            $data['api_id'] = (string) $validated['api_id'];
        }

        if (array_key_exists('currency', $validated) && $validated['currency'] !== null) {
            $data['currency'] = $validated['currency'];
            $data['kurs'] = $validated['currency'] === 'dollar_us'
                ? (float) ($validated['kurs'] ?? $provider->kurs ?? 0)
                : 0;
        } elseif (array_key_exists('kurs', $validated) && $validated['kurs'] !== null
            && ($provider->currency ?? null) === 'dollar_us') {
            $data['kurs'] = (float) $validated['kurs'];
        }

        foreach (['profit_type', 'profit'] as $field) {
            if (array_key_exists($field, $validated) && $validated[$field] !== null) {
                $data[$field] = $validated[$field];
            }
        }

        if ($request->has('is_auto_update')) {
            $data['is_auto_update'] = $request->boolean('is_auto_update') ? 1 : 0;
        }

        if ($request->has('is_manual')) {
            $data['is_manual'] = $request->boolean('is_manual') ? 1 : 0;
        }

        if (array_key_exists('status', $validated) && $validated['status'] !== null) {
            $data['status'] = (int) $validated['status'];
        }

        if ($defaultParameters !== null) {
            // Sumber otoritatif: baris yang hilang dari default_parameters
            // berarti kolom secret dikosongkan secara eksplisit.
            foreach (self::SECRET_COLUMNS as $column) {
                if (! array_key_exists($column, $defaultParameters)) {
                    $data[$column] = '';
                    continue;
                }

                $incoming = $defaultParameters[$column];
                if ($incoming !== '' && $incoming !== self::MASK) {
                    $data[$column] = $incoming;
                }
            }
        } else {
            // Secret: hanya nilai baru non-kosong (bukan placeholder) yang
            // disimpan; kosong/placeholder/tidak dikirim = pertahankan lama.
            foreach (self::SECRET_COLUMNS as $column) {
                $incoming = $validated[$column] ?? null;
                if ($incoming !== null && $incoming !== '' && $incoming !== self::MASK) {
                    $data[$column] = $incoming;
                }
            }
        }

        $provider->update($data);
        $provider->refresh();

        // Provider manual tidak memakai konfigurasi endpoint upstream; baris
        // lama dibiarkan apa adanya (tidak ditimpa/dihapus).
        if (! (bool) $provider->is_manual) {
            $endpoints = $request->input('endpoints');
            if ($request->has('endpoints') && is_array($endpoints)) {
                $this->saveEndpoints($provider, $endpoints);
            }
        }

        return redirect('/admin/api-providers')
            ->with('responseSuccess', 'Data #'.$id.' berhasil diperbaharui.');
    }

    public function destroy(int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $provider = ApiProvider::query()->findOrFail($id);

        DB::transaction(function () use ($id, $provider): void {
            foreach ([
                'api_order', 'api_profile', 'api_status', 'api_service',
                'api_refill', 'api_refill_status', 'api_cancel',
                'api_request_param', 'service',
            ] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->where('api_id', $id)->delete();
                }
            }

            $provider->delete();
        });

        return redirect('/admin/api-providers')
            ->with('responseSuccess', 'Data #'.$id.' berhasil dihapus.');
    }

    /**
     * Toggle status aktif provider (CI Api@status). Bila $status diberikan
     * (0/1) dipakai sebagai status tujuan; bila null, dibalik dari status
     * saat ini. Efek samping CI dipertahankan: service milik provider
     * ikut diset status + is_auto_update-nya.
     */
    public function toggleStatus(int $id, mixed $status = null): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $provider = ApiProvider::query()->findOrFail($id);

        if ($status !== null) {
            if (! in_array((string) $status, ['0', '1'], true)) {
                abort(404);
            }
            $newStatus = (int) $status;
        } else {
            $newStatus = (int) ($provider->status ?? 1) === 1 ? 0 : 1;
        }

        DB::transaction(function () use ($id, $newStatus): void {
            ApiProvider::query()->where('id', $id)->update(['status' => $newStatus]);

            if (Schema::hasTable('service')) {
                DB::table('service')->where('api_id', $id)->update([
                    'status' => $newStatus,
                    'is_auto_update' => $newStatus,
                ]);
            }
        });

        return back()->with('responseSuccess', 'Status berhasil diubah');
    }

    /**
     * Ambil profil/saldo provider (CI Api@get_profile).
     *
     * POST ke api_profile.end_point dengan form_params dari
     * api_request_param (api_type=profile, hanya dipakai server-side),
     * ekstrak balance_key, konversi kurs, simpan ke kolom balance.
     * Kegagalan apa pun -> flash error tanpa menyimpan/menampilkan secret
     * mentah.
     */
    public function profile(int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $provider = ApiProvider::query()->findOrFail($id);

        if ((int) ($provider->status ?? 1) === 0) {
            return back()->with('responseError', 'API Status Off');
        }

        if (! Schema::hasTable('api_profile')) {
            return back()->with('responseError', 'API Request profil tidak tersedia');
        }

        $profile = DB::table('api_profile')->where('api_id', $id)->first();

        if ($profile === null || trim((string) $profile->end_point) === '') {
            return back()->with('responseError', 'API Request profil tidak tersedia');
        }

        try {
            $safe = SafeOutboundUrl::assertSafeResolved((string) $profile->end_point);
            $profileEndpoint = $safe['url'];
        } catch (\InvalidArgumentException) {
            return back()->with('responseError', 'Endpoint API tidak valid atau tidak diizinkan.');
        }

        $params = [];
        if (Schema::hasTable('api_request_param')) {
            $params = DB::table('api_request_param')
                ->where('api_id', (int) $profile->api_id)
                ->where('api_type', 'profile')
                ->pluck('param_value', 'param_key')
                ->map(fn ($value): string => (string) ProviderParam::resolveValue((int) $provider->id, $value))
                ->all();
        }

        if ($params === []) {
            return back()->with('responseError', 'Terjadi kesalahan tidak terduga. (CODE C400)');
        }

        $responseLogger = app(ProviderResponseLogger::class);
        $logContext = ['service_provider_id' => (int) $provider->id];

        try {
            $method = strtoupper((string) ($profile->method ?? 'POST')) ?: 'POST';
            $http = Http::withOptions($safe['options'])->acceptJson()->timeout(15)->connectTimeout(10)->withoutRedirecting();

            $response = $method === 'GET'
                ? $http->get($profileEndpoint, $params)
                : $http->asForm()->post($profileEndpoint, $params);
        } catch (Throwable $e) {
            $responseLogger->record(ProviderResponseLogger::TYPE_ACCOUNT_PROFILE, false, [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ], $logContext);

            return back()->with('responseError', 'Terjadi kesalahan tidak terduga. (CODE C400)');
        }

        if (! $response->successful()) {
            $responseLogger->record(ProviderResponseLogger::TYPE_ACCOUNT_PROFILE, false, [
                'http_status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 60000),
            ], $logContext);

            return back()->with('responseError', 'Terjadi kesalahan tidak terduga. (CODE C400)');
        }

        $json = $response->json();
        if (! is_array($json)) {
            $responseLogger->record(ProviderResponseLogger::TYPE_ACCOUNT_PROFILE, false, [
                'http_status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 60000),
            ], $logContext);

            return back()->with('responseError', 'Terjadi kesalahan tidak terduga. (CODE C400)');
        }

        try {
            $balanceKey = trim((string) ($profile->balance_key ?? '')) ?: 'balance';
            $balance = $this->searchKey($json, $balanceKey);

            if ($balance === null || ! is_numeric($balance)) {
                $responseLogger->record(ProviderResponseLogger::TYPE_ACCOUNT_PROFILE, false, $json, $logContext);

                return back()->with('responseError', 'Terjadi kesalahan tidak terduga. (CODE C400)');
            }

            $balance = (float) $balance;
            if (($provider->currency ?? null) === 'dollar_us') {
                $balance *= (float) ($provider->kurs ?? 0);
            }

            $provider->update(['balance' => $balance]);
        } catch (Throwable) {
            return back()->with('responseError', 'Terjadi kesalahan tidak terduga. (CODE C400)');
        }

        $responseLogger->record(ProviderResponseLogger::TYPE_ACCOUNT_PROFILE, true, $json, $logContext);

        return back()->with('responseSuccess', 'Profil provider berhasil diperbarui.');
    }

    /**
     * Parse `default_parameters` menjadi map [key => value] untuk 3 kolom
     * default provider. Null bila key `default_parameters` tidak ada di
     * input atau bukan array, sehingga jalur lama (field top-level) yang
     * dipakai. Array kosong `[]` valid dan berarti semua kolom default
     * dikosongkan.
     *
     * @return array<string, string>|null
     */
    private function parseDefaultParameters(Request $request): ?array
    {
        $input = $request->all();

        if (! array_key_exists('default_parameters', $input) || ! is_array($input['default_parameters'])) {
            return null;
        }

        $map = [];
        foreach ($input['default_parameters'] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $key = (string) ($row['key'] ?? '');
            if (! in_array($key, self::DEFAULT_PARAMETER_KEYS, true)) {
                continue;
            }

            $map[$key] = (string) ($row['value'] ?? '');
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?int $ignoreId = null): array
    {
        return [
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('api', 'name')->ignore($ignoreId),
            ],
            'currency' => ['nullable', Rule::in(['idr', 'dollar_us'])],
            'kurs' => ['nullable', 'numeric'],
            'profit_type' => ['nullable', Rule::in(['biasa', 'persen'])],
            'profit' => ['nullable', 'numeric'],
            'is_manual' => ['nullable', 'boolean'],
            'is_auto_update' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in([0, 1, '0', '1'])],
            'api_id' => ['nullable', 'string', 'max:255'],
            'api_key' => ['nullable', 'string'],
            'secret_key' => ['nullable', 'string'],
            'default_parameters' => ['nullable', 'array'],
            'default_parameters.*.key' => ['required', 'string', 'distinct', Rule::in(self::DEFAULT_PARAMETER_KEYS)],
            'default_parameters.*.value' => ['nullable', 'string'],
            'end_point' => ['nullable', 'string', 'max:255', $this->safeEndpointRule()],
            'endpoints' => ['nullable', 'array'],
            'endpoints.*.end_point' => ['nullable', 'string', 'max:255', $this->safeEndpointRule()],
            'endpoints.*.method' => ['nullable', 'string', 'max:50'],
            'endpoints.*.success_response' => ['nullable', 'string'],
            'endpoints.*.params' => ['nullable', 'array'],
            'endpoints.*.params.*.param_key' => ['nullable', 'string', 'max:255'],
            'endpoints.*.params.*.param_value' => ['nullable', 'string'],
            'endpoints.*.params.*.param_type' => ['nullable', Rule::in(['custom', 'table_column', 'default_parameter'])],
            'endpoints.*.params.*.param_target' => ['nullable', Rule::in(array_merge([''], self::PARAM_TARGETS))],
            'endpoints.*.balance_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.data_service_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.service_id_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.service_type_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.category_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.service_name_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.description_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.min_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.max_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.price_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.refill_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.cancel_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.order_id_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.status_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.start_count_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.remains_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.refill_id_key' => ['nullable', 'string', 'max:50'],
            'endpoints.*.cancel_id_key' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * Aturan validasi URL endpoint (anti-SSRF). Nilai kosong/null dilewati
     * karena semantik endpoint kosong = tidak diisi.
     */
    private function safeEndpointRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === null) {
                return;
            }

            $endpoint = trim((string) $value);

            if ($endpoint === '') {
                return;
            }

            try {
                SafeOutboundUrl::assertSafe($endpoint);
            } catch (\InvalidArgumentException) {
                $fail('Endpoint tidak valid atau tidak diizinkan.');
            }
        };
    }

    /**
     * Struktur endpoint default (ala seedEndpointConfig legacy) untuk create
     * dan fallback tipe yang belum punya baris di DB.
     *
     * @return array<string, array<string, mixed>>
     */
    private function defaultEndpoints(): array
    {
        $defaultParam = static fn (string $key, string $target): array => [
            'param_key' => $key,
            'param_type' => 'default_parameter',
            'param_value' => '',
            'param_target' => $target,
        ];
        $customParam = static fn (string $key, string $value): array => [
            'param_key' => $key,
            'param_type' => 'custom',
            'param_value' => $value,
            'param_target' => '',
        ];
        $columnParam = static fn (string $key, string $value): array => [
            'param_key' => $key,
            'param_type' => 'table_column',
            'param_value' => $value,
            'param_target' => '',
        ];

        $profileResponse = (string) json_encode(['balance' => '100.84292', 'currency' => 'USD']);
        $serviceResponse = (string) json_encode([[
            'service' => 1,
            'name' => 'Followers',
            'type' => 'Default',
            'category' => 'First Category',
            'rate' => '0.90',
            'min' => '50',
            'max' => '10000',
            'refill' => true,
            'cancel' => true,
        ]]);
        $orderResponse = (string) json_encode(['order' => 23501]);
        $statusResponse = (string) json_encode([
            'charge' => '0.27819',
            'start_count' => '3572',
            'status' => 'Partial',
            'remains' => '157',
            'currency' => 'USD',
        ]);
        $refillResponse = (string) json_encode(['refill' => '1']);
        $refillStatusResponse = (string) json_encode(['status' => 'Completed']);
        $cancelResponse = (string) json_encode(['cancel' => '1']);

        return [
            'profile' => [
                'end_point' => '',
                'method' => 'POST',
                'success_response' => $profileResponse,
                'balance_key' => 'balance',
                'params' => [
                    $defaultParam('key', 'api_key'),
                    $customParam('action', 'balance'),
                ],
            ],
            'service' => [
                'end_point' => '',
                'method' => 'POST',
                'success_response' => $serviceResponse,
                'data_service_key' => '-',
                'service_id_key' => 'service',
                'service_type_key' => 'type',
                'category_key' => 'category',
                'service_name_key' => 'name',
                'description_key' => '-',
                'min_key' => 'min',
                'max_key' => 'max',
                'price_key' => 'rate',
                'refill_key' => 'refill',
                'cancel_key' => 'cancel',
                'params' => [
                    $defaultParam('key', 'api_key'),
                    $customParam('action', 'services'),
                ],
            ],
            'order' => [
                'end_point' => '',
                'method' => 'POST',
                'success_response' => $orderResponse,
                'order_id_key' => 'order',
                'params' => [
                    $defaultParam('key', 'api_key'),
                    $customParam('action', 'add'),
                    $columnParam('link', 'target'),
                    $columnParam('service', 'service_id'),
                    $columnParam('quantity', 'quantity'),
                ],
            ],
            'status' => [
                'end_point' => '',
                'method' => 'POST',
                'success_response' => $statusResponse,
                'status_key' => 'status',
                'start_count_key' => 'start_count',
                'remains_key' => 'remains',
                'params' => [
                    $defaultParam('key', 'api_key'),
                    $customParam('action', 'status'),
                    $columnParam('order', 'id'),
                ],
            ],
            'refill' => [
                'end_point' => '',
                'method' => 'POST',
                'success_response' => $refillResponse,
                'refill_id_key' => 'refill',
                'params' => [
                    $defaultParam('key', 'api_key'),
                    $customParam('action', 'refill'),
                    $columnParam('order', 'order_id'),
                ],
            ],
            'status_refill' => [
                'end_point' => '',
                'method' => 'POST',
                'success_response' => $refillStatusResponse,
                'refill_id_key' => 'status',
                'params' => [
                    $defaultParam('key', 'api_key'),
                    $customParam('action', 'refill_status'),
                    $columnParam('refill', 'order_id'),
                ],
            ],
            'cancel' => [
                'end_point' => '',
                'method' => 'POST',
                'success_response' => $cancelResponse,
                'cancel_id_key' => 'cancel',
                'params' => [
                    $defaultParam('key', 'api_key'),
                    $customParam('action', 'cancel'),
                    $columnParam('order', 'order_id'),
                ],
            ],
        ];
    }

    /**
     * Muat konfigurasi endpoint provider untuk form edit. Nilai rahasia
     * provider yang tersimpan sebagai param custom dikembalikan sebagai
     * default_parameter (tanpa nilai) agar tidak bocor ke browser.
     *
     * @return array<string, array<string, mixed>>
     */
    private function loadEndpoints(ApiProvider $provider): array
    {
        $endpoints = $this->defaultEndpoints();
        $providerId = (int) $provider->id;

        $apiKey = (string) ($provider->api_key ?? '');
        $secretKey = (string) ($provider->secret_key ?? '');
        $apiId = (string) ($provider->api_id ?? '');

        foreach (self::ENDPOINT_TYPES as $type) {
            $table = self::ENDPOINT_TABLES[$type];
            $row = null;

            if (Schema::hasTable($table)) {
                $row = DB::table($table)->where('api_id', $providerId)->orderBy('id')->first();
            }

            if ($row === null) {
                continue;
            }

            $config = $endpoints[$type];
            foreach (array_keys($config) as $field) {
                if ($field === 'params') {
                    continue;
                }
                if (property_exists($row, $field)) {
                    $config[$field] = (string) ($row->{$field} ?? '');
                }
            }

            $params = [];
            if (Schema::hasTable('api_request_param')) {
                $rows = DB::table('api_request_param')
                    ->where('api_id', $providerId)
                    ->where('api_type', $type)
                    ->orderBy('id')
                    ->get();

                foreach ($rows as $param) {
                    $paramType = (string) $param->param_type;
                    $value = (string) $param->param_value;

                    if ($paramType === 'table_column') {
                        $params[] = [
                            'param_key' => (string) $param->param_key,
                            'param_type' => 'table_column',
                            'param_value' => $value,
                            'param_target' => '',
                        ];

                        continue;
                    }

                    $target = ProviderParam::targetFromMarker($value);
                    if ($target === null && $value !== '') {
                        if ($apiKey !== '' && $value === $apiKey) {
                            $target = 'api_key';
                        } elseif ($secretKey !== '' && $value === $secretKey) {
                            $target = 'secret_key';
                        } elseif ($apiId !== '' && $value === $apiId) {
                            $target = 'api_id';
                        }
                    }

                    if ($target !== null) {
                        $params[] = [
                            'param_key' => (string) $param->param_key,
                            'param_type' => 'default_parameter',
                            'param_value' => '',
                            'param_target' => $target,
                        ];
                    } else {
                        $params[] = [
                            'param_key' => (string) $param->param_key,
                            'param_type' => 'custom',
                            'param_value' => $value,
                            'param_target' => '',
                        ];
                    }
                }
            }

            $config['params'] = $params;
            $endpoints[$type] = $config;
        }

        return $endpoints;
    }

    /**
     * Simpan konfigurasi endpoint + parameter dari form (7 tipe).
     * Endpoint dengan end_point kosong dilewati total.
     *
     * @param  array<string, mixed>  $endpoints
     */
    private function saveEndpoints(ApiProvider $provider, array $endpoints): void
    {
        DB::transaction(function () use ($provider, $endpoints): void {
            $providerId = (int) $provider->id;

            foreach (self::ENDPOINT_TYPES as $type) {
                if (! array_key_exists($type, $endpoints) || ! is_array($endpoints[$type])) {
                    continue;
                }

                $incoming = $endpoints[$type];
                $endPoint = trim((string) ($incoming['end_point'] ?? ''));

                if ($endPoint === '') {
                    continue;
                }

                try {
                    $endPoint = SafeOutboundUrl::assertSafe($endPoint);
                } catch (\InvalidArgumentException) {
                    throw ValidationException::withMessages([
                        "endpoints.$type.end_point" => 'Endpoint tidak valid atau tidak diizinkan.',
                    ]);
                }

                $method = strtoupper(trim((string) ($incoming['method'] ?? '')));
                if ($method === '') {
                    $method = 'POST';
                }

                $row = [
                    'api_id' => $providerId,
                    'end_point' => $endPoint,
                    'method' => $method,
                    'success_response' => str_replace('\t', '', (string) ($incoming['success_response'] ?? '')),
                ];

                foreach (self::ENDPOINT_KEY_FIELDS[$type] as $field) {
                    $value = trim((string) ($incoming[$field] ?? ''));

                    if ($field === 'description_key') {
                        if ($value === '') {
                            $value = '-';
                        }
                    } elseif ($value === '') {
                        $label = self::ENDPOINT_KEY_LABELS[$field] ?? $field;

                        throw ValidationException::withMessages([
                            "endpoints.$type.$field" => 'Kolom '.$label.' wajib diisi.',
                        ]);
                    }

                    $row[$field] = $value;
                }

                $params = $this->normalizeEndpointParams($provider, $type, $incoming['params'] ?? []);

                $table = self::ENDPOINT_TABLES[$type];
                if (Schema::hasTable($table)) {
                    $existing = DB::table($table)->where('api_id', $providerId)->orderBy('id')->first();
                    if ($existing !== null) {
                        DB::table($table)->where('id', $existing->id)->update($row);
                    } else {
                        DB::table($table)->insert($row);
                    }
                }

                if (Schema::hasTable('api_request_param')) {
                    DB::table('api_request_param')
                        ->where('api_id', $providerId)
                        ->where('api_type', $type)
                        ->delete();

                    foreach ($params as $param) {
                        DB::table('api_request_param')->insert([
                            'param_key' => $param['param_key'],
                            'param_value' => $param['param_value'],
                            'param_type' => $param['param_type'],
                            'api_type' => $type,
                            'api_id' => $providerId,
                        ]);
                    }
                }
            }
        });
    }

    /**
     * Normalisasi parameter UI ke bentuk kolom api_request_param.
     * default_parameter disimpan sebagai marker aman (param_type custom,
     * enum legacy) dan di-resolve saat runtime; param custom yang nilainya
     * persis sama dengan secret provider juga diubah menjadi marker.
     *
     * @return list<array{param_key: string, param_value: string, param_type: string}>
     */
    private function normalizeEndpointParams(ApiProvider $provider, string $type, mixed $rawParams): array
    {
        if (! is_array($rawParams)) {
            $rawParams = [];
        }

        $normalized = [];

        foreach ($rawParams as $param) {
            if (! is_array($param)) {
                continue;
            }

            $key = trim((string) ($param['param_key'] ?? ''));
            $paramType = trim((string) ($param['param_type'] ?? ''));
            if ($paramType === '') {
                $paramType = 'custom';
            }
            $value = (string) ($param['param_value'] ?? '');
            $target = trim((string) ($param['param_target'] ?? ''));

            // Marker provider default hanya boleh dihasilkan internal oleh
            // default_parameter/normalisasi secret asli, bukan dari input.
            if (ProviderParam::isMarker($value) || ProviderParam::isMarker(trim($value))) {
                throw ValidationException::withMessages([
                    "endpoints.$type.params" => 'Marker provider default tidak boleh diisi langsung dari input.',
                ]);
            }

            if ($key === '') {
                $hasContent = $paramType === 'default_parameter'
                    ? ($target !== '' || $value !== '')
                    : trim($value) !== '';

                if ($hasContent) {
                    throw ValidationException::withMessages([
                        "endpoints.$type.params" => 'Key parameter wajib diisi.',
                    ]);
                }

                continue;
            }

            if ($paramType === 'default_parameter') {
                if (! in_array($target, self::PARAM_TARGETS, true)) {
                    throw ValidationException::withMessages([
                        "endpoints.$type.params" => 'Target Default Parameter tidak valid.',
                    ]);
                }

                $normalized[] = [
                    'param_key' => $key,
                    'param_value' => ProviderParam::markerFor($target),
                    'param_type' => 'custom',
                ];
            } elseif ($paramType === 'table_column') {
                $columnValue = trim($value);
                if ($columnValue === '') {
                    throw ValidationException::withMessages([
                        "endpoints.$type.params" => 'Nilai Table Column wajib diisi.',
                    ]);
                }

                $normalized[] = [
                    'param_key' => $key,
                    'param_value' => $columnValue,
                    'param_type' => 'table_column',
                ];
            } elseif ($paramType === 'custom') {
                $normalized[] = [
                    'param_key' => $key,
                    'param_value' => ProviderParam::normalizeForStorage((int) $provider->id, $value),
                    'param_type' => 'custom',
                ];
            } else {
                throw ValidationException::withMessages([
                    "endpoints.$type.params" => 'Tipe parameter tidak valid.',
                ]);
            }
        }

        return $normalized;
    }

    /**
     * Presenter aman: secret provider di-mask, tidak pernah mentah.
     *
     * @return array{id: int, name: string, api_id: string, currency: string, kurs: float, profit_type: string, profit: float, is_auto_update: bool, is_manual: bool, balance: float, status: int, api_key: string, api_key_filled: bool, secret_key: string, secret_key_filled: bool}
     */
    private function present(ApiProvider $provider): array
    {
        $apiKey = (string) ($provider->api_key ?? '');
        $secretKey = (string) ($provider->secret_key ?? '');

        return [
            'id' => (int) $provider->id,
            'name' => (string) $provider->name,
            'api_id' => (string) ($provider->api_id ?? ''),
            'currency' => (string) ($provider->currency ?? 'idr'),
            'kurs' => (float) ($provider->kurs ?? 0),
            'profit_type' => (string) ($provider->profit_type ?? 'biasa'),
            'profit' => (float) ($provider->profit ?? 0),
            'is_auto_update' => (bool) ($provider->is_auto_update ?? 0),
            'is_manual' => (bool) ($provider->is_manual ?? 0),
            'balance' => (float) ($provider->balance ?? 0),
            'status' => (int) ($provider->status ?? 1),
            'api_key' => $apiKey !== '' ? self::MASK : '',
            'api_key_filled' => $apiKey !== '',
            'secret_key' => $secretKey !== '' ? self::MASK : '',
            'secret_key_filled' => $secretKey !== '',
        ];
    }

    /**
     * Buat konfigurasi endpoint default ala CI Apis@form (dipanggil hanya
     * bila end_point diisi saat store). Param `key` berisi api key
     * provider dan hanya disimpan di DB (api_request_param), tidak
     * pernah dikirim ke browser.
     */
    private function seedEndpointConfig(int $apiId, string $endPoint, string $apiKey): void
    {
        try {
            $endPoint = SafeOutboundUrl::assertSafe($endPoint);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([
                'end_point' => 'Endpoint tidak valid atau tidak diizinkan.',
            ]);
        }

        DB::transaction(function () use ($apiId, $endPoint, $apiKey): void {
            $example = static fn (array $data): string => (string) json_encode($data);

            if (Schema::hasTable('api_profile')) {
                DB::table('api_profile')->insert([
                    'api_id' => $apiId,
                    'end_point' => $endPoint,
                    'success_response' => $example(['balance' => '100.84292', 'currency' => 'USD']),
                    'method' => 'POST',
                    'balance_key' => 'balance',
                ]);
            }

            if (Schema::hasTable('api_service')) {
                DB::table('api_service')->insert([
                    'api_id' => $apiId,
                    'end_point' => $endPoint,
                    'success_response' => $example([[
                        'service' => 1, 'name' => 'Followers', 'type' => 'Default',
                        'category' => 'First Category', 'rate' => '0.90',
                        'min' => '50', 'max' => '10000', 'refill' => true, 'cancel' => true,
                    ]]),
                    'method' => 'POST',
                    'data_service_key' => '-',
                    'service_id_key' => 'service',
                    'service_type_key' => 'type',
                    'category_key' => 'category',
                    'service_name_key' => 'name',
                    'description_key' => '-',
                    'min_key' => 'min',
                    'max_key' => 'max',
                    'price_key' => 'rate',
                    'refill_key' => 'refill',
                    'cancel_key' => 'cancel',
                ]);
            }

            if (Schema::hasTable('api_order')) {
                DB::table('api_order')->insert([
                    'api_id' => $apiId,
                    'end_point' => $endPoint,
                    'success_response' => $example(['order' => 23501]),
                    'method' => 'POST',
                    'order_id_key' => 'order',
                ]);
            }

            if (Schema::hasTable('api_status')) {
                DB::table('api_status')->insert([
                    'api_id' => $apiId,
                    'end_point' => $endPoint,
                    'success_response' => $example([
                        'charge' => '0.27819', 'start_count' => '3572',
                        'status' => 'Partial', 'remains' => '157', 'currency' => 'USD',
                    ]),
                    'method' => 'POST',
                    'status_key' => 'status',
                    'start_count_key' => 'start_count',
                    'remains_key' => 'remains',
                ]);
            }

            if (Schema::hasTable('api_refill')) {
                DB::table('api_refill')->insert([
                    'api_id' => $apiId,
                    'end_point' => $endPoint,
                    'success_response' => $example(['refill' => '1']),
                    'method' => 'POST',
                    'refill_id_key' => 'refill',
                ]);
            }

            if (Schema::hasTable('api_cancel')) {
                DB::table('api_cancel')->insert([
                    'api_id' => $apiId,
                    'end_point' => $endPoint,
                    'success_response' => $example(['cancel' => '1']),
                    'method' => 'POST',
                    'cancel_id_key' => 'cancel',
                ]);
            }

            if (Schema::hasTable('api_refill_status')) {
                DB::table('api_refill_status')->insert([
                    'api_id' => $apiId,
                    'end_point' => $endPoint,
                    'success_response' => $example(['status' => 'Completed']),
                    'method' => 'POST',
                    'refill_id_key' => 'status',
                ]);
            }

            if (Schema::hasTable('api_request_param')) {
                // Param `key` merujuk ke field api_key provider lewat marker
                // aman; nilai secret plaintext tidak pernah disimpan di DB.
                $keyValue = ProviderParam::normalizeForStorage($apiId, $apiKey);

                $params = [
                    'profile' => [
                        ['key', $keyValue, 'custom'],
                        ['action', 'balance', 'custom'],
                    ],
                    'service' => [
                        ['key', $keyValue, 'custom'],
                        ['action', 'services', 'custom'],
                    ],
                    'order' => [
                        ['key', $keyValue, 'custom'],
                        ['action', 'add', 'custom'],
                        ['link', 'target', 'table_column'],
                        ['service', 'service_id', 'table_column'],
                        ['quantity', 'quantity', 'table_column'],
                    ],
                    'status' => [
                        ['key', $keyValue, 'custom'],
                        ['action', 'status', 'custom'],
                        ['order', 'id', 'table_column'],
                    ],
                    'refill' => [
                        ['key', $keyValue, 'custom'],
                        ['action', 'refill', 'custom'],
                        ['order', 'order_id', 'table_column'],
                    ],
                    'cancel' => [
                        ['key', $keyValue, 'custom'],
                        ['action', 'cancel', 'custom'],
                        ['order', 'order_id', 'table_column'],
                    ],
                    'status_refill' => [
                        ['key', $keyValue, 'custom'],
                        ['action', 'refill_status', 'custom'],
                        ['refill', 'order_id', 'table_column'],
                    ],
                ];

                foreach ($params as $apiType => $rows) {
                    foreach ($rows as [$paramKey, $paramValue, $paramType]) {
                        DB::table('api_request_param')->insert([
                            'param_key' => $paramKey,
                            'param_value' => $paramValue,
                            'param_type' => $paramType,
                            'api_type' => $apiType,
                            'api_id' => $apiId,
                        ]);
                    }
                }
            }
        });
    }

    /** Cari key secara rekursif di array JSON (padanan sederhana search_key CI). */
    private function searchKey(array $data, string $key): mixed
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        foreach ($data as $value) {
            if (is_array($value)) {
                $found = $this->searchKey($value, $key);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
