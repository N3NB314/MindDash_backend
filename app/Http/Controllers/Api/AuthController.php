<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ContentModerationService;
use App\Services\SecurityAuditService;
use App\Traits\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AuthController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly SecurityAuditService $audit,
        private readonly ContentModerationService $moderation,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $correo = strtolower(trim((string) $request->input('correo', '')));
        $password = (string) $request->input('password', '');
        $dispositivo = substr(trim((string) $request->input('dispositivo', 'Android')), 0, 100);

        if ($correo === '' || ! filter_var($correo, FILTER_VALIDATE_EMAIL) || $password === '') {
            return $this->jsonError('Ingresa un correo válido y contraseña', 422);
        }

        $user = DB::table('usuarios')->where('correo', $correo)->first();

        if (! $user) {
            $this->audit->log('login_fallido', null, ['correo' => $correo], $request);
            return $this->jsonError('Correo o contraseña incorrectos', 401);
        }

        if ($user->estado_cuenta !== 'activo') {
            return $this->jsonError('Tu cuenta está suspendida o deshabilitada.', 403);
        }

        if ($user->bloqueado_hasta && Carbon::parse($user->bloqueado_hasta)->isFuture()) {
            return $this->jsonError('Cuenta bloqueada temporalmente por demasiados intentos fallidos. Intenta en 15 minutos.', 429);
        }

        if (! Hash::check($password, $user->password_hash)) {
            $intentos = (int) $user->intentos_fallidos + 1;
            $bloqueadoHasta = $intentos >= 5 ? now()->addMinutes(15) : null;

            DB::table('usuarios')->where('id', $user->id)->update([
                'intentos_fallidos' => $intentos >= 5 ? 0 : $intentos,
                'bloqueado_hasta' => $bloqueadoHasta,
            ]);

            $this->audit->log('login_password_invalida', (int) $user->id, ['intentos' => $intentos], $request);
            return $this->jsonError('Correo o contraseña incorrectos', 401);
        }

        DB::table('usuarios')->where('id', $user->id)->update([
            'intentos_fallidos' => 0,
            'bloqueado_hasta' => null,
        ]);

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        DB::table('tokens_api')
            ->where('usuario_id', $user->id)
            ->where('expira_en', '<=', now())
            ->delete();

        DB::table('tokens_api')->insert([
            'usuario_id' => (int) $user->id,
            'token_hash' => $tokenHash,
            'dispositivo' => $dispositivo,
            'ip_origen' => substr((string) $request->ip(), 0, 45),
            'expira_en' => now()->addDays(30),
            'creado_en' => now(),
            'ultimo_uso_en' => now(),
        ]);

        $this->audit->log('login_exitoso', (int) $user->id, ['dispositivo' => $dispositivo], $request);

        return $this->jsonSuccess([
            'message' => 'Bienvenido ' . $user->nombre,
            'token' => $rawToken,
            'user_data' => [
                'id' => (int) $user->id,
                'nombre' => $user->nombre,
                'usuario' => $user->usuario,
                'correo' => $user->correo,
                'nivel_escolar' => $user->nivel_escolar,
                'grado' => $user->grado,
                'foto_perfil' => $user->foto_perfil,
                'plan_actual' => $user->plan_actual,
                'rubies' => (int) $user->rubies,
                'xp_total' => (int) $user->xp_total,
                'vidas_cursos' => (int) $user->vidas_cursos,
                'energia_juegos' => (int) $user->energia_juegos,
                'racha_actual' => (int) $user->racha_actual,
            ],
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $nombre = substr(trim((string) $request->input('nombre', '')), 0, 100);
        $usuario = preg_replace('/[^a-zA-Z0-9._]/', '', ltrim(trim((string) $request->input('usuario', '')), '@'));
        $usuario = substr((string) $usuario, 0, 50);
        $correo = strtolower(trim((string) $request->input('correo', '')));
        $password = (string) $request->input('password', '');
        $nivel = strtolower(trim((string) $request->input('nivel_escolar', '')));
        $grado = substr(trim((string) $request->input('grado', '')), 0, 20);

        // Campos de cumplimiento App Store / Google Play
        $fechaNacimientoRaw = $request->input('fecha_nacimiento');
        $aceptoTerminos = $request->has('acepto_terminos') ? filter_var($request->input('acepto_terminos'), FILTER_VALIDATE_BOOLEAN) : true;
        $aceptoPrivacidad = $request->has('acepto_privacidad') ? filter_var($request->input('acepto_privacidad'), FILTER_VALIDATE_BOOLEAN) : true;
        $consentimientoParental = filter_var($request->input('consentimiento_parental', false), FILTER_VALIDATE_BOOLEAN);

        if ($nombre === '' || $usuario === '' || $correo === '' || $password === '') {
            return $this->jsonError('Faltan datos obligatorios', 422);
        }
        if (strlen($usuario) < 3) {
            return $this->jsonError('El @usuario debe tener al menos 3 caracteres válidos', 422);
        }
        if (! $this->moderation->isAllowedUsername($usuario) || $this->moderation->containsProhibitedLanguage($nombre)) {
            return $this->jsonError('El nombre o @usuario contiene términos no permitidos', 422);
        }
        if (! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            return $this->jsonError('El formato del correo no es válido', 422);
        }
        if (strlen($password) < 8) {
            return $this->jsonError('La contraseña debe tener al menos 8 caracteres', 422);
        }
        if (! $aceptoTerminos || ! $aceptoPrivacidad) {
            return $this->jsonError('Debes aceptar los Términos y Condiciones y el Aviso de Privacidad', 422);
        }

        $fechaNacimiento = null;
        $esMenor = 0;
        if (! empty($fechaNacimientoRaw)) {
            try {
                $dob = Carbon::parse((string) $fechaNacimientoRaw);
                if ($dob->isFuture() || $dob->age > 110) {
                    return $this->jsonError('Fecha de nacimiento inválida', 422);
                }
                $fechaNacimiento = $dob->format('Y-m-d');
                $minAge = (int) config('aura.min_age', 13);
                if ($dob->age < $minAge) {
                    $esMenor = 1;
                    if (! $consentimientoParental) {
                        return $this->jsonError('Los menores de ' . $minAge . ' años requieren autorización de padre o tutor.', 422);
                    }
                } elseif ($dob->age < 18) {
                    $esMenor = 1;
                }
            } catch (Throwable) {
                return $this->jsonError('Formato de fecha de nacimiento inválido (usa YYYY-MM-DD)', 422);
            }
        }

        $nivelFinal = in_array($nivel, ['secundaria', 'preparatoria'], true) ? $nivel : null;
        if ($nivelFinal === 'secundaria') {
            $esMenor = 1;
        }

        $existe = DB::table('usuarios')
            ->where('correo', $correo)
            ->orWhere('usuario', $usuario)
            ->exists();

        if ($existe) {
            return $this->jsonError('El correo o @usuario ya está en uso', 409);
        }

        try {
            $nuevoId = DB::transaction(function () use (
                $nombre, $usuario, $correo, $password, $nivelFinal, $grado,
                $fechaNacimiento, $esMenor, $consentimientoParental
            ) {
                $id = DB::table('usuarios')->insertGetId([
                    'nombre' => $nombre,
                    'usuario' => $usuario,
                    'correo' => $correo,
                    'password_hash' => Hash::make($password),
                    'nivel_escolar' => $nivelFinal,
                    'grado' => $grado !== '' ? $grado : null,
                    'fecha_nacimiento' => $fechaNacimiento,
                    'es_menor' => $esMenor,
                    'consentimiento_parental' => $consentimientoParental ? 1 : 0,
                    'acepto_terminos_en' => now(),
                    'acepto_privacidad_en' => now(),
                    'version_politicas' => (string) config('aura.policy_version', '2026-12-04'),
                    'estado_cuenta' => 'activo',
                    'fecha_registro' => now(),
                ]);

                DB::table('limites_usuarios')->insert(['usuario_id' => $id]);

                return $id;
            });

            $this->audit->log('registro_exitoso', $nuevoId, ['es_menor' => (bool) $esMenor], $request);

            return $this->jsonSuccess([
                'message' => 'Cuenta creada exitosamente',
            ], 201);
        } catch (Throwable) {
            return $this->jsonError('Error interno al crear la cuenta', 500);
        }
    }

    public function changePassword(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $passwordActual = (string) $request->input('password_actual', '');
        $passwordNueva = (string) $request->input('password_nueva', '');

        if ($passwordActual === '' || $passwordNueva === '') {
            return $this->jsonError('Ingresa tu contraseña actual y la nueva contraseña', 422);
        }
        if (strlen($passwordNueva) < 8) {
            return $this->jsonError('La nueva contraseña debe tener al menos 8 caracteres', 422);
        }
        if ($passwordActual === $passwordNueva) {
            return $this->jsonError('La nueva contraseña debe ser diferente a la actual', 422);
        }

        $user = DB::table('usuarios')->where('id', $usuarioId)->first(['password_hash']);
        if (! $user || ! Hash::check($passwordActual, $user->password_hash)) {
            return $this->jsonError('La contraseña actual es incorrecta', 401);
        }

        DB::table('usuarios')->where('id', $usuarioId)->update([
            'password_hash' => Hash::make($passwordNueva),
        ]);

        $tokenHashActual = (string) $request->attributes->get('auth_token_hash', '');
        if ($tokenHashActual !== '') {
            DB::table('tokens_api')
                ->where('usuario_id', $usuarioId)
                ->where('token_hash', '!=', $tokenHashActual)
                ->delete();
        }

        $this->audit->log('cambio_password', $usuarioId, [], $request);

        return $this->jsonSuccess([
            'message' => 'Contraseña actualizada correctamente',
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $correo = strtolower(trim((string) $request->input('correo', '')));
        if ($correo === '' || ! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            return $this->jsonError('Ingresa un correo electrónico válido', 422);
        }

        $user = DB::table('usuarios')
            ->where('correo', $correo)
            ->where('estado_cuenta', 'activo')
            ->first(['id', 'nombre', 'correo']);

        // Respuesta neutra para evitar enumeración de correos
        if ($user) {
            $codigo = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $codigoHash = hash('sha256', $codigo);

            DB::table('password_reset_codes')->where('usuario_id', $user->id)->delete();
            DB::table('password_reset_codes')->insert([
                'usuario_id' => $user->id,
                'codigo_hash' => $codigoHash,
                'expira_en' => now()->addMinutes(15),
                'intentos' => 0,
                'creado_en' => now(),
            ]);

            try {
                $body = "Hola {$user->nombre},\n\n"
                    . "Tu código de recuperación para Aura es: {$codigo}\n"
                    . "Este código vence en 15 minutos.\n\n"
                    . "Si no solicitaste este cambio, ignora este correo.";

                Mail::raw($body, function ($message) use ($user) {
                    $message->to($user->correo)->subject('Aura - Código de recuperación');
                });
            } catch (Throwable) {
                // No exponer detalles SMTP
            }

            $this->audit->log('solicitud_recuperacion_password', (int) $user->id, [], $request);
        }

        return $this->jsonSuccess([
            'message' => 'Si el correo está registrado, recibirás un código de verificación en los próximos minutos.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $correo = strtolower(trim((string) $request->input('correo', '')));
        $codigo = trim((string) $request->input('codigo', ''));
        $passwordNueva = (string) $request->input('password_nueva', '');

        if (! filter_var($correo, FILTER_VALIDATE_EMAIL) || ! preg_match('/^\d{6}$/', $codigo) || strlen($passwordNueva) < 8) {
            return $this->jsonError('Datos inválidos. Verifica correo, código de 6 dígitos y contraseña (mín. 8 caracteres).', 422);
        }

        $user = DB::table('usuarios')->where('correo', $correo)->first(['id']);
        if (! $user) {
            return $this->jsonError('Código inválido o expirado', 400);
        }

        $reset = DB::table('password_reset_codes')
            ->where('usuario_id', $user->id)
            ->whereNull('usado_en')
            ->where('expira_en', '>', now())
            ->first();

        if (! $reset) {
            return $this->jsonError('Código inválido o expirado', 400);
        }

        if ((int) $reset->intentos >= 5) {
            return $this->jsonError('Demasiados intentos incorrectos. Solicita un nuevo código.', 429);
        }

        if (! hash_equals($reset->codigo_hash, hash('sha256', $codigo))) {
            DB::table('password_reset_codes')->where('id', $reset->id)->increment('intentos');
            return $this->jsonError('Código incorrecto', 400);
        }

        DB::transaction(function () use ($user, $reset, $passwordNueva) {
            DB::table('usuarios')->where('id', $user->id)->update([
                'password_hash' => Hash::make($passwordNueva),
                'intentos_fallidos' => 0,
                'bloqueado_hasta' => null,
            ]);
            DB::table('password_reset_codes')->where('id', $reset->id)->update(['usado_en' => now()]);
            DB::table('tokens_api')->where('usuario_id', $user->id)->delete();
        });

        $this->audit->log('reset_password_exitoso', (int) $user->id, [], $request);

        return $this->jsonSuccess([
            'message' => 'Contraseña restablecida. Inicia sesión nuevamente.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $tokenHash = (string) $request->attributes->get('auth_token_hash', '');
        if ($tokenHash !== '') {
            DB::table('tokens_api')->where('token_hash', $tokenHash)->delete();
        }

        return $this->jsonSuccess([
            'message' => 'Sesión cerrada correctamente',
        ]);
    }
}
