<?php

namespace App\Domains\Asistencia\Models;

use Illuminate\Database\Eloquent\Model;

class LoteAsistenciaFila extends Model
{
    protected $table = 'lote_asistencia_filas';
    protected $guarded = ['id'];
    protected $casts = ['datos' => 'array', 'errores' => 'array'];
}
