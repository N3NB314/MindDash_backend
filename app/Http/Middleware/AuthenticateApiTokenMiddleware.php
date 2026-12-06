<?php

namespace App\Http\Middleware;

use App\Models\Usuario;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiTokenMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $authHeader = trim((string) $request->header('Authorization', ''));

        if (! preg_match('/^Bearer\s+([a-fA-F0-9]{64})$/', $authHeader, $matches)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Token de sesión faltante o con formato inválido',
            ], 401, [], JSON_UNESCAPED_UNICODE);
        }

        $rawToken = $matches[1];
        $tokenHash = hash('sha256', $rawToken);

        $tokenRow = DB::table('tokens_api')
            ->where('token_hash', $tokenHash)
            ->where('expira_en', '>', now())
            ->first(['id', 'usuario_id']);

        if (! $tokenRow) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sesión expirada o token inválido',
            ], 401, [], JSON_UNESCAPED_UNICODE);
        }

        $usuario = Usuario::query()->find((int) $tokenRow->usuario_id);
        if (! $usuario) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cuenta no encontrada',
            ], 401, [], JSON_UNESCAPED_UNICODE);
        }

        if ($usuario->estado_cuenta !== 'activo') {
            return response()->json([
                'status' => 'error',
                'message' => 'Tu cuenta se encuentra suspendida o deshabilitada.',
            ], 403, [], JSON_UNESCAPED_UNICODE);
        }

        DB::table('tokens_api')
            ->where('id', $tokenRow->id)
            ->update(['ultimo_uso_en' => now()]);

        $request->attributes->set('auth_usuario', $usuario);
        $request->attributes->set('auth_usuario_id', (int) $usuario->id);
        $request->attributes->set('auth_token_hash', $tokenHash);

        return $next($request);
    }
}
