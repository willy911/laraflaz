<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ManagesApiMapping;
use App\Http\Controllers\Controller;
use App\Models\ApiProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response as InertiaResponse;

/**
 * Admin mapping API Profile: endpoint/kunci respons profil & saldo upstream.
 * Padanan CI admin/Api_profile (index, form, delete). Tabel: api_profile.
 * Di CI level owner; guard rute diwiring mandor.
 * Resource: /admin/api-profile (diwiring mandor).
 */
class ApiProfileController extends Controller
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
            'model' => ApiProfile::class,
            'table' => 'api_profile',
            'component' => 'admin/api-profile',
            'indexUrl' => '/admin/api-profile',
            'title' => 'API Profil',
            'apiType' => 'profile',
            'ownerOnly' => true,
            'methodMax' => 255,
            'keyFields' => [
                'balance_key' => 'Response Balance',
            ],
            'optionalKeyFields' => [],
        ];
    }
}
