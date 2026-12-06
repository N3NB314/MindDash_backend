<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class ChallengesController extends Controller
{
    use ApiResponse;

    public function getRanking(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $tipo = strtolower(trim((string) $request->query('tipo', 'semanal')));

        $query = DB::table('ranking_desafios_mat as r')
            ->leftJoin('usuarios as u', 'u.id', '=', 'r.id_usuario')
            ->where('u.estado_cuenta', 'activo')
            ->whereNotExists(function ($q) use ($usuarioId) {
                $q->select(DB::raw(1))
                    ->from('amigos as b')
                    ->where('b.estado', 'bloqueado')
                    ->where(function ($sub) use ($usuarioId) {
                        $sub->where(function ($p) use ($usuarioId) {
                            $p->where('b.emisor_id', $usuarioId)->whereColumn('b.receptor_id', 'r.id_usuario');
                        })->orWhere(function ($p) use ($usuarioId) {
                            $p->whereColumn('b.emisor_id', 'r.id_usuario')->where('b.receptor_id', $usuarioId);
                        });
                    });
            });

        if ($tipo === 'semanal') {
            $query->where('r.actualizado_en', '>=', now()->subDays(7));
        } elseif ($tipo === 'mensual') {
            $query->where('r.actualizado_en', '>=', now()->subDays(30));
        }

        $rows = $query
            ->orderByDesc('r.desafios_resueltos')
            ->orderByDesc('r.puntaje_total')
            ->orderByRaw('CASE WHEN r.tiempo_total_seg > 0 THEN r.tiempo_total_seg ELSE 999999999 END ASC')
            ->limit(100)
            ->get([
                'r.id_usuario as usuario_id',
                DB::raw("COALESCE(NULLIF(u.usuario, ''), 'Estudiante') AS usuario"),
                'u.foto_perfil',
                'r.desafios_resueltos',
                'r.puntaje_total',
                'r.tiempo_total_seg',
            ]);

        // Privacidad menores: no exponer nombre real en rankings públicos
        $ranking = [];
        foreach ($rows as $idx => $f) {
            $ranking[] = [
                'puesto' => $idx + 1,
                'usuario_id' => (int) $f->usuario_id,
                'usuario' => $f->usuario,
                'foto_perfil' => $f->foto_perfil,
                'desafios_resueltos' => (int) $f->desafios_resueltos,
                'puntaje_total' => (int) $f->puntaje_total,
                'tiempo_total_seg' => (int) $f->tiempo_total_seg,
            ];
        }

        return $this->jsonSuccess([
            'tipo' => $tipo,
            'ranking' => $ranking,
        ]);
    }

    public function saveStats(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $challengeId = substr(trim((string) $request->input('challenge_id', '')), 0, 120);
        $cursoId = substr(trim((string) $request->input('curso_id', '')), 0, 120);
        $dificultad = substr(trim((string) $request->input('dificultad', 'Fácil')), 0, 20);
        $completado = ! empty($request->input('completado')) ? 1 : 0;
        $puntuacion = max(0, min(1000000, (int) $request->input('puntuacion', 0)));
        $tiempoSeg = max(0, min(86400, (int) $request->input('tiempo_seg', 0)));

        if ($challengeId === '' || $cursoId === '') {
            return $this->jsonError('Faltan parámetros obligatorios del desafío', 422);
        }

        // Recompensa calculada 100% en servidor según dificultad
        $rewardsMap = config('aura.challenge_rewards', []);
        $recompensaServidor = (int) ($rewardsMap[mb_strtolower($dificultad)] ?? 10);

        try {
            $res = DB::transaction(function () use (
                $usuarioId, $challengeId, $cursoId, $dificultad, $completado, $puntuacion, $tiempoSeg, $recompensaServidor
            ) {
                $prev = DB::table('usuario_desafios_mat')
                    ->where('id_usuario', $usuarioId)
                    ->where('challenge_id', $challengeId)
                    ->lockForUpdate()
                    ->first(['completado', 'mejor_puntuacion', 'mejor_tiempo_seg', 'intentos']);

                $primeraVezCompletado = false;

                if (! $prev) {
                    $primeraVezCompletado = ($completado === 1);
                    DB::table('usuario_desafios_mat')->insert([
                        'id_usuario' => $usuarioId,
                        'challenge_id' => $challengeId,
                        'curso_id' => $cursoId,
                        'dificultad' => $dificultad,
                        'completado' => $completado,
                        'mejor_puntuacion' => $puntuacion,
                        'mejor_tiempo_seg' => $tiempoSeg,
                        'intentos' => 1,
                    ]);
                } else {
                    $prevComp = (int) $prev->completado;
                    $nuevoCompletado = ($prevComp === 1 || $completado === 1) ? 1 : 0;
                    $primeraVezCompletado = ($prevComp === 0 && $completado === 1);
                    $nuevoPuntaje = max((int) $prev->mejor_puntuacion, $puntuacion);
                    $prevTiempo = (int) $prev->mejor_tiempo_seg;
                    $nuevoTiempo = ($completado === 1 && $tiempoSeg > 0)
                        ? ($prevTiempo > 0 ? min($prevTiempo, $tiempoSeg) : $tiempoSeg)
                        : ($prevTiempo > 0 ? $prevTiempo : $tiempoSeg);

                    DB::table('usuario_desafios_mat')
                        ->where('id_usuario', $usuarioId)
                        ->where('challenge_id', $challengeId)
                        ->update([
                            'curso_id' => $cursoId,
                            'dificultad' => $dificultad,
                            'completado' => $nuevoCompletado,
                            'mejor_puntuacion' => $nuevoPuntaje,
                            'mejor_tiempo_seg' => $nuevoTiempo,
                            'intentos' => (int) $prev->intentos + 1,
                        ]);
                }

                $resumen = DB::table('usuario_desafios_mat')
                    ->where('id_usuario', $usuarioId)
                    ->selectRaw('COALESCE(SUM(completado), 0) AS desafios_resueltos')
                    ->selectRaw('COALESCE(SUM(mejor_puntuacion), 0) AS puntaje_total')
                    ->selectRaw('COALESCE(SUM(CASE WHEN completado = 1 THEN mejor_tiempo_seg ELSE 0 END), 0) AS tiempo_total_seg')
                    ->first();

                $resueltos = (int) $resumen->desafios_resueltos;
                $puntajeTotal = (int) $resumen->puntaje_total;
                $tiempoTotal = (int) $resumen->tiempo_total_seg;

                DB::statement("
                    INSERT INTO ranking_desafios_mat (id_usuario, desafios_resueltos, puntaje_total, tiempo_total_seg)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        desafios_resueltos = VALUES(desafios_resueltos),
                        puntaje_total = VALUES(puntaje_total),
                        tiempo_total_seg = VALUES(tiempo_total_seg)
                ", [$usuarioId, $resueltos, $puntajeTotal, $tiempoTotal]);

                $rubiesOtorgados = 0;
                if ($primeraVezCompletado) {
                    $rubiesOtorgados = $recompensaServidor;
                    DB::table('usuarios')->where('id', $usuarioId)->update([
                        'rubies' => DB::raw('rubies + ' . $rubiesOtorgados),
                        'xp_total' => DB::raw('xp_total + 30'),
                    ]);
                }

                return [
                    'rubies_otorgados' => $rubiesOtorgados,
                    'resumen' => [
                        'desafios_resueltos' => $resueltos,
                        'puntaje_total' => $puntajeTotal,
                        'tiempo_total_seg' => $tiempoTotal,
                    ],
                ];
            });

            return $this->jsonSuccess($res);
        } catch (Throwable) {
            return $this->jsonError('Error al guardar estadísticas del desafío', 500);
        }
    }
}
