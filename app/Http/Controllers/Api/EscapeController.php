<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RankingCycleService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class EscapeController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly RankingCycleService $cycleService) {}

    public function getHub(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');

        $ranking = DB::table('escape_urbano_ranking as r')
            ->join('usuarios as u', 'u.id', '=', 'r.usuario_id')
            ->where('u.estado_cuenta', 'activo')
            ->whereNotExists(function ($q) use ($usuarioId) {
                $q->select(DB::raw(1))
                    ->from('amigos as b')
                    ->where('b.estado', 'bloqueado')
                    ->where(function ($sub) use ($usuarioId) {
                        $sub->where(function ($p) use ($usuarioId) {
                            $p->where('b.emisor_id', $usuarioId)->whereColumn('b.receptor_id', 'u.id');
                        })->orWhere(function ($p) use ($usuarioId) {
                            $p->whereColumn('b.emisor_id', 'u.id')->where('b.receptor_id', $usuarioId);
                        });
                    });
            })
            ->orderByDesc('r.mejor_puntaje')
            ->limit(10)
            ->get([
                'r.usuario_id',
                DB::raw("COALESCE(NULLIF(u.usuario, ''), 'Jugador') AS jugador"),
                DB::raw("COALESCE(NULLIF(u.usuario, ''), 'Jugador') AS usuario"),
                'u.foto_perfil',
                'r.mejor_puntaje',
                'r.mejor_distancia',
                'r.max_zona_alcanzada',
            ]);

        $misiones = DB::table('escape_urbano_misiones as m')
            ->leftJoin('escape_urbano_usuario_misiones as um', function ($join) use ($usuarioId) {
                $join->on('um.mision_id', '=', 'm.id')
                    ->where('um.usuario_id', '=', $usuarioId);
            })
            ->get([
                'm.id', 'm.titulo', 'm.descripcion', 'm.meta', 'm.recompensa_rubis',
                DB::raw('COALESCE(um.progreso_actual, 0) AS progreso'),
                DB::raw('COALESCE(um.completada, 0) AS completada'),
                DB::raw('COALESCE(um.reclamada, 0) AS reclamada'),
            ]);

        $rubies = (int) (DB::table('usuarios')->where('id', $usuarioId)->value('rubies') ?? 0);

        return $this->jsonOk([
            'rubis' => $rubies,
            'rubies' => $rubies,
            'ranking' => $ranking,
            'misiones' => $misiones,
        ]);
    }

    public function syncProgress(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $puntaje = max(0, min(10000000, (int) $request->input('puntaje', 0)));
        $distancia = max(0, min(1000000, (int) $request->input('distancia', 0)));
        $zona = max(1, min(100, (int) $request->input('zona', 1)));
        $preguntas = max(0, min(1000, (int) $request->input('preguntas_acertadas', 0)));
        $rampas = max(0, min(1000, (int) $request->input('rampas_saltadas', 0)));
        $poderes = max(0, min(1000, (int) $request->input('poderes_usados', 0)));
        $maxCombo = max(1, min(1000, (int) $request->input('max_combo', 1)));

        try {
            DB::transaction(function () use ($usuarioId, $puntaje, $distancia, $zona, $preguntas, $rampas, $poderes, $maxCombo) {
                DB::statement("
                    INSERT INTO escape_urbano_ranking
                        (usuario_id, mejor_puntaje, mejor_distancia, max_zona_alcanzada, preguntas_acertadas_total, partidas_jugadas)
                    VALUES (?, ?, ?, ?, ?, 1)
                    ON DUPLICATE KEY UPDATE
                        mejor_puntaje = GREATEST(mejor_puntaje, VALUES(mejor_puntaje)),
                        mejor_distancia = GREATEST(mejor_distancia, VALUES(mejor_distancia)),
                        max_zona_alcanzada = GREATEST(max_zona_alcanzada, VALUES(max_zona_alcanzada)),
                        preguntas_acertadas_total = preguntas_acertadas_total + VALUES(preguntas_acertadas_total),
                        partidas_jugadas = partidas_jugadas + 1
                ", [$usuarioId, $puntaje, $distancia, $zona, $preguntas]);

                $misiones = DB::table('escape_urbano_misiones')->get(['id', 'tipo_objetivo', 'meta']);
                foreach ($misiones as $m) {
                    $mId = (int) $m->id;
                    $meta = (int) $m->meta;
                    $inc = match ($m->tipo_objetivo) {
                        'distancia' => $distancia,
                        'preguntas' => $preguntas,
                        'rampas' => $rampas,
                        'poderes' => $poderes,
                        'zonas' => $zona,
                        default => 0,
                    };

                    if ($m->tipo_objetivo === 'zonas') {
                        DB::statement("
                            INSERT INTO escape_urbano_usuario_misiones (usuario_id, mision_id, progreso_actual, completada)
                            VALUES (?, ?, ?, IF(? >= ?, 1, 0))
                            ON DUPLICATE KEY UPDATE
                                progreso_actual = GREATEST(progreso_actual, VALUES(progreso_actual)),
                                completada = IF(GREATEST(progreso_actual, VALUES(progreso_actual)) >= ?, 1, 0)
                        ", [$usuarioId, $mId, $inc, $inc, $meta, $meta]);
                    } elseif ($inc > 0) {
                        DB::statement("
                            INSERT INTO escape_urbano_usuario_misiones (usuario_id, mision_id, progreso_actual, completada)
                            VALUES (?, ?, LEAST(?, ?), IF(? >= ?, 1, 0))
                            ON DUPLICATE KEY UPDATE
                                progreso_actual = LEAST(?, progreso_actual + VALUES(progreso_actual)),
                                completada = IF(progreso_actual + VALUES(progreso_actual) >= ?, 1, 0)
                        ", [$usuarioId, $mId, $meta, $inc, $inc, $meta, $meta, $meta]);
                    }
                }

                if ($puntaje > 0) {
                    $juegoId = (int) (DB::table('juegos')->where('slug', 'escape_urbano')->value('id') ?? 2);
                    foreach (['semanal', 'mensual'] as $tipo) {
                        $cid = $this->cycleService->obtenerOCrearCicloActual($juegoId, $tipo);
                        DB::statement("
                            INSERT INTO ranking_ciclo_puntajes (ciclo_id, usuario_id, puntaje, max_combo)
                            VALUES (?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE
                                max_combo = IF(VALUES(puntaje) > puntaje, VALUES(max_combo), max_combo),
                                puntaje = GREATEST(puntaje, VALUES(puntaje))
                        ", [$cid, $usuarioId, $puntaje, $maxCombo]);
                    }
                }
            });

            return $this->jsonOk(['message' => 'Progreso sincronizado']);
        } catch (Throwable) {
            return $this->jsonError('Error al sincronizar Escape Urbano', 500);
        }
    }

    public function handleAction(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $accion = trim((string) $request->input('accion', ''));

        if ($accion === 'revivir') {
            $costo = 50;
            try {
                $nuevo = DB::transaction(function () use ($usuarioId, $costo) {
                    $actual = (int) (DB::table('usuarios')->where('id', $usuarioId)->lockForUpdate()->value('rubies') ?? 0);
                    if ($actual < $costo) {
                        throw new \RuntimeException('LOW_BALANCE');
                    }
                    $nuevo = $actual - $costo;
                    DB::table('usuarios')->where('id', $usuarioId)->update(['rubies' => $nuevo]);
                    return $nuevo;
                });

                return $this->jsonOk([
                    'rubis_restantes' => $nuevo,
                    'rubies_restantes' => $nuevo,
                ]);
            } catch (\RuntimeException) {
                return $this->jsonError('No tienes suficientes rubíes (50 requeridos)', 400);
            } catch (Throwable) {
                return $this->jsonError('Error al procesar revivir', 500);
            }
        }

        if ($accion === 'reclamar_mision') {
            $misionId = (int) $request->input('mision_id', 0);
            if ($misionId <= 0) {
                return $this->jsonError('ID de misión inválido', 422);
            }

            try {
                $premio = DB::transaction(function () use ($usuarioId, $misionId) {
                    $info = DB::table('escape_urbano_misiones as m')
                        ->join('escape_urbano_usuario_misiones as um', 'um.mision_id', '=', 'm.id')
                        ->where('um.usuario_id', $usuarioId)
                        ->where('m.id', $misionId)
                        ->lockForUpdate()
                        ->first(['m.recompensa_rubis', 'um.completada', 'um.reclamada']);

                    if (! $info || (int) $info->completada === 0 || (int) $info->reclamada === 1) {
                        throw new \RuntimeException('UNAVAILABLE');
                    }

                    $premio = (int) $info->recompensa_rubis;
                    DB::table('escape_urbano_usuario_misiones')
                        ->where('usuario_id', $usuarioId)
                        ->where('mision_id', $misionId)
                        ->update(['reclamada' => 1]);

                    DB::table('usuarios')->where('id', $usuarioId)->increment('rubies', $premio);
                    return $premio;
                });

                return $this->jsonOk(['premio' => $premio]);
            } catch (\RuntimeException) {
                return $this->jsonError('Misión no disponible para reclamar', 400);
            } catch (Throwable) {
                return $this->jsonError('Error al reclamar misión', 500);
            }
        }

        return $this->jsonError('Acción no reconocida', 422);
    }
}
