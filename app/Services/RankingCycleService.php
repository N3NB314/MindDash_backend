<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

class RankingCycleService
{
    public function claveCicloActual(string $tipo): string
    {
        return $tipo === 'mensual' ? date('Y-m') : date('o-\WW');
    }

    public function obtenerOCrearCicloActual(int $juegoId, string $tipo): int
    {
        $clave = $this->claveCicloActual($tipo);

        DB::table('ranking_ciclos')->insertOrIgnore([
            'juego_id' => $juegoId,
            'tipo' => $tipo,
            'ciclo_clave' => $clave,
        ]);

        return (int) (DB::table('ranking_ciclos')
            ->where('juego_id', $juegoId)
            ->where('tipo', $tipo)
            ->where('ciclo_clave', $clave)
            ->value('id') ?? 0);
    }

    public function liquidarCiclosVencidos(int $juegoId, string $nombreJuego, string $tipo): void
    {
        $claveActual = $this->claveCicloActual($tipo);

        $pendientes = DB::table('ranking_ciclos')
            ->where('juego_id', $juegoId)
            ->where('tipo', $tipo)
            ->where('liquidado', 0)
            ->where('ciclo_clave', '!=', $claveActual)
            ->orderBy('id')
            ->get(['id', 'ciclo_clave']);

        foreach ($pendientes as $ciclo) {
            try {
                DB::transaction(function () use ($ciclo, $juegoId, $nombreJuego, $tipo) {
                    $locked = DB::table('ranking_ciclos')
                        ->where('id', $ciclo->id)
                        ->lockForUpdate()
                        ->first(['liquidado']);

                    if (! $locked || (int) $locked->liquidado === 1) {
                        return;
                    }

                    $ganadores = DB::table('ranking_ciclo_puntajes')
                        ->where('ciclo_id', $ciclo->id)
                        ->where('puntaje', '>', 0)
                        ->orderByDesc('puntaje')
                        ->orderByDesc('max_combo')
                        ->orderBy('actualizado_en')
                        ->get(['usuario_id']);

                    foreach ($ganadores as $idx => $g) {
                        $puesto = $idx + 1;
                        $uid = (int) $g->usuario_id;

                        $rubies = match ($puesto) {
                            1 => $tipo === 'mensual' ? 1000 : 500,
                            2 => $tipo === 'mensual' ? 600 : 300,
                            3 => $tipo === 'mensual' ? 350 : 150,
                            default => $tipo === 'mensual' ? 80 : 30,
                        };

                        DB::table('usuarios')->where('id', $uid)->increment('rubies', $rubies);

                        if ($tipo === 'mensual' && $puesto <= 3) {
                            DB::table('trofeos_temporada')->insert([
                                'usuario_id' => $uid,
                                'juego_id' => $juegoId,
                                'temporada' => 'Temporada ' . $ciclo->ciclo_clave,
                                'mes_anio' => $ciclo->ciclo_clave,
                                'juego' => $nombreJuego,
                                'puesto' => $puesto,
                            ]);
                        }
                    }

                    DB::table('ranking_ciclos')
                        ->where('id', $ciclo->id)
                        ->update(['liquidado' => 1, 'fecha_cierre' => now()]);
                });
            } catch (Throwable) {
                // Continuar con el siguiente ciclo si ocurre concurrencia
            }
        }
    }
}
