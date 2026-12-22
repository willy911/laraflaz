<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyManiStatusAccess
{
    /**
     * Proteksi /mani/status: izinkan admin yang login (guard admin) ATAU
     * pemanggil dengan token internal (header X-Mani-Token atau input token).
     * Token config kosong/whitespace => fail-closed (tidak ada yang lolos
     * lewat jalur token). Token tidak pernah di-log.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isAdmin()) {
            return $next($request);
        }

        if ($this->hasValidToken($request)) {
            return $next($request);
        }

        return $this->denied();
    }

    private function isAdmin(): bool
    {
        try {
            return auth('admin')->check() === true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function hasValidToken(Request $request): bool
    {
        $configured = config('services.mani_status.token');

        if (! is_string($configured) || trim($configured) === '') {
            return false;
        }

        $configured = trim($configured);

        $candidates = [];

        $headerToken = $request->header('X-Mani-Token');
        if (is_string($headerToken) && trim($headerToken) !== '') {
            $candidates[] = trim($headerToken);
        }

        $inputToken = $request->input('token');
        if (is_string($inputToken) && trim($inputToken) !== '') {
            $candidates[] = trim($inputToken);
        }

        foreach ($candidates as $candidate) {
            if (hash_equals($configured, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function denied(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Akses ditolak.',
        ], 403);
    }
}
