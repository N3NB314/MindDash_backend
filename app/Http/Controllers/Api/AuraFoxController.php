<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class AuraFoxController extends Controller
{
    use ApiResponse;

    private const PRECIOS_COMIDA = [
        'food_manzana' => 8,
        'food_croquetas' => 10,
        'food_bayas' => 12,
        'food_galleta' => 14,
        'food_sandwich' => 18,
        'food_tacos' => 22,
        'food_pizza' => 24,
        'food_hamburguesa' => 28,
        'food_ramen' => 32,
        'food_sushi' => 36,
        'food_dona' => 16,
        'food_helado' => 20,
        'food_cupcake' => 26,
        'food_chocomilk' => 22,
        'food_banquete' => 55,
        'food_elixir' => 70,
    ];

    private const PRECIOS_COSMETICOS = [
        'skin_clasico' => 0,
        'hat_gorra' => 60,
        'neck_bufanda' => 65,
        'eyes_sol' => 70,
        'neck_mono' => 80,
        'eyes_estudio' => 85,
        'hat_audifonos' => 95,
        'neck_collar' => 120,
        'eyes_visor' => 130,
        'hat_casco' => 150,
        'neck_capa' => 160,
        'hat_corona' => 180,
        'skin_artico' => 190,
        'skin_pastel' => 220,
        'skin_cosmico' => 280,
        'skin_dorado' => 400,
    ];

    public function getState(Request $request): JsonResponse
    {
        $userId = (int) $request->attributes->get('auth_usuario_id');
        $row = $this->asegurarRegistro($userId);
        $rubies = (int) (DB::table('usuarios')->where('id', $userId)->value('rubies') ?? 0);

        return $this->jsonSuccess([
            'rubies' => $rubies,
            'fox' => $this->formatearEstado($row),
        ]);
    }

    public function syncState(Request $request): JsonResponse
    {
        $userId = (int) $request->attributes->get('auth_usuario_id');
        $data = $request->all();

        try {
            $newRow = DB::transaction(function () use ($userId, $data) {
                $row = $this->asegurarRegistro($userId, true);

                $saciedad = isset($data['saciedad'])
                    ? max(0.0, min(100.0, (float) $data['saciedad']))
                    : (float) $row->saciedad;
                $animo = isset($data['animo'])
                    ? max(0.0, min(100.0, (float) $data['animo']))
                    : (float) $row->animo;
                $energia = isset($data['energia'])
                    ? max(0.0, min(100.0, (float) $data['energia']))
                    : (float) $row->energia;
                $durmiendo = isset($data['durmiendo'])
                    ? (! empty($data['durmiendo']) ? 1 : 0)
                    : (int) $row->durmiendo;
                $nowMs = (int) (microtime(true) * 1000);

                // SEGURIDAD ANTI-CHEAT: el cliente solo puede CONSUMIR comida ya existente, nunca inyectar comida gratis
                $comidaActual = json_decode((string) $row->inventario_comida, true);
                if (! is_array($comidaActual)) {
                    $comidaActual = [];
                }
                if (isset($data['inventarioComida']) && is_array($data['inventarioComida'])) {
                    $comidaActualizada = [];
                    foreach ($comidaActual as $keyExistente => $cantExistente) {
                        if (! isset(self::PRECIOS_COMIDA[$keyExistente])) {
                            continue;
                        }
                        $cantServidor = max(0, (int) $cantExistente);
                        if (array_key_exists($keyExistente, $data['inventarioComida'])) {
                            $cantCliente = max(0, (int) $data['inventarioComida'][$keyExistente]);
                            $finalCant = min($cantServidor, $cantCliente);
                            if ($finalCant > 0) {
                                $comidaActualizada[$keyExistente] = $finalCant;
                            }
                        }
                    }
                    $comidaActual = $comidaActualizada;
                }

                // Cosméticos desbloqueados son estrictamente autoritativos desde el servidor
                $cosActual = json_decode((string) $row->cosmeticos_desbloqueados, true);
                if (! is_array($cosActual)) {
                    $cosActual = ['skin_clasico'];
                }
                if (! in_array('skin_clasico', $cosActual, true)) {
                    $cosActual[] = 'skin_clasico';
                }

                $eqCabeza = array_key_exists('equipadoCabeza', $data) ? ($data['equipadoCabeza'] ?: null) : $row->equipado_cabeza;
                $eqOjos = array_key_exists('equipadoOjos', $data) ? ($data['equipadoOjos'] ?: null) : $row->equipado_ojos;
                $eqCuello = array_key_exists('equipadoCuello', $data) ? ($data['equipadoCuello'] ?: null) : $row->equipado_cuello;
                $skinEq = (isset($data['skinEquipada']) && in_array((string) $data['skinEquipada'], $cosActual, true))
                    ? (string) $data['skinEquipada']
                    : (string) $row->skin_equipada;

                if ($eqCabeza !== null && ! in_array((string) $eqCabeza, $cosActual, true)) {
                    $eqCabeza = $row->equipado_cabeza;
                }
                if ($eqOjos !== null && ! in_array((string) $eqOjos, $cosActual, true)) {
                    $eqOjos = $row->equipado_ojos;
                }
                if ($eqCuello !== null && ! in_array((string) $eqCuello, $cosActual, true)) {
                    $eqCuello = $row->equipado_cuello;
                }

                DB::table('aura_fox_mascotas')->where('user_id', $userId)->update([
                    'saciedad' => $saciedad,
                    'animo' => $animo,
                    'energia' => $energia,
                    'durmiendo' => $durmiendo,
                    'ultima_actualizacion_ms' => $nowMs,
                    'inventario_comida' => json_encode($comidaActual),
                    'cosmeticos_desbloqueados' => json_encode(array_values(array_unique($cosActual))),
                    'equipado_cabeza' => $eqCabeza,
                    'equipado_ojos' => $eqOjos,
                    'equipado_cuello' => $eqCuello,
                    'skin_equipada' => $skinEq,
                ]);

                return DB::table('aura_fox_mascotas')->where('user_id', $userId)->first();
            });

            return $this->jsonSuccess([
                'fox' => $this->formatearEstado($newRow),
            ]);
        } catch (Throwable) {
            return $this->jsonError('Error al sincronizar el estado de Aura Fox', 500);
        }
    }

    public function buy(Request $request): JsonResponse
    {
        $userId = (int) $request->attributes->get('auth_usuario_id');
        $tipo = trim((string) $request->input('tipo', ''));
        $itemId = trim((string) $request->input('item_id', ''));
        $cantidad = max(1, min(20, (int) $request->input('cantidad', 1)));

        if (! in_array($tipo, ['comida', 'cosmetico'], true) || $itemId === '') {
            return $this->jsonError('Datos de compra inválidos', 422);
        }

        if ($tipo === 'comida') {
            if (! isset(self::PRECIOS_COMIDA[$itemId])) {
                return $this->jsonError('Comida no válida', 404);
            }
            $costo = self::PRECIOS_COMIDA[$itemId] * $cantidad;
        } else {
            if (! isset(self::PRECIOS_COSMETICOS[$itemId])) {
                return $this->jsonError('Cosmético no válido', 404);
            }
            $costo = self::PRECIOS_COSMETICOS[$itemId];
        }

        try {
            $resultado = DB::transaction(function () use ($userId, $tipo, $itemId, $cantidad, $costo) {
                $row = $this->asegurarRegistro($userId, true);

                $cosmeticos = json_decode((string) $row->cosmeticos_desbloqueados, true);
                if (! is_array($cosmeticos)) {
                    $cosmeticos = ['skin_clasico'];
                }

                if ($tipo === 'cosmetico' && ($itemId === 'skin_clasico' || in_array($itemId, $cosmeticos, true))) {
                    throw new \RuntimeException('ALREADY_OWNED');
                }

                $rubiesActuales = (int) (DB::table('usuarios')->where('id', $userId)->lockForUpdate()->value('rubies') ?? 0);
                if ($rubiesActuales < $costo) {
                    throw new \RuntimeException('LOW_BALANCE');
                }

                $nuevosRubies = $rubiesActuales - $costo;
                DB::table('usuarios')->where('id', $userId)->update(['rubies' => $nuevosRubies]);

                $eqCabeza = $row->equipado_cabeza;
                $eqOjos = $row->equipado_ojos;
                $eqCuello = $row->equipado_cuello;
                $skinEq = (string) $row->skin_equipada;

                $comida = json_decode((string) $row->inventario_comida, true);
                if (! is_array($comida)) {
                    $comida = [];
                }

                if ($tipo === 'comida') {
                    $comida[$itemId] = min(999, (int) ($comida[$itemId] ?? 0) + $cantidad);
                } else {
                    $cosmeticos[] = $itemId;
                    $cosmeticos = array_values(array_unique($cosmeticos));
                    if (str_starts_with($itemId, 'hat_')) {
                        $eqCabeza = $itemId;
                    } elseif (str_starts_with($itemId, 'eyes_')) {
                        $eqOjos = $itemId;
                    } elseif (str_starts_with($itemId, 'neck_')) {
                        $eqCuello = $itemId;
                    } elseif (str_starts_with($itemId, 'skin_')) {
                        $skinEq = $itemId;
                    }
                }

                DB::table('aura_fox_mascotas')->where('user_id', $userId)->update([
                    'inventario_comida' => json_encode($comida),
                    'cosmeticos_desbloqueados' => json_encode($cosmeticos),
                    'equipado_cabeza' => $eqCabeza,
                    'equipado_ojos' => $eqOjos,
                    'equipado_cuello' => $eqCuello,
                    'skin_equipada' => $skinEq,
                    'ultima_actualizacion_ms' => (int) (microtime(true) * 1000),
                ]);

                return [
                    'rubies_restantes' => $nuevosRubies,
                    'row' => DB::table('aura_fox_mascotas')->where('user_id', $userId)->first(),
                ];
            });

            return $this->jsonSuccess([
                'rubies_restantes' => $resultado['rubies_restantes'],
                'fox' => $this->formatearEstado($resultado['row']),
            ]);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'ALREADY_OWNED') {
                return $this->jsonError('Ya tienes este cosmético desbloqueado', 409);
            }
            if ($e->getMessage() === 'LOW_BALANCE') {
                return $this->jsonError('Saldo insuficiente de rubíes', 400);
            }
            return $this->jsonError('Error al procesar la compra de Aura Fox', 500);
        } catch (Throwable) {
            return $this->jsonError('Error al procesar la compra de Aura Fox', 500);
        }
    }

    private function asegurarRegistro(int $userId, bool $lock = false): object
    {
        $query = DB::table('aura_fox_mascotas')->where('user_id', $userId);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row) {
            return $row;
        }

        DB::table('aura_fox_mascotas')->insertOrIgnore([
            'user_id' => $userId,
            'saciedad' => 82.00,
            'animo' => 85.00,
            'energia' => 90.00,
            'durmiendo' => 0,
            'ultima_actualizacion_ms' => (int) (microtime(true) * 1000),
            'inventario_comida' => json_encode(['food_manzana' => 3, 'food_croquetas' => 2]),
            'cosmeticos_desbloqueados' => json_encode(['skin_clasico']),
            'equipado_cabeza' => null,
            'equipado_ojos' => null,
            'equipado_cuello' => null,
            'skin_equipada' => 'skin_clasico',
        ]);

        return DB::table('aura_fox_mascotas')->where('user_id', $userId)->first();
    }

    private function formatearEstado(object $row): array
    {
        $comida = json_decode((string) ($row->inventario_comida ?? '{}'), true);
        if (! is_array($comida)) {
            $comida = [];
        }

        $cosmeticos = json_decode((string) ($row->cosmeticos_desbloqueados ?? '["skin_clasico"]'), true);
        if (! is_array($cosmeticos)) {
            $cosmeticos = ['skin_clasico'];
        }
        if (! in_array('skin_clasico', $cosmeticos, true)) {
            $cosmeticos[] = 'skin_clasico';
        }

        return [
            'saciedad' => (float) ($row->saciedad ?? 82.0),
            'animo' => (float) ($row->animo ?? 85.0),
            'energia' => (float) ($row->energia ?? 90.0),
            'durmiendo' => ((int) ($row->durmiendo ?? 0)) === 1,
            'ultimaActualizacionMs' => (int) ($row->ultima_actualizacion_ms ?? 0),
            'inventarioComida' => $comida,
            'cosmeticosDesbloqueados' => array_values(array_unique($cosmeticos)),
            'equipadoCabeza' => $row->equipado_cabeza ?: null,
            'equipadoOjos' => $row->equipado_ojos ?: null,
            'equipadoCuello' => $row->equipado_cuello ?: null,
            'skinEquipada' => (string) ($row->skin_equipada ?? 'skin_clasico'),
        ];
    }
}
