<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ManagesApiMapping;
use App\Http\Controllers\Controller;
use App\Models\ApiRefill;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response as InertiaResponse;

/**
 * Admin mapping API Refill: endpoint/kunci respons refill upstream.
 * Padanan CI admin/Api_refill (index, form, delete). Tabel: api_refill.
 * Resource: /admin/api-refill (diwiring mandor).
 */
class ApiRefillController extends Controller
{
    use ManagesApiMapping;

    public function index(Request $request): InertiaResponse
    {
        return $this->mappingIndex($request);
    }

    public function create(): InertiaResponse
    {
        return $this->mappingCreate();
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->mappingStore($request);
    }

    public function edit(int $id): InertiaResponse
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
            'model' => ApiRefill::class,
            'table' => 'api_refill',
            'component' => 'admin/api-refill',
            'indexUrl' => '/admin/api-refill',
            'title' => 'API Refill',
            'apiType' => 'refill',
            'methodMax' => 255,
            'keyFields' => [
                'refill_id_key' => 'Response Refill ID',
            ],
            'optionalKeyFields' => [],
        ];
    }
}
