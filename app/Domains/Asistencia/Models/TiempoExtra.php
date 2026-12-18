<?php

namespace App\Domains\Asistencia\Models;

use App\Domains\Personal\Models\Empleado;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tiempo de más y tiempo que debe, por persona y día (2026-12-18, A7; D12 y P14 de Ivan). Solo cuenta lo que se queda DESPUÉS de
 * su hora de salida (nunca llegar antes de la entrada) y lo que debe (llegó tarde o salió antes sin permiso autorizado). Es SOLO un
 * aviso en pantalla: nunca calcula un pago; RH ve el caso real y ajusta. Lo llena A3g al guardar el día.
 */
class TiempoExtra extends Model
{
    protected $table = 'tiempo_extra';
    protected $guarded = ['id'];
    protected $casts = ['fecha' => 'date', 'detalle' => 'array', 'calculado_en' => 'datetime', 'minutos_extra' => 'integer', 'minutos_debe' => 'integer'];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }
}