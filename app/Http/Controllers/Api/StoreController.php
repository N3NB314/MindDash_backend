<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AvatarService;
use App\Services\IapVerificationService;
use App\Services\SecurityAuditService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

class StoreController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly AvatarService $avatarService,
        private readonly IapVerificationService $iapService,
        private readonly SecurityAuditService $audit,
    ) {}

    public function getCatalog(): JsonResponse
    {
        $items = DB::table('catalogo_tienda')
            ->orderBy('tipo')
            ->orderBy('precio_rubies')
            ->get(['id_paquete', 'tipo', 'nombre_mostrar', 'cantidad_otorga', 'precio_rubies', 'precio_real_mxn']);

        return $this->jsonSuccess(['items' => $items]);
    }

    public function getInventory(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $mapa = DB::table('inventario_items')
            ->where('usuario_id', $usuarioId)
            ->where('cantidad', '>', 0)
            ->pluck('cantidad', 'item_key')
            ->map(fn($v) => (int) $v)
            ->all();

        return $this->jsonSuccess(['inventario' => $mapa]);
    }

    public function buyWithRubies(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $idPaquete = trim((string) $request->input('id_paquete', ''));

        if ($idPaquete === '') {
            return $this->jsonError('Falta id_paquete', 422);
        }

        $item = DB::table('catalogo_tienda')
            ->where('id_paquete', $idPaquete)
            ->whereNotNull('precio_rubies')
            ->where('precio_rubies', '>', 0)
            ->first(['id_paquete', 'tipo', 'nombre_mostrar', 'cantidad_otorga', 'precio_rubies']);

        if (! $item) {
            return $this->jsonError('Paquete no disponible para compra con rubíes', 404);
        }

        $costo = (int) $item->precio_rubies;
        $otorga = (int) $item->cantidad_otorga;

        try {
            $res = DB::transaction(function () use ($usuarioId, $item, $costo, $otorga) {
                $u = DB::table('usuarios')->where('id', $usuarioId)->lockForUpdate()->first(['rubies']);
                if (! $u || (int) $u->rubies < $costo) {
                    throw new \RuntimeException('LOW_BALANCE');
                }

                $nuevosRubies = (int) $u->rubies - $costo;
                DB::table('usuarios')->where('id', $usuarioId)->update(['rubies' => $nuevosRubies]);

                $cantidadEnInventario = null;
                if ($item->tipo === 'buff') {
                    DB::table('usuarios')->where('id', $usuarioId)->update([
                        'vidas_infinitas_hasta' => now()->addHours(max(1, $otorga)),
                    ]);
                } else {
                    DB::statement("
                        INSERT INTO inventario_items (usuario_id, item_key, cantidad)
                        VALUES (?, ?, 1)
                        ON DUPLICATE KEY UPDATE cantidad = cantidad + 1
                    ", [$usuarioId, $item->id_paquete]);

                    $cantidadEnInventario = (int) DB::table('inventario_items')
                        ->where('usuario_id', $usuarioId)
                        ->where('item_key', $item->id_paquete)
                        ->value('cantidad');
                }

                return [
                    'rubies_restantes' => $nuevosRubies,
                    'cantidad_en_inventario' => $cantidadEnInventario,
                ];
            });

            return $this->jsonSuccess([
                'message' => 'Compra realizada: ' . $item->nombre_mostrar,
                'rubies_restantes' => $res['rubies_restantes'],
                'paquete' => $item->id_paquete,
                'cantidad_en_inventario' => $res['cantidad_en_inventario'],
            ]);
        } catch (\RuntimeException) {
            return $this->jsonError('Saldo insuficiente de rubíes', 400);
        } catch (Throwable) {
            return $this->jsonError('Error al procesar la compra', 500);
        }
    }

    public function useItem(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $itemKey = trim((string) $request->input('item_key', ''));

        if (! in_array($itemKey, ['item_vidas_extra', 'item_energia_llena'], true)) {
            return $this->jsonError('Este objeto no se puede usar manualmente', 422);
        }

        try {
            $res = DB::transaction(function () use ($usuarioId, $itemKey) {
                $inv = DB::table('inventario_items')
                    ->where('usuario_id', $usuarioId)
                    ->where('item_key', $itemKey)
                    ->lockForUpdate()
                    ->first(['id', 'cantidad']);

                if (! $inv || (int) $inv->cantidad <= 0) {
                    throw new \RuntimeException('NO_ITEM');
                }

                $u = DB::table('usuarios')
                    ->where('id', $usuarioId)
                    ->lockForUpdate()
                    ->first(['vidas_cursos', 'energia_juegos']);

                if (! $u) {
                    throw new \RuntimeException('NO_USER');
                }

                $vidas = (int) $u->vidas_cursos;
                $energia = (int) $u->energia_juegos;
                $mensaje = '';

                if ($itemKey === 'item_vidas_extra') {
                    if ($vidas >= 10) {
                        throw new \RuntimeException('FULL_LIVES');
                    }
                    $vidas = min(10, $vidas + 5);
                    DB::table('usuarios')->where('id', $usuarioId)->update(['vidas_cursos' => $vidas]);
                    $mensaje = "Vidas restauradas a {$vidas}/10";
                } else {
                    if ($energia >= 100) {
                        throw new \RuntimeException('FULL_ENERGY');
                    }
                    $energia = 100;
                    DB::table('usuarios')->where('id', $usuarioId)->update([
                        'energia_juegos' => 100,
                        'ultima_vez_energia' => now(),
                    ]);
                    $mensaje = 'Energía restaurada al 100%';
                }

                $restante = (int) $inv->cantidad - 1;
                DB::table('inventario_items')->where('id', $inv->id)->update(['cantidad' => $restante]);

                return [
                    'message' => $mensaje,
                    'item_key' => $itemKey,
                    'cantidad_restante' => $restante,
                    'vidas_cursos' => $vidas,
                    'energia_juegos' => $energia,
                ];
            });

            return $this->jsonSuccess($res);
        } catch (\RuntimeException $e) {
            return match ($e->getMessage()) {
                'NO_ITEM' => $this->jsonError('No tienes este objeto en tu inventario', 400),
                'NO_USER' => $this->jsonError('Usuario no encontrado', 404),
                'FULL_LIVES' => $this->jsonError('Ya tienes tus 10 vidas completas', 400),
                'FULL_ENERGY' => $this->jsonError('Tu energía ya está al 100%', 400),
                default => $this->jsonError('Error al usar el objeto', 500),
            };
        } catch (Throwable) {
            return $this->jsonError('Error al usar el objeto', 500);
        }
    }

    public function verifyIap(Request $request): JsonResponse
    {
        $usuarioId = (int) $request->attributes->get('auth_usuario_id');
        $plataforma = trim((string) $request->input('plataforma', ''));
        $idPaquete = trim((string) $request->input('id_paquete', ''));
        $receiptOrToken = trim((string) $request->input('token_recibo', ''));

        if (! in_array($plataforma, ['google_play', 'app_store'], true) || $idPaquete === '' || $receiptOrToken === '') {
            return $this->jsonError('Parámetros de compra incompletos', 422);
        }

        try {
            $verified = $this->iapService->verifyPurchase($plataforma, $idPaquete, $receiptOrToken);
            $this->audit->log('iap_verificada', $usuarioId, ['plataforma' => $plataforma, 'paquete' => $idPaquete], $request);
            return $this->jsonSuccess(['compra' => $verified]);
        } catch (Throwable $e) {
            return $this->jsonError($e->getMessage(), 501);
        }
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

        $this->audit->log('cuenta_eliminada_store', null, ['usuario_id_eliminado' => $usuarioId], $request);

        return $this->jsonSuccess([
            'message' => 'Cuenta eliminada permanentemente',
        ]);
    }
}
