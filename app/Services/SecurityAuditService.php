<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class SecurityAuditService
{
    public function log(string $evento, ?int $usuarioId = null, array $detalle = [], ?Request $request = null): void
    {
        try {
            $req = $request ?? request();
            DB::table('auditoria_seguridad')->insert([
                'usuario_id' => $usuarioId,
                'evento' => substr($evento, 0, 60),
                'ip' => substr((string) $req->ip(), 0, 45),
                'user_agent' => substr((string) $req->userAgent(), 0, 255),
                'detalle' => json_encode($detalle, JSON_UNESCAPED_UNICODE),
                'creado_en' => now(),
            ]);
        } catch (Throwable) {
            // No interrumpir flujo principal si la tabla de auditoría no existe aún
        }
    }
}
