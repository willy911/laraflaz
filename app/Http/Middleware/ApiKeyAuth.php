<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApiKeyAuth
{
    /**
     * Autentikasi REST API v1 lewat api_key user (status = 1):
     * header `Authorization: Bearer {api_key}` ATAU `X-Api-Key: {api_key}`.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $candidates = [];

        $bearerToken = $request->bearerToken();
        if (is_string($bearerToken) && trim($bearerToken) !== '') {
            $candidates[] = trim($bearerToken);
        }

        $apiKeyHeader = $request->header('X-Api-Key');
        if (is_string($apiKeyHeader) && trim($apiKeyHeader) !== '') {
            $candidates[] = trim($apiKeyHeader);
        }

        foreach ($candidates as $apiKey) {
            $user = User::query()
                ->where('api_key', $apiKey)
                ->where('status', 1)
                ->first();

            if ($user && hash_equals((string) $user->api_key, $apiKey)) {
                $request->setUserResolver(fn () => $user);

                return $next($request);
            }
        }

        return $this->unauthenticated();
    }

    private function unauthenticated(): JsonResponse
    {
        return response()->json(['message' => 'Unauthenticated.'], 401);
    }
}
