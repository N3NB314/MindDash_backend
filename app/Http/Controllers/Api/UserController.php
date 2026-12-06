<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AvatarService;
use App\Services\ContentModerationService;
use App\Services\SecurityAuditService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

class UserController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly AvatarService $avatarService,
        private readonly ContentModerationService $moderation,
        private readonly SecurityAuditService $audit,
    ) {}

    public function getProfile(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        return $this->respondFullProfile($usuarioId);
    }

    public function syncProfile(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $nivelEscolar = $request->has('nivel_escolar') ? strtolower(trim((string) $request->input('nivel_escolar'))) : null;
        $grado = $request->has('grado') ? trim((string) $request->input('grado')) : null;
        $nuevoUsuario = $request->has('nuevo_usuario') ? trim((string) $request->input('nuevo_usuario')) : null;
        $registrarActividad = filter_var($request->input('registrar_actividad', false), FILTER_VALIDATE_BOOLEAN);

        if ($nuevoUsuario !== null && $nuevoUsuario !== '') {
            $limpio = substr((string) preg_replace('/[^a-zA-Z0-9._]/', '', ltrim($nuevoUsuario, '@')), 0, 50);
            if (strlen($limpio) < 3) {
                return $this->jsonError('El usuario debe tener al menos 3 caracteres válidos', 422);
            }
            if (! $this->moderation->isAllowedUsername($limpio)) {
                return $this->jsonError('Ese @usuario contiene términos no permitidos', 422);
            }

            try {
                DB::transaction(function () use ($limpio, $usuarioId) {
                    $dup = DB::table('usuarios')
                        ->where('usuario', $limpio)
                        ->where('id', '!=', $usuarioId)
                        ->exists();

                    if ($dup) {
                        throw new \RuntimeException('DUPLICATE_USER');
                    }

                    $saldo = (int) (DB::table('usuarios')
                        ->where('id', $usuarioId)
                        ->lockForUpdate()
                        ->value('rubies') ?? 0);

                    if ($saldo < 50) {
                        throw new \RuntimeException('LOW_BALANCE');
                    }

                    DB::table('usuarios')->where('id', $usuarioId)->update([
                        'usuario' => $limpio,
                        'rubies' => $saldo - 50,
                    ]);
                });
            } catch (\RuntimeException $e) {
                if ($e->getMessage() === 'DUPLICATE_USER') {
                    return $this->jsonError('Ese nombre de usuario ya está en uso', 409);
                }
                if ($e->getMessage() === 'LOW_BALANCE') {
                    return $this->jsonError('Necesitas 50 rubíes para cambiar tu @usuario', 400);
                }
                return $this->jsonError('Error al actualizar el @usuario', 500);
            } catch (Throwable) {
                return $this->jsonError('Error al actualizar el @usuario', 500);
            }
        }

        $updates = [];
        if (in_array($nivelEscolar, ['secundaria', 'preparatoria'], true)) {
            $updates['nivel_escolar'] = $nivelEscolar;
        }
        if ($grado !== null && $grado !== '') {
            $updates['grado'] = substr($grado, 0, 20);
        }
        if ($updates !== []) {
            DB::table('usuarios')->where('id', $usuarioId)->update($updates);
        }

        if ($registrarActividad) {
            $rowR = DB::table('usuarios')
                ->where('id', $usuarioId)
                ->first(['racha_actual', 'ultima_fecha_racha']);

            if ($rowR) {
                $hoy = date('Y-m-d');
                $ayer = date('Y-m-d', strtotime('-1 day'));
                if ($rowR->ultima_fecha_racha !== $hoy) {
                    $nuevaRacha = ($rowR->ultima_fecha_racha === $ayer) ? ((int) $rowR->racha_actual + 1) : 1;
                    DB::table('usuarios')->where('id', $usuarioId)->update([
                        'racha_actual' => $nuevaRacha,
                        'ultima_fecha_racha' => $hoy,
                    ]);
                }
            }
        }

        return $this->respondFullProfile($usuarioId);
    }

    public function syncEnergy(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        if (! $request->has('energia_juegos')) {
            return $this->jsonError('Falta energia_juegos', 422);
        }

        $energia = max(0, min(100, (int) $request->input('energia_juegos')));
        $ultimaRaw = $request->input('ultima_vez_energia');
        $fechaMysql = ($ultimaRaw && strtotime((string) $ultimaRaw) !== false)
            ? date('Y-m-d H:i:s', strtotime((string) $ultimaRaw))
            : now()->format('Y-m-d H:i:s');

        DB::table('usuarios')->where('id', $usuarioId)->update([
            'energia_juegos' => $energia,
            'ultima_vez_energia' => $fechaMysql,
        ]);

        return $this->jsonSuccess([
            'energia_juegos' => $energia,
            'message' => 'Datos de energía guardados',
        ]);
    }

    public function uploadAvatar(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');

        if (! $request->hasFile('avatar') || ! $request->file('avatar')->isValid()) {
            return $this->jsonError('No se recibió ninguna imagen válida', 422);
        }

        $file = $request->file('avatar');
        if ($file->getSize() > 1024 * 1024) {
            return $this->jsonError('La imagen supera el límite permitido de 1 MB', 422);
        }

        $oldPath = DB::table('usuarios')->where('id', $usuarioId)->value('foto_perfil');

        try {
            $relativePath = $this->avatarService->processAndSave($file, $usuarioId);
        } catch (Throwable $e) {
            return $this->jsonError($e->getMessage(), 422);
        }

        DB::table('usuarios')->where('id', $usuarioId)->update([
            'foto_perfil' => $relativePath,
        ]);

        $this->avatarService->deleteIfLocal(is_string($oldPath) ? $oldPath : null);

        return $this->jsonSuccess([
            'foto_perfil' => $relativePath,
            'message' => 'Foto de perfil actualizada',
        ]);
    }

    public function deleteAccount(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $password = (string) $request->input('password', '');

        if ($password === '') {
            return $this->jsonError('Confirma tu contraseña para eliminar la cuenta', 422);
        }

        $u = DB::table('usuarios')->where('id', $usuarioId)->first(['password_hash', 'foto_perfil']);
        if (! $u || ! Hash::check($password, $u->password_hash)) {
            return $this->jsonError('Contraseña incorrecta', 401);
        }

        $this->avatarService->deleteIfLocal($u->foto_perfil);

        DB::transaction(function () use ($usuarioId) {
            DB::table('aura_fox_mascotas')->where('user_id', $usuarioId)->delete();
            DB::table('tokens_api')->where('usuario_id', $usuarioId)->delete();
            DB::table('password_reset_codes')->where('usuario_id', $usuarioId)->delete();
            DB::table('usuarios')->where('id', $usuarioId)->delete();
        });

        $this->audit->log('cuenta_eliminada_usuario', null, ['usuario_id_eliminado' => $usuarioId], $request);

        return $this->jsonSuccess([
            'message' => 'Cuenta eliminada permanentemente',
        ]);
    }

    private function respondFullProfile(int $usuarioId): JsonResponse
    {
        $userData = DB::table('usuarios')
            ->where('id', $usuarioId)
            ->first([
                'id', 'nombre', 'usuario', 'correo', 'nivel_escolar', 'grado', 'foto_perfil',
                'plan_actual', 'rubies', 'xp_total', 'vidas_cursos', 'ultima_vez_vidas',
                'energia_juegos', 'racha_actual',
            ]);

        if (! $userData) {
            return $this->jsonError('Usuario no encontrado', 404);
        }

        $misCursos = DB::table('progreso_cursos as p')
            ->join('cursos as c', 'c.id', '=', 'p.curso_id')
            ->where('p.usuario_id', $usuarioId)
            ->whereIn('p.estado', ['en_curso', 'completado'])
            ->orderByDesc('p.ultima_actividad')
            ->get([
                'c.id', 'c.nombre_curso', 'c.nivel_escolar', 'c.grado',
                'c.color_hex', 'c.icono', 'p.porcentaje_avance', 'p.estado',
            ])
            ->map(fn($r) => [
                'id' => (int) $r->id,
                'nombre_curso' => $r->nombre_curso,
                'nivel_escolar' => $r->nivel_escolar,
                'grado' => $r->grado,
                'color_hex' => $r->color_hex,
                'icono' => $r->icono,
                'porcentaje_avance' => (float) $r->porcentaje_avance,
                'estado' => $r->estado,
            ])->all();

        $reconocimientos = DB::table('reconocimientos_aura')
            ->where('usuario_id', $usuarioId)
            ->orderByDesc('fecha_obtencion')
            ->get([
                'id', 'curso_id', 'nombre_curso', 'nivel_escolar', 'grado',
                DB::raw("DATE_FORMAT(fecha_obtencion, '%d/%m/%Y') AS fecha"),
            ])
            ->map(fn($r) => [
                'id' => (int) $r->id,
                'curso_id' => (int) $r->curso_id,
                'nombre_curso' => $r->nombre_curso,
                'nivel_escolar' => $r->nivel_escolar,
                'grado' => $r->grado,
                'fecha' => $r->fecha,
            ])->all();

        $trofeos = DB::table('trofeos_temporada')
            ->where('usuario_id', $usuarioId)
            ->orderByDesc('fecha_ganado')
            ->get(['temporada', 'mes_anio', 'juego', 'puesto'])
            ->map(fn($r) => [
                'temporada' => $r->temporada,
                'mes_anio' => $r->mes_anio,
                'juego' => $r->juego,
                'puesto' => (int) $r->puesto,
            ])->all();

        return $this->jsonSuccess([
            'usuario' => $userData,
            'mis_cursos' => $misCursos,
            'reconocimientos' => $reconocimientos,
            'trofeos' => $trofeos,
        ]);
    }
}
