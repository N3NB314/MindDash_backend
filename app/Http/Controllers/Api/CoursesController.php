<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class CoursesController extends Controller
{
    use ApiResponse;

    public function getCourses(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $nivelParam = strtolower(trim((string) $request->query('nivel_escolar', '')));
        $nivelDb = strtolower(trim((string) (DB::table('usuarios')->where('id', $usuarioId)->value('nivel_escolar') ?? '')));

        $nivelUsuario = in_array($nivelParam, ['secundaria', 'preparatoria'], true) ? $nivelParam : $nivelDb;

        if (! in_array($nivelUsuario, ['secundaria', 'preparatoria'], true)) {
            return response()->json([
                'status' => 'needs_level',
                'message' => 'El usuario aún no ha seleccionado su nivel académico',
                'data' => [],
            ], 200, [], JSON_UNESCAPED_UNICODE);
        }

        $cursos = DB::select("
            SELECT c.id, c.nombre_curso, c.descripcion, c.categoria, c.nivel_escolar,
                   c.grado, c.recompensa_rubies, c.icono, c.color_hex,
                   IF(c.nivel_escolar = ?, 0, 1) AS es_cruzado,
                   IF(c.nivel_escolar = ?, c.costo_rubies, c.costo_cruzado_rubies) AS costo_efectivo,
                   COALESCE(p.porcentaje_avance, 0.00) AS porcentaje_avance,
                   p.ultima_leccion_id,
                   COALESCE(
                       p.estado,
                       IF(IF(c.nivel_escolar = ?, c.costo_rubies, c.costo_cruzado_rubies) = 0, 'en_curso', 'bloqueado')
                   ) AS estado,
                   (SELECT COUNT(*) FROM curso_lecciones cl WHERE cl.curso_id = c.id) AS total_lecciones,
                   (SELECT COUNT(*)
                    FROM progreso_lecciones pl
                    INNER JOIN curso_lecciones cl2 ON cl2.id = pl.leccion_id
                    WHERE pl.usuario_id = ? AND cl2.curso_id = c.id AND pl.completada = 1) AS lecciones_completadas
            FROM cursos c
            LEFT JOIN progreso_cursos p ON p.curso_id = c.id AND p.usuario_id = ?
            WHERE c.disponible = 1
            ORDER BY es_cruzado ASC, c.id ASC
        ", [$nivelUsuario, $nivelUsuario, $nivelUsuario, $usuarioId, $usuarioId]);

        return $this->jsonSuccess([
            'nivel_usuario' => $nivelUsuario,
            'data' => $cursos,
        ]);
    }

    public function getCourseDetail(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $cursoId = (int) $request->query('curso_id', 0);

        if ($cursoId <= 0) {
            return $this->jsonError('Falta curso_id', 422);
        }

        $lecciones = DB::table('curso_lecciones')
            ->where('curso_id', $cursoId)
            ->orderBy('nivel')
            ->orderBy('orden_nivel')
            ->orderBy('id')
            ->get(['id', 'curso_id', 'nivel', 'orden_nivel', 'titulo', 'tipo', 'resumen_leccion', 'recompensa_rubies'])
            ->map(fn($r) => (array) $r)
            ->all();

        $completadasIds = DB::table('progreso_lecciones as pl')
            ->join('curso_lecciones as cl', 'cl.id', '=', 'pl.leccion_id')
            ->where('pl.usuario_id', $usuarioId)
            ->where('cl.curso_id', $cursoId)
            ->where('pl.completada', 1)
            ->pluck('pl.leccion_id')
            ->all();

        $completadasMap = array_flip(array_map('strval', $completadasIds));

        $preguntasRaw = DB::table('curso_preguntas as p')
            ->join('curso_lecciones as l', 'l.id', '=', 'p.leccion_id')
            ->where('l.curso_id', $cursoId)
            ->orderBy('p.leccion_id')
            ->orderBy('p.orden')
            ->orderBy('p.id')
            ->get([
                'p.id', 'p.leccion_id', 'p.orden', 'p.enunciado',
                'p.opcion_a', 'p.opcion_b', 'p.opcion_c', 'p.opcion_d', 'p.respuesta_correcta',
            ]);

        $explicaciones = DB::table('ia_explicaciones as e')
            ->join('curso_preguntas as p', 'p.id', '=', 'e.pregunta_id')
            ->join('curso_lecciones as l', 'l.id', '=', 'p.leccion_id')
            ->where('l.curso_id', $cursoId)
            ->get(['e.pregunta_id', 'e.estilo', 'e.explicacion']);

        $mapaIa = [];
        foreach ($explicaciones as $exp) {
            $mapaIa[(string) $exp->pregunta_id][$exp->estilo][] = $exp->explicacion;
        }

        $mapaPreguntas = [];
        foreach ($preguntasRaw as $pObj) {
            $p = (array) $pObj;
            $pid = (string) $p['id'];
            $lid = (string) $p['leccion_id'];
            $p['explicaciones_ia'] = $mapaIa[$pid] ?? [
                'pista_rapida' => [],
                'peras_y_manzanas' => [],
                'paso_a_paso' => [],
            ];
            $mapaPreguntas[$lid][] = $p;
        }

        foreach ($lecciones as &$lec) {
            $lid = (string) $lec['id'];
            $lec['completada'] = isset($completadasMap[$lid]);
            $lec['preguntas'] = $mapaPreguntas[$lid] ?? [];
        }

        return $this->jsonSuccess([
            'lecciones' => $lecciones,
        ]);
    }

    public function handleAction(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $accion = trim((string) $request->input('accion', ''));
        $cursoId = (int) $request->input('curso_id', 0);

        if ($cursoId <= 0) {
            return $this->jsonError('Datos incompletos', 422);
        }

        if ($accion === 'desbloquear') {
            try {
                $nuevoSaldo = DB::transaction(function () use ($usuarioId, $cursoId) {
                    $u = DB::table('usuarios')->where('id', $usuarioId)->lockForUpdate()->first(['rubies', 'nivel_escolar']);
                    $c = DB::table('cursos')->where('id', $cursoId)->first(['costo_rubies', 'costo_cruzado_rubies', 'nivel_escolar']);

                    if (! $u || ! $c) {
                        throw new \RuntimeException('NOT_FOUND');
                    }

                    $nivelU = strtolower(trim((string) ($u->nivel_escolar ?? '')));
                    $nivelC = strtolower(trim((string) ($c->nivel_escolar ?? '')));
                    $esCruzado = ($nivelU !== '' && $nivelU !== $nivelC);
                    $costo = $esCruzado ? (int) $c->costo_cruzado_rubies : (int) $c->costo_rubies;
                    $saldo = (int) $u->rubies;

                    if ($saldo < $costo) {
                        throw new \RuntimeException('LOW_BALANCE:' . $costo);
                    }

                    $nuevoSaldo = $saldo - $costo;
                    DB::table('usuarios')->where('id', $usuarioId)->update(['rubies' => $nuevoSaldo]);

                    DB::statement("
                        INSERT INTO progreso_cursos (usuario_id, curso_id, porcentaje_avance, estado)
                        VALUES (?, ?, 0.00, 'en_curso')
                        ON DUPLICATE KEY UPDATE estado = IF(estado = 'completado', 'completado', 'en_curso')
                    ", [$usuarioId, $cursoId]);

                    return $nuevoSaldo;
                });

                return $this->jsonSuccess(['rubies_restantes' => $nuevoSaldo]);
            } catch (\RuntimeException $e) {
                if ($e->getMessage() === 'NOT_FOUND') {
                    return $this->jsonError('Usuario o curso no encontrado', 404);
                }
                if (str_starts_with($e->getMessage(), 'LOW_BALANCE:')) {
                    $costo = substr($e->getMessage(), 12);
                    return $this->jsonError("Necesitas {$costo} rubíes para tener acceso a este curso", 400);
                }
                return $this->jsonError('Error al desbloquear curso', 500);
            } catch (Throwable) {
                return $this->jsonError('Error al desbloquear curso', 500);
            }
        }

        if ($accion === 'completar_leccion') {
            $leccionId = (int) $request->input('leccion_id', 0);
            if ($leccionId <= 0) {
                return $this->jsonError('Falta leccion_id', 422);
            }

            try {
                $res = DB::transaction(function () use ($usuarioId, $cursoId, $leccionId) {
                    $leccionValida = DB::table('curso_lecciones')
                        ->where('id', $leccionId)
                        ->where('curso_id', $cursoId)
                        ->first(['recompensa_rubies']);

                    if (! $leccionValida) {
                        throw new \RuntimeException('LESSON_NOT_FOUND');
                    }

                    $yaCompletada = DB::table('progreso_lecciones')
                        ->where('usuario_id', $usuarioId)
                        ->where('leccion_id', $leccionId)
                        ->exists();

                    $rubiesGanados = 0;
                    $xpGanado = 0;

                    if (! $yaCompletada) {
                        DB::table('progreso_lecciones')->insert([
                            'usuario_id' => $usuarioId,
                            'leccion_id' => $leccionId,
                            'completada' => 1,
                        ]);
                        $rubiesGanados += (int) $leccionValida->recompensa_rubies;
                        $xpGanado += 25;
                    }

                    $totalLecciones = max(1, (int) DB::table('curso_lecciones')->where('curso_id', $cursoId)->count());
                    $completadas = (int) DB::table('progreso_lecciones as pl')
                        ->join('curso_lecciones as cl', 'cl.id', '=', 'pl.leccion_id')
                        ->where('pl.usuario_id', $usuarioId)
                        ->where('cl.curso_id', $cursoId)
                        ->where('pl.completada', 1)
                        ->count();

                    $porcentaje = min(100.0, round(($completadas / $totalLecciones) * 100, 2));
                    $estado = ($porcentaje >= 100.0) ? 'completado' : 'en_curso';

                    $estadoPrevio = DB::table('progreso_cursos')
                        ->where('usuario_id', $usuarioId)
                        ->where('curso_id', $cursoId)
                        ->value('estado');

                    if ($estado === 'completado') {
                        $cursoInfo = DB::table('cursos')
                            ->where('id', $cursoId)
                            ->first(['nombre_curso', 'nivel_escolar', 'grado', 'recompensa_rubies']);

                        if ($estadoPrevio !== 'completado' && $cursoInfo) {
                            $rubiesGanados += (int) $cursoInfo->recompensa_rubies;
                            $xpGanado += 100;
                        }

                        if ($cursoInfo) {
                            DB::table('reconocimientos_aura')->insertOrIgnore([
                                'usuario_id' => $usuarioId,
                                'curso_id' => $cursoId,
                                'nombre_curso' => $cursoInfo->nombre_curso,
                                'nivel_escolar' => $cursoInfo->nivel_escolar,
                                'grado' => $cursoInfo->grado,
                            ]);
                        }
                    }

                    if ($rubiesGanados > 0 || $xpGanado > 0) {
                        DB::table('usuarios')->where('id', $usuarioId)->update([
                            'rubies' => DB::raw('rubies + ' . $rubiesGanados),
                            'xp_total' => DB::raw('xp_total + ' . $xpGanado),
                        ]);
                    }

                    DB::statement("
                        INSERT INTO progreso_cursos (usuario_id, curso_id, ultima_leccion_id, porcentaje_avance, estado)
                        VALUES (?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE
                            ultima_leccion_id = VALUES(ultima_leccion_id),
                            porcentaje_avance = GREATEST(porcentaje_avance, VALUES(porcentaje_avance)),
                            estado = IF(estado = 'completado', 'completado', VALUES(estado))
                    ", [$usuarioId, $cursoId, $leccionId, $porcentaje, $estado]);

                    return [
                        'porcentaje_avance' => $porcentaje,
                        'estado' => $estado,
                        'lecciones_completadas' => $completadas,
                        'total_lecciones' => $totalLecciones,
                        'rubies_ganados' => $rubiesGanados,
                        'xp_ganado' => $xpGanado,
                    ];
                });

                return $this->jsonSuccess($res);
            } catch (\RuntimeException) {
                return $this->jsonError('Lección no encontrada para este curso', 404);
            } catch (Throwable) {
                return $this->jsonError('Error al completar lección', 500);
            }
        }

        return $this->jsonError('Acción no válida', 422);
    }
}
