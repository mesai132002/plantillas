<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;

/** Un renglón de una carga de la plantilla de RH: hoja, número de fila, matrícula, qué pasa con él (alta, cambio…) y sus errores. */
class LotePlantillaFila extends Model
{
    protected $table = 'lote_plantilla_filas';
    protected $guarded = ['id'];
    protected $casts = ['datos' => 'array', 'errores' => 'array', 'numero_fila' => 'integer'];
}