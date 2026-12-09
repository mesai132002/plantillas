<?php

namespace App\Domains\Asistencia\Models;

use Illuminate\Database\Eloquent\Model;

/** Historial de solo-agregar de asistencia_diaria (quién, qué había antes, qué quedó, por qué). */
class AsistenciaHistorial extends Model
{
    protected $table = 'asistencia_historial';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = ['fecha' => 'date:Y-m-d', 'datos_anteriores' => 'array', 'datos_nuevos' => 'array', 'created_at' => 'datetime'];
}
