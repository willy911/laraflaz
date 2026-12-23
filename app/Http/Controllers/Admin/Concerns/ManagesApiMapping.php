<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\ApiProvider;
use App\Support\ProviderParam;
use App\Support\SafeOutboundUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Pola bersama 7 modul admin mapping API CI (Api_cancel, Api_order,
 * Api_profile, Api_refill, Api_refill_status, Api_service, Api_status).
 *
 * Ketujuh tabel adalah baris konfigurasi endpoint upstream per provider:
 * `api_id` (FK longgar ke tabel `api`), `end_point`, `method`,
 * `success_response`, dan kolom `*_key` (nama kunci respons JSON provider).
 * Baris parameter dinamis disimpan di `api_request_param`
 * (api_id + api_type). TIDAK ada kredensial provider di ketujuh tabel ini —
 * secret hanya ada di tabel `api` (api_id/api_key/secret_key) dan tidak
 * pernah dimuat/dikirim dari modul ini (daftar provider untuk <select>
 * hanya id+name).
 *
 * Konfigurasi per modul (dari mappingConfig() tiap controller):
 *  - model:      class model tabel mapping
 *  - table:      nama tabel
 *  - component:  prefix komponen Inertia, mis. "admin/api-order"
 *  - indexUrl:   URL index untuk redirect (diwiring via routes oleh mandor)
 *  - title:      judul halaman
 *  - apiType:    nilai api_request_param.api_type
 *  - methodMax:  panjang maksimum kolom method sesuai skema nyata
 *  - keyFields:  [kolom => label] kolom *_key wajib (NOT NULL, varchar 50)
 *  - optionalKeyFields: [kolom => label] kolom *_key opsional; kosong
 *    diisi '-' mengikuti semantik CI (hanya api_service)
 *
 * Guard rute (auth:admin; khusus modul owner di CI: order/profile/service/
 * status) diwiring mandor, mengikuti pola ApiProviderController.
 */
trait ManagesApiMapping
{
    use AuthorizesAdminOwner;

    /** Placeholder untuk param yang nilainya secret/marker provider. */
    private const PARAM_MASK = '••••••••';

    /**
     * @return array<string, mixed>
     */
    abstract protected function mappingConfig(): array;

    /**
     * Guard defensif: modul mapping ditandai `ownerOnly` di mappingConfig()
     * hanya boleh diakses admin level `owner`.
     */
    protected function mappingOwnerDenied(): ?RedirectResponse
    {
        if (! (bool) ($this->mappingConfig()['ownerOnly'] ?? false)) {
            return null;
        }

        return $this->ownerDenied();
    }

    protected function mappingIndex(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->mappingOwnerDenied()) {
            return $denied;
        }

        $config = $this->mappingConfig();
        $search = trim((string) $request->input('search', ''));
        $table = $config['table'];

        $itemsQuery = $this->mappingModel($config)::query()
            ->select([
                $table.'.*',
                'api.name as api_name',
                DB::raw("(SELECT COUNT(*) FROM api_request_param WHERE api_request_param.api_id = {$table}.api_id AND api_request_param.api_type = '".str_replace("'", "''", $config['apiType'])."') AS params_count"),
            ])
            ->leftJoin('api', 'api.id', '=', $table.'.api_id')
            ->when($search !== '', function (Builder $query) use ($search, $table): void {
                $query->where(function (Builder $q) use ($search, $table): void {
                    $q->where('api.name', 'like', '%'.$search.'%')
                        ->orWhere($table.'.end_point', 'like', '%'.$search.'%');

                    if (is_numeric($search)) {
                        $q->orWhere($table.'.id', (int) $search)
                            ->orWhere($table.'.api_id', (int) $search);
                    }
                });
            });

        $items = $this->applyTableSort($itemsQuery, $request, 'id', 'desc', $table, [
            'api_name' => 'api.name',
        ])
            ->paginate(15)
            ->withQueryString();

        return Inertia::render($config['component'].'/Index', [
            'items' => $items,
            'filters' => [
                'search' => $search,
            ],
        ]);
    }

    protected function mappingCreate(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->mappingOwnerDenied()) {
            return $denied;
        }

        $config = $this->mappingConfig();

        return Inertia::render($config['component'].'/Create', [
            'apis' => $this->providerOptions(),
        ]);
    }

    protected function mappingStore(Request $request): RedirectResponse
    {
        if ($denied = $this->mappingOwnerDenied()) {
            return $denied;
        }

        $config = $this->mappingConfig();
        $validated = $this->validateMapping($request, $config);

        // CI: satu baris mapping per provider (cek api_id sudah ada).
        if ($this->mappingModel($config)::query()->where('api_id', $validated['api_id'])->exists()) {
            throw ValidationException::withMessages([
                'api_id' => 'Request '.$config['title'].' untuk Nama API ini sudah ada didatabase.',
            ]);
        }

        $row = DB::transaction(function () use ($config, $validated): Model {
            $row = $this->mappingModel($config)::query()->create($validated['data']);
            $params = $this->prepareParams($validated['params'] ?? [], (int) $validated['api_id'], []);
            $this->syncParams($config, $validated['api_id'], $params);

            return $row;
        });

        return redirect($config['indexUrl'])
            ->with('responseSuccess', "Data #{$row->id} berhasil ditambahkan.");
    }

    protected function mappingEdit(int $id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->mappingOwnerDenied()) {
            return $denied;
        }

        $config = $this->mappingConfig();
        $row = $this->mappingModel($config)::query()->findOrFail($id);

        $provider = ApiProvider::query()->find((int) $row->api_id);
        $secretValues = [];
        if ($provider !== null) {
            foreach (['api_id', 'api_key', 'secret_key'] as $column) {
                $secretValue = (string) ($provider->{$column} ?? '');
                if ($secretValue !== '') {
                    $secretValues[] = $secretValue;
                }
            }
        }

        $params = DB::table('api_request_param')
            ->select(['id', 'param_key', 'param_value', 'param_type'])
            ->where('api_id', $row->api_id)
            ->where('api_type', $config['apiType'])
            ->orderBy('id')
            ->get()
            ->map(function (object $param) use ($secretValues): object {
                $value = (string) $param->param_value;

                if (ProviderParam::isMarker($value)
                    || ($value !== '' && in_array($value, $secretValues, true))) {
                    $param->param_value = self::PARAM_MASK;
                }

                return $param;
            });

        return Inertia::render($config['component'].'/Edit', [
            'item' => $row,
            'apis' => $this->providerOptions(),
            'params' => $params,
        ]);
    }

    protected function mappingUpdate(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->mappingOwnerDenied()) {
            return $denied;
        }

        $config = $this->mappingConfig();
        $row = $this->mappingModel($config)::query()->findOrFail($id);
        $validated = $this->validateMapping($request, $config);

        // CI: api_id boleh berubah, tapi tidak boleh menimpa baris lain.
        if ((int) $validated['api_id'] !== (int) $row->api_id
            && $this->mappingModel($config)::query()
                ->where('api_id', $validated['api_id'])
                ->whereKeyNot($row->getKey())
                ->exists()) {
            throw ValidationException::withMessages([
                'api_id' => 'Request '.$config['title'].' untuk Nama API ini sudah ada didatabase.',
            ]);
        }

        DB::transaction(function () use ($config, $row, $validated): void {
            $previousApiId = (int) $row->api_id;
            $row->forceFill($validated['data'])->save();

            // params === null berarti field tidak dikirim: biarkan apa adanya.
            if ($validated['params'] !== null) {
                // Ambil nilai mentah tersimpan SEBELUM delete agar field
                // yang tampil masked di form tidak menimpa marker/secret
                // dengan string mask.
                $existingParams = DB::table('api_request_param')
                    ->where('api_id', $previousApiId)
                    ->where('api_type', $config['apiType'])
                    ->orderBy('id')
                    ->get(['param_key', 'param_value'])
                    ->all();

                $params = $this->prepareParams(
                    $validated['params'],
                    (int) $validated['api_id'],
                    $existingParams
                );

                $this->deleteParams($config, $previousApiId);
                $this->syncParams($config, $validated['api_id'], $params);
            }
        });

        return redirect($config['indexUrl'])
            ->with('responseSuccess', "Data #{$row->id} berhasil diperbarui.");
    }

    protected function mappingDestroy(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->mappingOwnerDenied()) {
            return $denied;
        }

        $config = $this->mappingConfig();
        $row = $this->mappingModel($config)::query()->findOrFail($id);

        DB::transaction(function () use ($config, $row): void {
            // CI delete(): parameter api_request_param ikut terhapus.
            $this->deleteParams($config, (int) $row->api_id);
            $row->delete();
        });

        return redirect()->back(fallback: $config['indexUrl'])
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    /**
     * @return class-string<Model>
     */
    private function mappingModel(array $config): string
    {
        return $config['model'];
    }

    /**
     * Opsi provider untuk <select>: HANYA id + name. Kolom kredensial
     * tabel `api` (api_id, api_key, secret_key) tidak pernah dimuat.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function providerOptions(): array
    {
        return ApiProvider::query()
            ->select(['id', 'name'])
            ->orderBy('name')
            ->get()
            ->map(fn (ApiProvider $api): array => [
                'id' => (int) $api->id,
                'name' => (string) $api->name,
            ])
            ->all();
    }

    /**
     * @return array{api_id: int, data: array<string, mixed>, params: array<int, array{param_key: string, param_value: string, param_type: string}>|null}
     */
    private function validateMapping(Request $request, array $config): array
    {
        $rules = [
            'api_id' => ['required', 'integer', 'exists:api,id'],
            'end_point' => ['required', 'string', 'max:255'],
            'method' => ['required', 'string', 'max:'.(int) $config['methodMax']],
            'success_response' => ['required', 'string'],
        ];

        foreach ($config['keyFields'] as $field => $label) {
            $rules[$field] = ['required', 'string', 'max:50'];
        }

        foreach ($config['optionalKeyFields'] as $field => $label) {
            $rules[$field] = ['nullable', 'string', 'max:50'];
        }

        $rules['params'] = ['nullable', 'array'];
        $rules['params.*.param_key'] = ['nullable', 'string', 'max:255'];
        $rules['params.*.param_value'] = ['nullable', 'string'];
        $rules['params.*.param_type'] = ['nullable', 'string', 'in:custom,table_column'];

        $validated = $request->validate($rules);

        // Baris param yang sepenuhnya kosong dibuang (CI mengabaikan baris kosong di form).
        $params = null;
        if (array_key_exists('params', $validated) && $validated['params'] !== null) {
            $params = [];
            foreach ($validated['params'] as $param) {
                $key = trim((string) ($param['param_key'] ?? ''));
                $value = (string) ($param['param_value'] ?? '');
                $type = (string) ($param['param_type'] ?? 'custom');

                // Marker provider default hanya boleh dihasilkan internal
                // (normalisasi secret asli/pemulihan dari DB), tidak boleh
                // dikirim langsung lewat input request.
                if (ProviderParam::isMarker($value) || ProviderParam::isMarker(trim($value))) {
                    throw ValidationException::withMessages([
                        'params' => 'Marker provider default tidak boleh diisi langsung dari input.',
                    ]);
                }

                if ($key === '' && trim($value) === '') {
                    continue;
                }

                if ($key === '') {
                    throw ValidationException::withMessages([
                        'params' => 'Nama parameter (param_key) wajib diisi untuk setiap baris parameter.',
                    ]);
                }

                $params[] = [
                    'param_key' => $key,
                    'param_value' => $value,
                    'param_type' => $type !== '' ? $type : 'custom',
                ];
            }
        }

        try {
            $endPoint = SafeOutboundUrl::assertSafe((string) $validated['end_point']);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([
                'end_point' => 'Endpoint tidak valid atau tidak diizinkan.',
            ]);
        }

        $data = [
            'api_id' => (int) $validated['api_id'],
            'end_point' => $endPoint,
            // CI: str_replace('\t', '', success_response).
            'method' => trim($validated['method']),
            'success_response' => str_replace('\t', '', $validated['success_response']),
        ];

        foreach ($config['keyFields'] as $field => $label) {
            $data[$field] = trim((string) $validated[$field]);
        }

        foreach ($config['optionalKeyFields'] as $field => $label) {
            $value = trim((string) ($validated[$field] ?? ''));
            $data[$field] = $value !== '' ? $value : '-';
        }

        return [
            'api_id' => (int) $validated['api_id'],
            'data' => $data,
            'params' => $params,
        ];
    }

    /**
     * Siapkan parameter sebelum insert: pulihkan nilai mentah untuk field
     * masked (berdasarkan baris existing), ubah nilai custom yang persis
     * sama dengan secret provider menjadi marker aman, dan jangan pernah
     * menyimpan string mask literal ke DB.
     *
     * @param  array<int, array{param_key: string, param_value: string, param_type: string}>  $params
     * @param  array<int, object>  $existingParams
     * @return array<int, array{param_key: string, param_value: string, param_type: string}>
     */
    private function prepareParams(array $params, int $apiId, array $existingParams): array
    {
        $existingByKey = [];
        foreach ($existingParams as $existing) {
            $existingKey = (string) $existing->param_key;
            $existingByKey[$existingKey][] = (string) $existing->param_value;
        }

        $prepared = [];
        foreach ($params as $param) {
            $key = (string) $param['param_key'];
            $value = (string) $param['param_value'];
            $type = (string) $param['param_type'];

            if ($value === self::PARAM_MASK) {
                $value = '';
                if (! empty($existingByKey[$key])) {
                    $value = (string) array_shift($existingByKey[$key]);
                }
            }

            if ($type === 'custom' && $value !== '' && $value !== self::PARAM_MASK) {
                $value = ProviderParam::normalizeForStorage($apiId, $value);
            }

            if ($value === self::PARAM_MASK) {
                $value = '';
            }

            $prepared[] = [
                'param_key' => $key,
                'param_value' => $value,
                'param_type' => $type,
            ];
        }

        return $prepared;
    }

    /**
     * @param  array<int, array{param_key: string, param_value: string, param_type: string}>  $params
     */
    private function syncParams(array $config, int $apiId, array $params): void
    {
        foreach ($params as $param) {
            DB::table('api_request_param')->insert([
                'param_key' => $param['param_key'],
                'param_value' => $param['param_value'],
                'param_type' => $param['param_type'],
                'api_type' => $config['apiType'],
                'api_id' => $apiId,
            ]);
        }
    }

    private function deleteParams(array $config, int $apiId): void
    {
        DB::table('api_request_param')
            ->where('api_id', $apiId)
            ->where('api_type', $config['apiType'])
            ->delete();
    }
}
