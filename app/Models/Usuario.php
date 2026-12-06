<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Usuario extends Model
{
    protected $table = 'usuarios';
    public $timestamps = false;

    // Nunca incluir rubies, xp_total, plan_actual, estado_cuenta o password_hash en $fillable
    protected $fillable = [
        'nombre',
        'usuario',
        'correo',
        'nivel_escolar',
        'grado',
        'foto_perfil',
    ];

    protected $hidden = [
        'password_hash',
        'intentos_fallidos',
        'bloqueado_hasta',
    ];

    protected $casts = [
        'rubies' => 'integer',
        'xp_total' => 'integer',
        'vidas_cursos' => 'integer',
        'energia_juegos' => 'integer',
        'racha_actual' => 'integer',
        'es_menor' => 'boolean',
        'consentimiento_parental' => 'boolean',
        'fecha_nacimiento' => 'date',
        'acepto_terminos_en' => 'datetime',
        'acepto_privacidad_en' => 'datetime',
        'bloqueado_hasta' => 'datetime',
    ];
}
