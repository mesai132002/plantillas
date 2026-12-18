<?php

namespace App\Domains\Asistencia\Models;

use App\Domains\Personal\Models\Empleado;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Solicitud de tiempo extra con autorización previa (2026-12-18, A7; hoja Tiempo_extra del Excel de RH, arquitectura §5.3.7):
 * desde–hasta, horas, motivo, estatus (solicitada → autorizada | rechazada), quién la registró y quién la resolvió.
 */
class SolicitudTiempoExtra extends Model
{
    protected $table = 'solicitudes_tiempo_extra';
    protected $guarded = ['id'];
    protected $casts = ['fecha_inicio' => 'date', 'fecha_fin' => 'date', 'resuelto_en' => 'datetime', 'datos_origen' => 'array'];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }
}