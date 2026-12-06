<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ContentModerationService;
use App\Services\SecurityAuditService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

class FriendsController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly ContentModerationService $moderation,
        private readonly SecurityAuditService $audit,
    ) {}

    public function listFriends(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');

        $amigos = DB::select("
            SELECT a.id AS solicitud_id, u.id AS usuario_id, u.usuario,
                   u.foto_perfil, u.nivel_escolar, u.grado, u.xp_total, u.racha_actual,
                   COALESCE(NULLIF(u.plan_actual, ''), 'gratis') AS plan_actual
            FROM amigos a
            INNER JOIN usuarios u
                    ON u.id = IF(a.emisor_id = ?, a.receptor_id, a.emisor_id)
            WHERE (a.emisor_id = ? OR a.receptor_id = ?)
              AND a.estado = 'aceptada'
              AND u.estado_cuenta = 'activo'
            ORDER BY u.xp_total DESC, u.usuario ASC
        ", [$usuarioId, $usuarioId, $usuarioId]);

        $recibidas = DB::table('amigos as a')
            ->join('usuarios as u', 'u.id', '=', 'a.emisor_id')
            ->where('a.receptor_id', $usuarioId)
            ->where('a.estado', 'pendiente')
            ->where('u.estado_cuenta', 'activo')
            ->orderByDesc('a.fecha_solicitud')
            ->get([
                'a.id as solicitud_id', 'u.id as usuario_id', 'u.usuario',
                'u.foto_perfil', 'u.nivel_escolar', 'u.grado',
                DB::raw("COALESCE(NULLIF(u.plan_actual, ''), 'gratis') AS plan_actual"),
                'a.fecha_solicitud',
            ]);

        $enviadas = DB::table('amigos as a')
            ->join('usuarios as u', 'u.id', '=', 'a.receptor_id')
            ->where('a.emisor_id', $usuarioId)
            ->where('a.estado', 'pendiente')
            ->where('u.estado_cuenta', 'activo')
            ->orderByDesc('a.fecha_solicitud')
            ->get([
                'a.id as solicitud_id', 'u.id as usuario_id', 'u.usuario',
                'u.foto_perfil', 'u.nivel_escolar', 'u.grado',
                DB::raw("COALESCE(NULLIF(u.plan_actual, ''), 'gratis') AS plan_actual"),
                'a.fecha_solicitud',
            ]);

        return $this->jsonSuccess([
            'amigos' => $amigos,
            'recibidas' => $recibidas,
            'enviadas' => $enviadas,
        ]);
    }

    public function searchUser(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $q = ltrim(trim((string) $request->query('q', '')), '@');
        if (strlen($q) < 2) {
            return $this->jsonError('Escribe al menos 2 caracteres para buscar', 422);
        }

        $like = '%' . addcslashes($q, '%_\\') . '%';
        $prefix = addcslashes($q, '%_\\') . '%';

        // Privacidad menores: buscar solo por @usuario y no exponer nombre real a desconocidos
        $resultados = DB::select("
            SELECT u.id AS usuario_id, u.usuario, u.foto_perfil,
                   u.nivel_escolar, u.grado, u.xp_total,
                   COALESCE(NULLIF(u.plan_actual, ''), 'gratis') AS plan_actual,
                   (SELECT a.estado FROM amigos a
                    WHERE (a.emisor_id = ? AND a.receptor_id = u.id)
                       OR (a.emisor_id = u.id AND a.receptor_id = ?)
                    LIMIT 1) AS estado_amistad
            FROM usuarios u
            WHERE u.id != ?
              AND u.estado_cuenta = 'activo'
              AND u.usuario LIKE ?
              AND NOT EXISTS (
                  SELECT 1 FROM amigos b
                  WHERE ((b.emisor_id = ? AND b.receptor_id = u.id)
                      OR (b.emisor_id = u.id AND b.receptor_id = ?))
                    AND b.estado = 'bloqueado'
              )
            ORDER BY
                CASE
                    WHEN u.usuario = ? THEN 0
                    WHEN u.usuario LIKE ? THEN 1
                    ELSE 2
                END,
                u.xp_total DESC
            LIMIT 25
        ", [$usuarioId, $usuarioId, $usuarioId, $like, $usuarioId, $usuarioId, $q, $prefix]);

        return $this->jsonSuccess([
            'resultados' => $resultados,
        ]);
    }

    public function sendRequest(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $receptorId = (int) $request->input('receptor_id', 0);

        if ($receptorId <= 0 || $receptorId === $usuarioId) {
            return $this->jsonError('Usuario destino inválido', 422);
        }

        $existe = DB::table('usuarios')
            ->where('id', $receptorId)
            ->where('estado_cuenta', 'activo')
            ->exists();

        if (! $existe) {
            return $this->jsonError('El usuario no existe', 404);
        }

        $rel = DB::table('amigos')
            ->where(function ($q) use ($usuarioId, $receptorId) {
                $q->where('emisor_id', $usuarioId)->where('receptor_id', $receptorId);
            })->orWhere(function ($q) use ($usuarioId, $receptorId) {
                $q->where('emisor_id', $receptorId)->where('receptor_id', $usuarioId);
            })
            ->first(['id', 'emisor_id', 'estado']);

        if ($rel) {
            if ($rel->estado === 'bloqueado') {
                return $this->jsonError('No es posible enviar solicitud a este usuario', 403);
            }
            if ($rel->estado === 'aceptada') {
                return $this->jsonError('Ya son amigos', 409);
            }
            if ($rel->estado === 'pendiente') {
                if ((int) $rel->emisor_id === $receptorId) {
                    DB::table('amigos')->where('id', $rel->id)->update([
                        'estado' => 'aceptada',
                        'fecha_respuesta' => now(),
                    ]);
                    return $this->jsonSuccess([
                        'message' => 'Solicitud mutua aceptada',
                        'estado' => 'aceptada',
                    ]);
                }
                return $this->jsonError('Ya enviaste una solicitud pendiente a este usuario', 409);
            }

            DB::table('amigos')->where('id', $rel->id)->update([
                'emisor_id' => $usuarioId,
                'receptor_id' => $receptorId,
                'estado' => 'pendiente',
                'fecha_solicitud' => now(),
                'fecha_respuesta' => null,
            ]);

            return $this->jsonSuccess(['message' => 'Solicitud enviada']);
        }

        DB::table('amigos')->insert([
            'emisor_id' => $usuarioId,
            'receptor_id' => $receptorId,
            'estado' => 'pendiente',
        ]);

        return $this->jsonSuccess(['message' => 'Solicitud de amistad enviada'], 201);
    }

    public function respondRequest(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $solicitudId = (int) $request->input('solicitud_id', 0);
        $accion = strtolower(trim((string) $request->input('accion', '')));

        if ($solicitudId <= 0 || ! in_array($accion, ['aceptar', 'rechazar'], true)) {
            return $this->jsonError('Parámetros inválidos', 422);
        }

        $nuevoEstado = ($accion === 'aceptar') ? 'aceptada' : 'rechazada';
        $updated = DB::table('amigos')
            ->where('id', $solicitudId)
            ->where('receptor_id', $usuarioId)
            ->where('estado', 'pendiente')
            ->update([
                'estado' => $nuevoEstado,
                'fecha_respuesta' => now(),
            ]);

        if ($updated === 0) {
            return $this->jsonError('Solicitud no encontrada o ya procesada', 404);
        }

        return $this->jsonSuccess([
            'estado' => $nuevoEstado,
            'message' => $nuevoEstado === 'aceptada' ? '¡Nuevo amigo agregado!' : 'Solicitud rechazada',
        ]);
    }

    public function removeFriend(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $amigoId = (int) $request->input('amigo_id', 0);

        if ($amigoId <= 0 || $amigoId === $usuarioId) {
            return $this->jsonError('Usuario inválido', 422);
        }

        DB::table('amigos')
            ->whereIn('estado', ['aceptada', 'pendiente'])
            ->where(function ($q) use ($usuarioId, $amigoId) {
                $q->where(function ($s) use ($usuarioId, $amigoId) {
                    $s->where('emisor_id', $usuarioId)->where('receptor_id', $amigoId);
                })->orWhere(function ($s) use ($usuarioId, $amigoId) {
                    $s->where('emisor_id', $amigoId)->where('receptor_id', $usuarioId);
                });
            })
            ->delete();

        return $this->jsonSuccess(['message' => 'Amistad eliminada']);
    }

    public function blockUser(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $objetivoId = (int) $request->input('usuario_id', 0);

        if ($objetivoId <= 0 || $objetivoId === $usuarioId) {
            return $this->jsonError('Usuario inválido', 422);
        }

        $relId = DB::table('amigos')
            ->where(function ($q) use ($usuarioId, $objetivoId) {
                $q->where('emisor_id', $usuarioId)->where('receptor_id', $objetivoId);
            })->orWhere(function ($q) use ($usuarioId, $objetivoId) {
                $q->where('emisor_id', $objetivoId)->where('receptor_id', $usuarioId);
            })
            ->value('id');

        if ($relId) {
            DB::table('amigos')->where('id', $relId)->update([
                'emisor_id' => $usuarioId,
                'receptor_id' => $objetivoId,
                'estado' => 'bloqueado',
                'fecha_respuesta' => now(),
            ]);
        } else {
            DB::table('amigos')->insert([
                'emisor_id' => $usuarioId,
                'receptor_id' => $objetivoId,
                'estado' => 'bloqueado',
            ]);
        }

        $this->audit->log('usuario_bloqueado', $usuarioId, ['objetivo_id' => $objetivoId], $request);

        return $this->jsonSuccess(['message' => 'Usuario bloqueado']);
    }

    public function reportUser(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $reportadoId = (int) $request->input('usuario_id', 0);
        $motivo = substr(trim((string) $request->input('motivo', '')), 0, 80);
        $detalle = substr(trim((string) $request->input('detalle', '')), 0, 500);

        if ($reportadoId <= 0 || $reportadoId === $usuarioId || $motivo === '') {
            return $this->jsonError('Faltan datos del reporte', 422);
        }

        $yaReportoHoy = DB::table('reportes_usuarios')
            ->where('reportador_id', $usuarioId)
            ->where('reportado_id', $reportadoId)
            ->where('creado_en', '>=', now()->subHours(24))
            ->exists();

        if ($yaReportoHoy) {
            return $this->jsonError('Ya enviaste un reporte reciente sobre este usuario.', 429);
        }

        if ($this->moderation->containsProhibitedLanguage($detalle)) {
            $detalle = '[Contenido moderado por el sistema]';
        }

        DB::table('reportes_usuarios')->insert([
            'reportador_id' => $usuarioId,
            'reportado_id' => $reportadoId,
            'motivo' => $motivo,
            'detalle' => $detalle !== '' ? $detalle : null,
            'estado' => 'pendiente',
        ]);

        $mapaUsuarios = DB::table('usuarios')
            ->whereIn('id', [$usuarioId, $reportadoId])
            ->pluck('usuario', 'id');

        $repTag = (string) ($mapaUsuarios[$usuarioId] ?? 'desconocido');
        $objTag = (string) ($mapaUsuarios[$reportadoId] ?? 'desconocido');

        try {
            $cuerpoCorreo = "Nuevo reporte de usuario en Aura:\n\n"
                . "Reportador: ID {$usuarioId} (@{$repTag})\n"
                . "Reportado: ID {$reportadoId} (@{$objTag})\n"
                . "Motivo: {$motivo}\n"
                . 'Detalle: ' . ($detalle !== '' ? $detalle : 'Sin detalles adicionales') . "\n";

            Mail::raw($cuerpoCorreo, function ($msg) use ($objTag, $repTag) {
                $msg->to((string) config('aura.alerts_email'))
                    ->subject("[Aura Reporte] @{$objTag} reportado por @{$repTag}");
            });
        } catch (Throwable) {
            // No bloquear la respuesta si SMTP falla
        }

        $this->audit->log('reporte_usuario', $usuarioId, ['reportado_id' => $reportadoId, 'motivo' => $motivo], $request);

        return $this->jsonSuccess([
            'message' => 'Reporte enviado. Nuestro equipo de moderación lo revisará en menos de 24 horas.',
        ]);
    }

    public function getFriendProfile(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $amigoId = (int) $request->query('amigo_id', 0);

        if ($amigoId <= 0) {
            return $this->jsonError('Falta amigo_id', 422);
        }

        $bloqueado = DB::table('amigos')
            ->where('estado', 'bloqueado')
            ->where(function ($q) use ($usuarioId, $amigoId) {
                $q->where(function ($s) use ($usuarioId, $amigoId) {
                    $s->where('emisor_id', $usuarioId)->where('receptor_id', $amigoId);
                })->orWhere(function ($s) use ($usuarioId, $amigoId) {
                    $s->where('emisor_id', $amigoId)->where('receptor_id', $usuarioId);
                });
            })
            ->exists();

        if ($bloqueado) {
            return $this->jsonError('Perfil no disponible', 403);
        }

        $perfil = DB::table('usuarios')
            ->where('id', $amigoId)
            ->where('estado_cuenta', 'activo')
            ->first([
                'id', 'usuario', 'foto_perfil', 'nivel_escolar', 'grado', 'xp_total', 'racha_actual',
                DB::raw("COALESCE(NULLIF(plan_actual, ''), 'gratis') AS plan_actual"),
            ]);

        if (! $perfil) {
            return $this->jsonError('Usuario no encontrado', 404);
        }

        $trofeos = DB::table('trofeos_temporada')
            ->where('usuario_id', $amigoId)
            ->orderByDesc('fecha_ganado')
            ->get(['temporada', 'mes_anio', 'juego', 'puesto']);

        $reconocimientos = DB::table('reconocimientos_aura')
            ->where('usuario_id', $amigoId)
            ->orderByDesc('fecha_obtencion')
            ->get([
                'nombre_curso', 'nivel_escolar', 'grado',
                DB::raw("DATE_FORMAT(fecha_obtencion, '%d/%m/%Y') AS fecha"),
            ]);

        $recordsJuegos = DB::table('puntuaciones_usuarios as p')
            ->join('juegos as j', 'j.id', '=', 'p.juego_id')
            ->where('p.usuario_id', $amigoId)
            ->orderByDesc('p.puntuacion_maxima')
            ->get(['j.nombre_juego', 'p.puntuacion_maxima', 'p.max_combo']);

        return $this->jsonSuccess([
            'perfil' => $perfil,
            'trofeos' => $trofeos,
            'reconocimientos' => $reconocimientos,
            'records_juegos' => $recordsJuegos,
        ]);
    }
}
