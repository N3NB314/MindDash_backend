<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RankingCycleService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class RankingController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly RankingCycleService $cycleService) {}

    public function getRanking(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $juegoSlug = trim((string) $request->query('juego', 'caida_logica'));
        $tipo = ($request->query('tipo', 'semanal') === 'mensual') ? 'mensual' : 'semanal';

        $juego = $this->resolveJuego($juegoSlug);
        if (! $juego) {
            return $this->jsonError('Juego no registrado o inactivo', 404);
        }

        $juegoId = (int) $juego->id;
        $this->cycleService->liquidarCiclosVencidos($juegoId, $juego->nombre_juego, $tipo);
        $cicloId = $this->cycleService->obtenerOCrearCicloActual($juegoId, $tipo);

        $rows = DB::table('ranking_ciclo_puntajes as rp')
            ->join('usuarios as u', 'u.id', '=', 'rp.usuario_id')
            ->leftJoin('puntuaciones_usuarios as pu', function ($join) use ($juegoId) {
                $join->on('pu.usuario_id', '=', 'rp.usuario_id')
                    ->where('pu.juego_id', '=', $juegoId);
            })
            ->where('rp.ciclo_id', $cicloId)
            ->where('rp.puntaje', '>', 0)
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
            ->orderByDesc('rp.puntaje')
            ->orderByDesc('rp.max_combo')
            ->orderBy('rp.actualizado_en')
            ->limit(50)
            ->get([
                'u.id as usuario_id',
                DB::raw("COALESCE(NULLIF(u.usuario, ''), 'Jugador') AS usuario"),
                'u.foto_perfil',
                DB::raw("COALESCE(NULLIF(u.plan_actual, ''), 'gratis') AS plan_actual"),
                'rp.puntaje as puntaje_max',
                'rp.max_combo',
                DB::raw('COALESCE(pu.lineas_totales, 0) AS lineas_totales'),
                DB::raw('COALESCE(pu.retos_totales, 0) AS retos_totales'),
            ]);

        $ranking = [];
        foreach ($rows as $idx => $row) {
            $ranking[] = [
                'puesto' => $idx + 1,
                'usuario_id' => (int) $row->usuario_id,
                'usuario' => (string) ($row->usuario ?? 'Jugador'),
                'foto_perfil' => (string) ($row->foto_perfil ?? ''),
                'plan_actual' => strtolower((string) ($row->plan_actual ?? 'gratis')),
                'puntaje_max' => (int) ($row->puntaje_max ?? 0),
                'max_combo' => (int) ($row->max_combo ?? 1),
                'lineas_totales' => (int) ($row->lineas_totales ?? 0),
                'retos_totales' => (int) ($row->retos_totales ?? 0),
            ];
        }

        return $this->jsonSuccess([
            'juego' => (string) $juego->slug,
            'tipo' => $tipo,
            'ciclo_clave' => $this->cycleService->claveCicloActual($tipo),
            'ranking' => $ranking,
        ]);
    }

    public function saveScore(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $juegoSlug = trim((string) $request->input('juego', ''));

        if ($juegoSlug === '') {
            return $this->jsonError('Falta el identificador del juego', 422);
        }

        $juego = $this->resolveJuego($juegoSlug);
        if (! $juego) {
            return $this->jsonError('Juego no registrado o inactivo', 404);
        }

        $juegoId = (int) $juego->id;
        $puntaje = max(0, min(10000000, (int) $request->input('puntaje', 0)));
        $maxCombo = max(1, min(1000, (int) $request->input('max_combo', 1)));
        $lineas = max(0, min(1000000, (int) ($request->input('lineas_limpiadas') ?? $request->input('distancia') ?? 0)));
        $retos = max(0, min(10000, (int) ($request->input('retos_matematicos') ?? $request->input('retos') ?? $request->input('preguntas_acertadas') ?? 0)));

        $this->cycleService->liquidarCiclosVencidos($juegoId, $juego->nombre_juego, 'semanal');
        $this->cycleService->liquidarCiclosVencidos($juegoId, $juego->nombre_juego, 'mensual');

        $cicloSemId = $this->cycleService->obtenerOCrearCicloActual($juegoId, 'semanal');
        $cicloMesId = $this->cycleService->obtenerOCrearCicloActual($juegoId, 'mensual');

        try {
            DB::transaction(function () use ($usuarioId, $juego, $juegoId, $puntaje, $maxCombo, $lineas, $retos, $cicloSemId, $cicloMesId) {
                $existeId = DB::table('puntuaciones_usuarios')
                    ->where('usuario_id', $usuarioId)
                    ->where('juego_id', $juegoId)
                    ->value('id');

                if ($existeId) {
                    DB::statement("
                        UPDATE puntuaciones_usuarios
                        SET juego = ?,
                            puntuacion_maxima = GREATEST(puntuacion_maxima, ?),
                            max_combo = IF(? > puntuacion_maxima, ?, GREATEST(max_combo, ?)),
                            lineas_totales = lineas_totales + ?,
                            retos_totales = retos_totales + ?,
                            ultima_partida = NOW()
                        WHERE id = ?
                    ", [$juego->slug, $puntaje, $puntaje, $maxCombo, $maxCombo, $lineas, $retos, $existeId]);
                } else {
                    DB::table('puntuaciones_usuarios')->insert([
                        'usuario_id' => $usuarioId,
                        'juego' => $juego->slug,
                        'juego_id' => $juegoId,
                        'puntuacion_maxima' => $puntaje,
                        'max_combo' => $maxCombo,
                        'lineas_totales' => $lineas,
                        'retos_totales' => $retos,
                        'ultima_partida' => now(),
                    ]);
                }

                if ($puntaje > 0) {
                    $sqlCiclo = "
                        INSERT INTO ranking_ciclo_puntajes (ciclo_id, usuario_id, puntaje, max_combo)
                        VALUES (?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE
                            max_combo = IF(VALUES(puntaje) > puntaje, VALUES(max_combo), max_combo),
                            puntaje = GREATEST(puntaje, VALUES(puntaje))
                    ";
                    DB::statement($sqlCiclo, [$cicloSemId, $usuarioId, $puntaje, $maxCombo]);
                    DB::statement($sqlCiclo, [$cicloMesId, $usuarioId, $puntaje, $maxCombo]);
                }
            });

            return $this->jsonSuccess([
                'message' => 'Estadísticas y rankings actualizados',
            ]);
        } catch (Throwable) {
            return $this->jsonError('Error al guardar puntaje', 500);
        }
    }

    private function resolveJuego(string $slug): ?object
    {
        return DB::table('juegos')
            ->where('slug', $slug)
            ->where('activo', 1)
            ->first(['id', 'slug', 'nombre_juego']);
    }
}
