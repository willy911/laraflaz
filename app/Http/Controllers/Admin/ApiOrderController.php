<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ManagesApiMapping;
use App\Http\Controllers\Controller;
use App\Models\ApiOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response as InertiaResponse;

/**
 * Admin mapping API Order: endpoint/kunci respons pembuatan order upstream.
 * Padanan CI admin/Api_order (index, form, delete). Tabel: api_order.
 * Di CI level owner; guard rute diwiring mandor.
 * Resource: /admin/api-order (diwiring mandor).
 */
class ApiOrderController extends Controller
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
            'model' => ApiOrder::class,
            'table' => 'api_order',
            'component' => 'admin/api-order',
            'indexUrl' => '/admin/api-order',
            'title' => 'API Order',
            'apiType' => 'order',
            'ownerOnly' => true,
            'methodMax' => 255,
            'keyFields' => [
                'order_id_key' => 'Response Order ID',
            ],
            'optionalKeyFields' => [],
        ];
    }
}
