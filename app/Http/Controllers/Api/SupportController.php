<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ContentModerationService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SupportController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly ContentModerationService $moderation) {}

    public function createTicket(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $categoria = strtolower(trim((string) $request->input('categoria', 'otro')));
        $asunto = substr(trim((string) $request->input('asunto', '')), 0, 100);
        $mensaje = substr(trim((string) $request->input('mensaje', '')), 0, 1500);

        if (! in_array($categoria, ['bug', 'cuenta', 'pagos', 'sugerencia', 'otro'], true)) {
            $categoria = 'otro';
        }

        if (mb_strlen($asunto) < 3 || mb_strlen($mensaje) < 10) {
            return $this->jsonError('Escribe un asunto (mín. 3 letras) y explica tu problema (mín. 10 letras).', 422);
        }

        $recientes = DB::table('soporte_tickets')
            ->where('usuario_id', $usuarioId)
            ->where('creado_en', '>=', now()->subHours(24))
            ->count();

        if ($recientes >= 3) {
            return $this->jsonError('Ya enviaste 3 tickets en las últimas 24 horas. Espera un poco antes de enviar otro.', 429);
        }

        $ticketId = DB::table('soporte_tickets')->insertGetId([
            'usuario_id' => $usuarioId,
            'categoria' => $categoria,
            'asunto' => $asunto,
            'mensaje' => $mensaje,
            'estado' => 'abierto',
        ]);

        $userRow = DB::table('usuarios')->where('id', $usuarioId)->first(['usuario', 'correo']);
        $usuarioTag = (string) ($userRow->usuario ?? 'desconocido');
        $correoUser = (string) ($userRow->correo ?? 'no disponible');

        try {
            $cuerpoCorreo = "Nuevo ticket de soporte recibido en Aura:\n\n"
                . "Ticket ID: #{$ticketId}\n"
                . "Categoría: {$categoria}\n"
                . "Usuario ID: {$usuarioId} (@{$usuarioTag})\n"
                . "Correo usuario: {$correoUser}\n"
                . "Asunto: {$asunto}\n\n"
                . "Mensaje:\n{$mensaje}\n";

            Mail::raw($cuerpoCorreo, function ($msg) use ($ticketId, $categoria, $asunto) {
                $msg->to((string) config('aura.alerts_email'))
                    ->subject("[Aura Soporte #{$ticketId}] ({$categoria}) {$asunto}");
            });
        } catch (Throwable) {
            // Ignorar error de correo para no afectar al usuario
        }

        return $this->jsonSuccess([
            'ticket_id' => (int) $ticketId,
            'message' => 'Ticket enviado. El equipo de Aura revisará tu mensaje.',
        ], 201);
    }

    public function listMyTickets(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');

        $tickets = DB::table('soporte_tickets')
            ->where('usuario_id', $usuarioId)
            ->orderByDesc('creado_en')
            ->limit(20)
            ->get([
                'id', 'categoria', 'asunto', 'estado',
                DB::raw("DATE_FORMAT(creado_en, '%d/%m/%Y %H:%i') AS fecha"),
            ]);

        return $this->jsonSuccess(['tickets' => $tickets]);
    }
}
