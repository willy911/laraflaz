<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ManagesApiMapping;
use App\Http\Controllers\Controller;
use App\Models\ApiCancel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response as InertiaResponse;

/**
 * Admin mapping API Cancel: endpoint/kunci respons pembatalan order upstream.
 * Padanan CI admin/Api_cancel (index, form, delete). Tabel: api_cancel.
 * Resource: GET/POST /admin/api-cancel, GET /admin/api-cancel/create,
 * GET /admin/api-cancel/{id}/edit, PUT|PATCH + DELETE /admin/api-cancel/{id}
 * (diwiring mandor).
 */
class ApiCancelController extends Controller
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
            'model' => ApiCancel::class,
            'table' => 'api_cancel',
            'component' => 'admin/api-cancel',
            'indexUrl' => '/admin/api-cancel',
            'title' => 'API Cancel',
            'apiType' => 'cancel',
            'ownerOnly' => true,
            'methodMax' => 255,
            'keyFields' => [
                'cancel_id_key' => 'Response Cancel ID',
            ],
            'optionalKeyFields' => [],
        ];
    }
}
