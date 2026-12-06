<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuraFoxMascota extends Model
{
    protected $table = 'aura_fox_mascotas';
    const CREATED_AT = null;
    const UPDATED_AT = 'updated_at';

    protected $fillable = [
        'user_id',
        'saciedad',
        'animo',
        'energia',
        'durmiendo',
        'ultima_actualizacion_ms',
        'inventario_comida',
        'cosmeticos_desbloqueados',
        'equipado_cabeza',
        'equipado_ojos',
        'equipado_cuello',
        'skin_equipada',
    ];

    protected $casts = [
        'saciedad' => 'float',
        'animo' => 'float',
        'energia' => 'float',
        'durmiendo' => 'boolean',
        'ultima_actualizacion_ms' => 'integer',
    ];
}
