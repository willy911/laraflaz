<?php

namespace App\Http\Controllers\Api\Rest\V1;

use App\Http\Controllers\Controller;
use App\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Service::query()
            ->where('status', 1)
            ->where('api', 1)
            ->with('category')
            ->orderBy('id', 'asc');

        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . trim((string) $request->input('search')) . '%');
        }

        if ($request->filled('category_id') && is_numeric($request->input('category_id'))) {
            $query->where('service_category_id', (int) $request->input('category_id'));
        }

        $paginator = $query->paginate($this->resolvePerPage($request));

        $data = collect($paginator->items())
            ->map(fn (Service $service): array => $this->formatService($service))
            ->values()
            ->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $service = Service::query()
            ->where('status', 1)
            ->where('api', 1)
            ->with('category')
            ->whereKey((int) $id)
            ->first();

        if (! $service) {
            return response()->json(['message' => 'Data tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $this->formatService($service)]);
    }

    private function formatService(Service $service): array
    {
        $categoryName = $service->category?->name;

        return [
            'id' => (int) $service->id,
            'name' => $service->name !== null ? (string) $service->name : null,
            'category_name' => $categoryName !== null ? (string) $categoryName : null,
            'price' => (float) $service->price,
            'min' => (int) $service->min,
            'max' => (int) $service->max,
            'type' => $service->type !== null ? (string) $service->type : null,
            'is_refill' => (bool) $service->is_refill,
            'is_cancel' => (bool) $service->is_cancel,
            'description' => $service->description !== null ? (string) $service->description : null,
        ];
    }

    private function resolvePerPage(Request $request): int
    {
        $perPage = $request->input('per_page', 50);

        if (! is_numeric($perPage)) {
            return 50;
        }

        return max(1, min(100, (int) $perPage));
    }
}
