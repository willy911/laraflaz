<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ManagesApiMapping;
use App\Http\Controllers\Controller;
use App\Models\ApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response as InertiaResponse;

/**
 * Admin mapping API Service: endpoint/kunci respons daftar layanan upstream.
 * Padanan CI admin/Api_service (index, form, delete). Tabel: api_service.
 * Di CI level owner; guard rute diwiring mandor.
 * Kolom opsional data_service_key/service_type_key/description_key/
 * refill_key/cancel_key diisi '-' bila kosong (semantik CI), karena
 * kelimanya NOT NULL tanpa default.
 * Resource: /admin/api-service (diwiring mandor).
 */
class ApiServiceController extends Controller
{
    use ManagesApiMapping;

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        return $this->mappingIndex($request);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        return $this->mappingCreate();
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->mappingStore($request);
    }

    public function edit(int $id): InertiaResponse|RedirectResponse
    {
        return $this->mappingEdit($id);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        return $this->mappingUpdate($request, $id);
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        return $this->mappingDestroy($request, $id);
    }

    protected function mappingConfig(): array
    {
        return [
            'model' => ApiService::class,
            'table' => 'api_service',
            'component' => 'admin/api-service',
            'indexUrl' => '/admin/api-service',
            'title' => 'API Layanan',
            'apiType' => 'service',
            'ownerOnly' => true,
            'methodMax' => 50,
            'keyFields' => [
                'service_id_key' => 'Response ID Service',
                'category_key' => 'Response Category Service',
                'service_name_key' => 'Response Nama Service',
                'min_key' => 'Response Min Service',
                'max_key' => 'Response Max Service',
                'price_key' => 'Response Price Service',
            ],
            'optionalKeyFields' => [
                'data_service_key' => 'Response Data Service',
                'service_type_key' => 'Response Type Service',
                'description_key' => 'Response Description Service',
                'refill_key' => 'Response Refill',
                'cancel_key' => 'Response Cancel',
            ],
        ];
    }
}
