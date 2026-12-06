<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyAppKeyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $clientKey = trim((string) $request->header('X-Aura-Key', ''));
        $primary = (string) config('aura.app_key', '');
        $legacy = (string) config('aura.legacy_app_key', '');

        $validPrimary = $primary !== '' && $clientKey !== '' && hash_equals($primary, $clientKey);
        $validLegacy = $legacy !== '' && $clientKey !== '' && hash_equals($legacy, $clientKey);

        if (! $validPrimary && ! $validLegacy) {
            return response()->json([
                'status' => 'error',
                'message' => 'Acceso no autorizado: llave de aplicación inválida',
            ], 401, [], JSON_UNESCAPED_UNICODE);
        }

        return $next($request);
    }
}
