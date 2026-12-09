<?php

namespace App\Domains\Seguridad\Models;

use Illuminate\Database\Eloquent\Model;

/** Permiso por clave (p. ej. «asistencia.validar»). Rutas: middleware «permiso:clave». */
class Permiso extends Model
{
    protected $table = 'permisos';
    protected $guarded = ['id'];
}
