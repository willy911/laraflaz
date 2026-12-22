<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Http\Request;

class ServiceCatalogController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search', ''));
        $category = $request->input('category');

        // Hanya kolom publik yang dipilih agar field sensitif (profit,
        // api_id, api_service_id, custom_profit) tidak pernah bocor ke
        // halaman publik lewat props Inertia/paginator.
        $query = Service::query()
            ->select([
                'service.id',
                'service.service_category_id',
                'service.name',
                'service.price',
                'service.min',
                'service.max',
                'service.type',
            ])
            ->with(['category' => fn ($q) => $q->select(['id', 'name'])])
            ->where('service.status', 1)
            ->leftJoin('service_category', 'service_category.id', '=', 'service.service_category_id');

        $this->applyTableSort($query, $request, '', 'asc', 'service', [
            'category' => 'service_category.name',
        ]);

        $query->orderBy('service_category.name')
            ->orderBy('service.name');

        if ($category !== null && $category !== '') {
            $query->where('service.service_category_id', (int) $category);
        }

        if ($search !== '') {
            // Escape wildcard LIKE agar pencarian diperlakukan literal.
            $escaped = addcslashes($search, '\\%_');
            $query->where('service.name', 'like', '%' . $escaped . '%');
        }

        $services = $query->paginate(20)->withQueryString();

        // Tabel service_category hanya punya kolom id, slug, name (tidak
        // ada kolom status aktif) — tampilkan semua, urut nama.
        $categories = ServiceCategory::query()
            ->orderBy('name')
            ->get(['id', 'name']);

        return inertia('guest/Services', [
            'services' => $services,
            'categories' => $categories,
            'filters' => [
                'search' => $search,
                'category' => $category !== null ? (string) $category : '',
            ],
        ]);
    }

    public function show($id)
    {
        // service_category_id ikut dipilih agar eager load category bisa
        // match; kolom ini tidak dimasukkan ke array yang dikembalikan.
        $service = Service::query()
            ->select([
                'id',
                'service_category_id',
                'name',
                'description',
                'price',
                'min',
                'max',
                'type',
            ])
            ->with(['category' => fn ($q) => $q->select(['id', 'name'])])
            ->where('status', 1)
            ->findOrFail($id);

        return inertia('guest/ServiceDetail', [
            'service' => [
                'id' => $service->id,
                'name' => $service->name,
                'category' => $service->category?->name,
                'description' => $service->description,
                'price' => $service->price,
                'min' => $service->min,
                'max' => $service->max,
                'type' => $service->type,
            ],
        ]);
    }
}
