<?php

namespace App\Domains\Asistencia\Models;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Registro consolidado de una persona en un día. Escribir SIEMPRE con App\Domains\Asistencia\Services\RegistroAsistencia (deja historial). */
class AsistenciaDiaria extends Model
{
    protected $table = 'asistencia_diaria';
    protected $guarded = ['id'];
    protected $casts = ['fecha' => 'date:Y-m-d', 'es_automatico' => 'boolean', 'validado_en' => 'datetime', 'datos_origen' => 'array'];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function codigo(): BelongsTo
    {
        return $this->belongsTo(CodigoAsistencia::class, 'codigo_asistencia_id');
    }

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(Departamento::class);
    }
}
