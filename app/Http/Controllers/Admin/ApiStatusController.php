<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ManagesApiMapping;
use App\Http\Controllers\Controller;
use App\Models\ApiStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response as InertiaResponse;

/**
 * Admin mapping API Status: endpoint/kunci respons status order upstream.
 * Padanan CI admin/Api_status (index, form, delete). Tabel: api_status.
 * Di CI level owner; guard rute diwiring mandor.
 * Resource: /admin/api-status (diwiring mandor).
 */
class ApiStatusController extends Controller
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
            'model' => ApiStatus::class,
            'table' => 'api_status',
            'component' => 'admin/api-status',
            'indexUrl' => '/admin/api-status',
            'title' => 'API Status',
            'apiType' => 'status',
            'ownerOnly' => true,
            'methodMax' => 50,
            'keyFields' => [
                'status_key' => 'Status Key',
                'start_count_key' => 'Start Count Key',
                'remains_key' => 'Remains Key',
            ],
            'optionalKeyFields' => [],
        ];
    }
}
