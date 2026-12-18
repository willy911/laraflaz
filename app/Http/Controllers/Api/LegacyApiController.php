<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrderList;
use App\Models\Service;
use App\Models\User;
use App\Support\LegacyCrypto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LegacyApiController extends Controller
{
    private ?string $authError = null;

    public function profile(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->respond(false, 'Permintaan salah');
        }

        if (! $request->filled('secret_key') || ! $request->filled('api_key')) {
            return $this->respond(false, 'Permintaan tidak sesuai');
        }

        $user = $this->authenticate($request);
        if (! $user) {
            return $this->respond(false, $this->authError ?? 'Secret key salah');
        }

        return $this->respond(true, [
            'username' => $user->username,
            'full_name' => $user->full_name,
            'balance' => $user->balance,
        ]);
    }

    public function services(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->respond(false, 'Permintaan salah');
        }

        if (! $request->filled('secret_key') || ! $request->filled('api_key')) {
            return $this->respond(false, 'Permintaan tidak sesuai');
        }

        $user = $this->authenticate($request);
        if (! $user) {
            return $this->respond(false, $this->authError ?? 'Secret key salah');
        }

        $services = Service::query()
            ->where('api', 1)
            ->where('status', 1)
            ->whereHas('category')
            ->with('category')
            ->orderBy('id', 'asc')
            ->get()
            ->map(function (Service $service) {
                return [
                    'id' => (string) $service->id,
                    'category' => (string) $service->category?->name,
                    'type' => (string) $service->type,
                    'name' => (string) $service->name,
                    'price' => (string) $service->price,
                    'min' => (string) $service->min,
                    'max' => (string) $service->max,
                    'description' => (string) $service->description,
                    'refill' => (string) $service->is_refill,
                    'status' => (string) $service->status,
                ];
            })
            ->values()
            ->all();

        return $this->respond(true, $services);
    }

    public function status(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->respond(false, 'Permintaan salah');
        }

        if (! $request->filled('secret_key') || ! $request->filled('api_key')
            || ! $request->filled('id') || ! is_numeric($request->input('id'))) {
            return $this->respond(false, 'Permintaan tidak sesuai');
        }

        $user = $this->authenticate($request);
        if (! $user) {
            return $this->respond(false, $this->authError ?? 'Secret key salah');
        }

        $order = OrderList::query()
            ->where('user_id', $user->id)
            ->where('id', $request->input('id'))
            ->first();

        if (! $order) {
            return $this->respond(false, 'Pesanan tidak ditemukan');
        }

        return $this->respond(true, [
            'status' => $order->status !== null ? (string) $order->status : null,
            'start_count' => $order->start_count !== null ? (string) $order->start_count : null,
            'remains' => $order->remains !== null ? (string) $order->remains : null,
        ]);
    }

    private function authenticate(Request $request): ?User
    {
        $this->authError = null;

        $userId = LegacyCrypto::decrypt((string) $request->input('secret_key'));
        if ($userId === null || $userId === '' || ! ctype_digit($userId)) {
            $this->authError = 'Secret key salah';

            return null;
        }

        $user = User::query()
            ->where('id', $userId)
            ->where('status', 1)
            ->first();

        if (! $user) {
            $this->authError = 'Secret key salah';

            return null;
        }

        $expectedApiKey = (string) $user->api_key;
        $providedApiKey = (string) $request->input('api_key');
        if ($expectedApiKey === '' || ! hash_equals($expectedApiKey, $providedApiKey)) {
            $this->authError = 'Api key salah';

            return null;
        }

        return $user;
    }

    private function respond(bool $status, mixed $data): JsonResponse
    {
        return response()->json([
            'status' => $status,
            'data' => $data,
        ]);
    }
}
