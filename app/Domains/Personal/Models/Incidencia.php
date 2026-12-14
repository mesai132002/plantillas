<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Vacaciones, incapacidad, comisión, permiso o día económico por rango de fechas (hoja «Periodos»). */
class Incidencia extends Model
{
    use SoftDeletes;

    protected $table = 'incidencias';
    protected $guarded = ['id'];
    protected $casts = ['fecha_inicio' => 'date', 'fecha_fin' => 'date', 'dias' => 'decimal:2', 'autorizado_en' => 'datetime'];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function tipo(): BelongsTo
    {
        return $this->belongsTo(TipoIncidencia::class, 'tipo_incidencia_id');
    }
}
